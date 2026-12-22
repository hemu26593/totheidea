<?php

declare(strict_types=1);

namespace Tests\Feature\External;

use App\Domain\Access\AccessGrantService;
use App\Domain\Forms\FormBuilderService;
use App\Domain\Forms\FormPublishingService;
use App\Enums\GrantAbility;
use App\Enums\QuestionType;
use App\Http\Middleware\StartSessionWithoutCapabilityUrls;
use App\Models\AccessGrant;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\Enrollment;
use App\Models\FormSubmission;
use App\Models\Program;
use App\Models\User;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A participant's own link must not end up in session storage (ADR-022).
 *
 * `/external/forms/{token}` carries the plaintext single-use token in its path,
 * so the URL IS the credential. `StartSession::storeCurrentUrl()` writes
 * `$request->fullUrl()` into the session as `_previous.url` on every GET that
 * resolves to a route, and `SESSION_DRIVER` here is `database` - so a recipient
 * opening their own link wrote a live token into a `sessions` row, undoing for
 * that link's lifetime the hashing `access_grants` exists to provide.
 *
 * These tests run against the deployment's own driver, not the array driver the
 * rest of the suite uses, because the defect is persistence: an in-memory
 * session proves nothing about what reaches a row.
 *
 * They decode the payload rather than searching the column. It is JSON inside
 * base64, and json_encode escapes the slashes, so a literal
 * `LIKE '%/external/forms/%'` finds nothing even while the token is sitting
 * there. Every persisted field is searched, not only `_previous.url`: the point
 * is that the token is nowhere in the row, not that one known key is clean.
 *
 * Nothing here prints the token, the URL or the payload. Failures name the
 * dotted key path and the column, which is enough to find the leak and not
 * enough to be one.
 */
class ExternalFormSessionExposureTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->actor = $this->admin();

        // The suite runs on the array driver; this file does not, because a
        // session that is never written cannot demonstrate a write.
        config(['session.driver' => 'database', 'session.encrypt' => false]);

        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');
    }

    /*
    |--------------------------------------------------------------------------
    | A. The route scoping itself
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_capability_routes_named_by_the_middleware_all_exist(): void
    {
        foreach (StartSessionWithoutCapabilityUrls::CAPABILITY_ROUTES as $name) {
            $this->assertNotNull(
                Route::getRoutes()->getByName($name),
                "The middleware names a route that does not exist: {$name}.",
            );
        }

        // Scoped by name rather than by path, so a renamed prefix cannot
        // silently reopen the exposure.
        $this->assertSame(
            ['external.forms.show', 'external.forms.store'],
            StartSessionWithoutCapabilityUrls::CAPABILITY_ROUTES,
        );
    }

    #[Test]
    public function every_other_route_still_records_its_previous_url(): void
    {
        // The narrow fix must stay narrow: back() and the intended-URL redirect
        // depend on this everywhere else in the application.
        $this->actingAs($this->actor)->get(route('customers.index'))->assertOk();

        $this->assertNotNull(
            session('_previous.url'),
            'The replacement stopped recording the previous URL for an ordinary route.',
        );
        $this->assertStringContainsString('/customers', (string) session('_previous.url'));
    }

    #[Test]
    public function the_public_health_check_is_unaffected(): void
    {
        $this->seedHealthCheck();

        $this->get(route('visitors.health-check'))->assertOk();

        // Its URL is an address, not a credential (ADR-020), so there is
        // nothing to withhold and the framework's behaviour is left alone.
        $this->assertSame(route('visitors.health-check'), (string) session('_previous.url'));
    }

    /*
    |--------------------------------------------------------------------------
    | B. Every path a recipient can take
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_first_get_persists_no_part_of_the_link(): void
    {
        $alpha = $this->fixture();
        $token = $this->grantFor($alpha)['token'];

        // THE FIRST REQUEST, inspected before any later one can overwrite the
        // row. This is the assertion that fails against the old code.
        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();

        $this->assertTokenIsNotPersisted($token, 'the first GET');
    }

    #[Test]
    public function saving_progress_persists_no_part_of_the_link(): void
    {
        $alpha = $this->fixture();
        ['token' => $token, 'grant' => $grant] = $this->grantFor($alpha);

        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();

        // The save path redirects back to the form, so it exercises both the
        // POST and the GET that follows it.
        $this->post(route('external.forms.store', ['token' => $token]), [
            'action' => 'save',
            'answers' => [$alpha['text']->getKey() => 'Half an answer'],
        ])->assertRedirect(route('external.forms.show', ['token' => $token]));

        $this->assertTokenIsNotPersisted($token, 'the save POST');

        $this->get(route('external.forms.show', ['token' => $token]))
            ->assertOk()
            ->assertSee('Half an answer');

        $this->assertTokenIsNotPersisted($token, 'the GET after the redirect');
        $this->assertSame(0, (int) $grant->fresh()->use_count, 'Saving must not spend the link.');
    }

    #[Test]
    public function a_validation_failure_persists_no_part_of_the_link(): void
    {
        $alpha = $this->fixture();
        ['token' => $token, 'grant' => $grant] = $this->grantFor($alpha);

        // Submitting with required answers missing: the screen comes back with
        // the problem on it rather than redirecting, so there is no back() to
        // depend on a stored previous URL.
        $this->post(route('external.forms.store', ['token' => $token]), [
            'action' => 'submit',
            'answers' => [$alpha['text']->getKey() => 'Only one of them'],
        ])->assertOk();

        $this->assertTokenIsNotPersisted($token, 'a refused submission');
        $this->assertSame(0, (int) $grant->fresh()->use_count, 'A refusal must not spend the link.');
        $this->assertSame('draft', (string) FormSubmission::query()->sole()->status);
    }

    #[Test]
    public function a_successful_submission_persists_no_part_of_the_link(): void
    {
        $alpha = $this->fixture();
        ['token' => $token, 'grant' => $grant] = $this->grantFor($alpha);

        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();

        $this->post(route('external.forms.store', ['token' => $token]), $this->completeAnswersFor($alpha))
            ->assertOk()
            ->assertSee('your form has been submitted');

        $this->assertTokenIsNotPersisted($token, 'a successful submission');

        $this->assertSame('submitted', (string) FormSubmission::query()->sole()->status);
        $this->assertSame(1, (int) $grant->fresh()->use_count, 'Submitting spends the link exactly once.');
    }

    #[Test]
    public function a_spent_or_denied_request_persists_no_part_of_the_link(): void
    {
        $alpha = $this->fixture();
        ['token' => $token, 'grant' => $grant] = $this->grantFor($alpha);

        $this->post(route('external.forms.store', ['token' => $token]), $this->completeAnswersFor($alpha))->assertOk();

        // Spent, so the next visit is refused - and refusing must not store the
        // URL it refused either.
        $this->get(route('external.forms.show', ['token' => $token]))
            ->assertNotFound()
            ->assertSee('This link is not valid.');

        $this->assertTokenIsNotPersisted($token, 'a spent link');
        $this->assertSame(1, (int) $grant->fresh()->use_count, 'A refused visit must not spend it again.');

        // And a token that was never issued at all.
        $unknown = str_repeat('z', 43);

        $this->get(route('external.forms.show', ['token' => $unknown]))->assertNotFound();

        $this->assertTokenIsNotPersisted($unknown, 'an unknown token');
    }

    #[Test]
    public function refreshing_the_form_does_not_spend_the_link(): void
    {
        $alpha = $this->fixture();
        ['token' => $token, 'grant' => $grant] = $this->grantFor($alpha);

        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();
        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();
        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();

        $this->assertSame(0, (int) $grant->fresh()->use_count, 'Opening the form must not spend the link.');
        $this->assertTokenIsNotPersisted($token, 'three refreshes');
    }

    /*
    |--------------------------------------------------------------------------
    | C. The session still works
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_session_still_starts_and_still_carries_a_csrf_token(): void
    {
        $alpha = $this->fixture();
        $token = $this->grantFor($alpha)['token'];

        $this->get(route('external.forms.show', ['token' => $token]))->assertOk();

        // Withholding the previous URL must not amount to withholding the
        // session: the form's POST is CSRF-protected and needs one.
        $this->assertNotEmpty(session()->token(), 'The session must still issue a CSRF token.');
        $this->assertNotEmpty(session()->getId());

        $this->assertGreaterThan(
            0,
            DB::table(config('session.table', 'sessions'))->count(),
            'The session must still be persisted - only its previous URL is withheld.',
        );
    }

    #[Test]
    public function a_stale_capability_url_already_in_the_session_is_cleared(): void
    {
        $alpha = $this->fixture();
        $token = $this->grantFor($alpha)['token'];

        // A session that reaches this request already carrying one - written
        // before this middleware existed, or by anything else that sets it.
        $this->withSession([
            '_previous' => ['url' => route('external.forms.show', ['token' => $token])],
        ])->get(route('external.forms.show', ['token' => $token]))->assertOk();

        $this->assertNull(session('_previous.url'), 'A stale capability URL must be dropped, not kept.');
        $this->assertTokenIsNotPersisted($token, 'a session that already carried one');
    }

    /*
    |--------------------------------------------------------------------------
    | The assertion
    |--------------------------------------------------------------------------
    */

    /**
     * Fail if the token appears anywhere in the session - stored or about to be.
     *
     * Two checks, because either alone can mislead:
     *
     *   - THE SESSION STATE the request finished with. This is what a real
     *     request persists a moment later, so a token here is a token on its
     *     way to a row whatever the test harness does with session ids.
     *   - EVERY PERSISTED ROW, every column, with the payload decoded and
     *     walked to any depth. The payload is JSON inside base64 and
     *     json_encode escapes the slashes, so a LIKE against the column would
     *     miss exactly what this is looking for.
     *
     * The row scan alone is not enough: Laravel's test client does not keep
     * one session id across every request in a test, so the row a scan finds
     * is not always the one the request under test wrote. The state check
     * closes that gap. The row scan is still needed, because the state check
     * says nothing about what is on disk.
     *
     * Failures name the column or dotted key path. Never the value.
     */
    private function assertTokenIsNotPersisted(string $token, string $after): void
    {
        $this->assertSame('database', (string) config('session.driver'), 'This test is about persistence.');
        $this->assertNotSame('', $token);

        $inState = [];

        $this->walk(session()->all(), function (string $path, string $value) use ($token, &$inState): void {
            if (str_contains($value, $token)) {
                $inState[] = $path;
            }
        });

        $this->assertSame(
            [],
            $inState,
            "A live form-link token was left in session state after {$after}, which is what the next "
            .'save would persist. Offending keys: '.implode(', ', array_unique($inState))
        );

        session()->save();

        $rows = DB::table(config('session.table', 'sessions'))->get();

        // Without this the whole assertion is vacuous: no rows means nothing to
        // search, which is not the same as nothing to find.
        $this->assertGreaterThan(
            0,
            $rows->count(),
            "No session row was persisted after {$after}, so there was nothing to inspect.",
        );

        $offenders = [];

        foreach ($rows as $row) {
            foreach ((array) $row as $column => $value) {
                if ($column === 'payload' || ! is_scalar($value)) {
                    continue;
                }

                if (str_contains((string) $value, $token)) {
                    $offenders[] = 'column '.$column;
                }
            }

            $payload = base64_decode((string) $row->payload, true);

            if ($payload === false) {
                $offenders[] = 'payload (undecodable)';

                continue;
            }

            $data = json_decode($payload, true);

            if (! is_array($data)) {
                if (str_contains($payload, $token)) {
                    $offenders[] = 'payload (raw)';
                }

                continue;
            }

            $this->walk($data, function (string $path, string $value) use ($token, &$offenders): void {
                if (str_contains($value, $token)) {
                    $offenders[] = 'payload.'.$path;
                }
            });
        }

        $this->assertSame(
            [],
            $offenders,
            "A live form-link token was persisted to session storage after {$after}. "
            .'Offending fields: '.implode(', ', array_unique($offenders))
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function walk(array $data, callable $onString, string $prefix = ''): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $this->walk($value, $onString, $path);

                continue;
            }

            if (is_string($value)) {
                $onString($path, $value);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    private function seedHealthCheck(): void
    {
        $this->seed(ManufacturingHealthCheckSeeder::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name = 'Alpha Metalworks', string $code = 'C-ALPHA'): array
    {
        $customer = Customer::factory()->create(['name' => $name, 'code' => $code]);

        $enrollment = Enrollment::factory()->create([
            'customer_id' => $customer->getKey(),
            'batch_id' => Batch::factory()->create([
                'program_id' => Program::factory()->create(['session_count' => 6])->getKey(),
            ])->getKey(),
        ]);

        $builder = app(FormBuilderService::class);

        $template = $builder->createTemplate([
            'customer_id' => null,
            'key' => 'intake_'.strtolower($code),
            'name' => 'Business Intake',
            'is_scored' => false,
        ]);

        $version = $builder->createDraftVersion($template);
        $about = $builder->addSection($version, 'About the business', 0);

        $text = $builder->addQuestion($version, $about, QuestionType::Text, 'What does the business make?', 0, ['is_required' => true]);
        $number = $builder->addQuestion($version, $about, QuestionType::Number, 'How many people work here?', 1, ['is_required' => true]);

        app(FormPublishingService::class)->publish($version, $this->actor);

        return [
            'customer' => $customer,
            'enrollment' => $enrollment,
            'version' => $version->fresh(),
            'text' => $text,
            'number' => $number,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{token: string, grant: AccessGrant}
     */
    private function grantFor(array $fixture): array
    {
        $issued = app(AccessGrantService::class)->issue(
            customer: $fixture['customer'],
            enrollment: $fixture['enrollment'],
            subject: $fixture['version'],
            ability: GrantAbility::CompleteForm,
            expiresAt: now()->addDays(7),
            actor: $this->actor,
            maxUses: 1,
        );

        return ['token' => $issued->plaintextToken, 'grant' => $issued->grant];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private function completeAnswersFor(array $fixture): array
    {
        return [
            'action' => 'submit',
            'answers' => [
                $fixture['text']->getKey() => 'Sheet-metal enclosures',
                $fixture['number']->getKey() => '18',
            ],
        ];
    }
}
