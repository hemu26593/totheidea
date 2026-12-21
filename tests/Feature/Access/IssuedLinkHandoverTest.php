<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Domain\Forms\FormBuilderService;
use App\Domain\Forms\FormPublishingService;
use App\Enums\QuestionType;
use App\Livewire\Customers\Forms as FormsScreen;
use App\Livewire\Customers\ManageCustomer;
use App\Mail\FormLinkMessage;
use App\Models\AccessGrant;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\Enrollment;
use App\Models\Program;
use Database\Seeders\ParticipantQuestionnaireSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where a freshly issued form link is allowed to exist (ADR-021).
 *
 * A form link's plaintext token is a single-use capability: whoever holds the
 * URL can open that business's questionnaire, with no account and no password.
 * ADR-018 permits the URL to be returned to the operator who issued it, and
 * `IssuedLink` states the lifetime that permission assumes - one response,
 * then gone, "never stored, audited, logged, queued or put into a redirect of
 * its own".
 *
 * IT WAS STORED. Both screens used to hand the URL over by flashing it into
 * the session, and `SESSION_DRIVER` is `database` here. On the
 * customer-creation path the flash had to outlive a redirect, so the URL was
 * written into a `sessions` row and stayed there until the operator's next
 * request consumed it - or until the session expired, if they closed the tab,
 * lost the connection, or simply never arrived.
 *
 * Observed rather than reasoned about: holding the redirect showed the row
 * carrying the URL (80 characters, the 43-character token among them), and
 * abandoning the redirect showed it still carrying it with no further request
 * made. A `LIKE '%/external/forms/%'` search of the column found nothing
 * either way, because the payload is JSON inside base64 and json_encode
 * escapes the slashes - which is why these tests decode the payload rather
 * than searching the column, and why the bug went unnoticed.
 *
 * These tests fail against that handover and pass against the one that
 * replaced it.
 */
class IssuedLinkHandoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        Mail::fake();

        // The deployment's own setting. Asserting against the array driver
        // would be asserting against a configuration nobody runs.
        config(['session.driver' => 'database', 'session.encrypt' => false]);
    }

    /*
    |--------------------------------------------------------------------------
    | A. Path one: entering a customer into a batch
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function entering_a_customer_hands_the_link_over_without_storing_it(): void
    {
        $this->seedQuestionnaire();

        $screen = Livewire::actingAs($this->admin())
            ->test(ManageCustomer::class)
            ->set('name', 'Handover Castings')
            ->set('code', 'C-HAND1')
            ->set('contactName', 'Programme Contact')
            ->set('contactEmail', 'contact@handover.test')
            ->set('batchId', $this->batch()->getKey())
            ->call('save')
            ->assertHasNoErrors();

        // Checked BEFORE the panel, so that a regression is reported as what it
        // is - a link in the session store - rather than as a missing panel.
        $this->assertNoFormLinkInSessionState();

        $url = $this->urlOnScreen($screen->html());

        // The operator got it, in the response that issued it, with a control
        // that copies it in one action.
        $screen->assertSee('Copy link');
        $this->assertStringContainsString('/external/forms/', $url);

        // And it is nowhere else.
        $this->assertLinkIsNotInSessionState($url);
        $this->assertLinkIsNotInPersistedSession($url);
    }

    #[Test]
    public function the_create_screen_does_not_redirect_while_it_is_holding_a_link(): void
    {
        $this->seedQuestionnaire();

        // A redirect is the reason the old handover needed a store at all:
        // there is nowhere to put a URL across one except somewhere that
        // outlives the response.
        Livewire::actingAs($this->admin())
            ->test(ManageCustomer::class)
            ->set('name', 'No Redirect Works')
            ->set('code', 'C-HAND2')
            ->set('contactName', 'Programme Contact')
            ->set('contactEmail', 'contact@noredirect.test')
            ->set('batchId', $this->batch()->getKey())
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();
    }

    #[Test]
    public function editing_a_customer_still_redirects_because_it_issues_nothing(): void
    {
        $this->seedQuestionnaire();

        $customer = Customer::factory()->create(['name' => 'Already Here', 'code' => 'C-HAND3']);

        Livewire::actingAs($this->admin())
            ->test(ManageCustomer::class, ['customer' => $customer])
            ->set('name', 'Already Here Renamed')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('customers.show', $customer->getKey()));
    }

    /*
    |--------------------------------------------------------------------------
    | B. Path two: "Get link to copy" on the Forms tab
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function getting_a_link_to_copy_hands_it_over_without_storing_it(): void
    {
        $fixture = $this->fixture();

        $screen = Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('copyFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey())
            ->assertHasNoErrors()
            ->assertSee('Copy link');

        $this->assertNoFormLinkInSessionState();

        $url = $this->urlOnScreen($screen->html());

        $this->assertStringContainsString('/external/forms/', $url);
        $this->assertLinkIsNotInSessionState($url);
        $this->assertLinkIsNotInPersistedSession($url);
    }

    #[Test]
    public function a_link_is_shown_once_and_is_gone_from_the_next_render(): void
    {
        $fixture = $this->fixture();

        $screen = Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('copyFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey());

        $url = $this->urlOnScreen($screen->html());

        // Any later interaction re-renders the component, and the plaintext is
        // not part of what gets sent back - it lived in that one response.
        $screen->call('$refresh');

        $this->assertStringNotContainsString($url, $screen->html());
        $this->assertStringNotContainsString('/external/forms/', $screen->html());
    }

    /*
    |--------------------------------------------------------------------------
    | C. What refreshing must not do
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function refreshing_the_forms_screen_issues_nothing_and_invalidates_nothing(): void
    {
        $fixture = $this->fixture();

        $screen = Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('copyFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey());

        $url = $this->urlOnScreen($screen->html());
        $grant = AccessGrant::query()->where('customer_id', $fixture['customer']->getKey())->sole();

        // Three refreshes, as an operator reading the panel would produce.
        $screen->call('$refresh')->call('$refresh')->call('$refresh');

        $this->assertSame(
            1,
            AccessGrant::query()->where('customer_id', $fixture['customer']->getKey())->count(),
            'Refreshing silently issued a replacement link.',
        );

        $fresh = $grant->fresh();

        $this->assertNull($fresh->revoked_at, 'Refreshing revoked the link the operator had already copied.');
        $this->assertSame(0, (int) $fresh->use_count);

        // The link copied before the refreshes still opens the questionnaire,
        // in a signed-out context.
        $this->get($url)->assertOk();
    }

    /*
    |--------------------------------------------------------------------------
    | D. The rest of the contract is unchanged
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_handover_change_left_expiry_single_use_and_reissue_alone(): void
    {
        $fixture = $this->fixture();

        Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('copyFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey());

        $first = AccessGrant::query()->where('customer_id', $fixture['customer']->getKey())->sole();

        $this->assertSame(1, (int) $first->max_uses, 'A form link is single use.');
        $this->assertTrue($first->single_use);
        $this->assertSame(14, (int) now()->startOfDay()->diffInDays($first->expires_at->startOfDay()));

        // Issuing again supersedes the previous link rather than adding one.
        Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('copyFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey());

        $this->assertNotNull($first->fresh()->revoked_at, 'Reissuing must revoke the previous link.');
        $this->assertSame(
            1,
            AccessGrant::query()
                ->where('customer_id', $fixture['customer']->getKey())
                ->whereNull('revoked_at')
                ->count(),
            'A business never holds two live links.',
        );
    }

    #[Test]
    public function emailing_a_link_still_works_and_still_stores_nothing(): void
    {
        $fixture = $this->fixture();

        config(['mail.default' => 'smtp']);

        $screen = Livewire::actingAs($this->admin())
            ->test(FormsScreen::class, ['customer' => $fixture['customer']])
            ->call('sendFormLink', $fixture['enrollment']->getKey(), $fixture['template']->getKey())
            ->assertHasNoErrors();

        Mail::assertSent(FormLinkMessage::class);

        // The email path shows no panel, so there is no URL in the response to
        // compare against; assert the shape instead.
        $this->assertStringNotContainsString('/external/forms/', $screen->html());
        $this->assertNoFormLinkInSessionState();
    }

    /*
    |--------------------------------------------------------------------------
    | Assertions
    |--------------------------------------------------------------------------
    */

    /**
     * Fail if the URL is anywhere in the session store, at any depth.
     *
     * This is the assertion the old handover breaks: session()->flash() puts
     * the value straight into these attributes.
     */
    private function assertLinkIsNotInSessionState(string $url): void
    {
        $found = [];

        $this->walk(session()->all(), function (string $key, string $value) use ($url, &$found): void {
            if (str_contains($value, $url) || str_contains($value, '/external/forms/')) {
                $found[] = $key;
            }
        });

        $this->assertSame(
            [],
            $found,
            'A form link reached the session store. Offending keys: '.implode(', ', $found)
        );
    }

    private function assertNoFormLinkInSessionState(): void
    {
        $this->assertLinkIsNotInSessionState('this-url-never-occurs-anywhere');
    }

    /**
     * Fail if the URL is in a persisted `sessions` row.
     *
     * Decodes the payload rather than searching the column: it is base64 of
     * JSON, and json_encode escapes the slashes, so the route never appears
     * in the stored text literally. A SQL LIKE against the column would pass
     * even while the token was sitting in it, which is exactly how this went
     * unnoticed.
     */
    private function assertLinkIsNotInPersistedSession(string $url): void
    {
        $this->assertSame('database', (string) config('session.driver'));

        // Write the session out, as the end of a real request would.
        session()->put('_probe', 'forces a write');
        session()->save();

        $offenders = [];

        foreach (DB::table(config('session.table', 'sessions'))->get() as $row) {
            $payload = base64_decode((string) $row->payload, true);

            if ($payload === false) {
                $offenders[] = 'undecodable payload';

                continue;
            }

            $data = json_decode($payload, true);

            if (! is_array($data)) {
                // Not JSON: compare against the decoded text as it stands.
                if (str_contains($payload, $url)) {
                    $offenders[] = 'raw payload';
                }

                continue;
            }

            $this->walk($data, function (string $key, string $value) use ($url, &$offenders): void {
                if (str_contains($value, $url) || str_contains($value, '/external/forms/')) {
                    $offenders[] = $key;
                }
            });
        }

        $this->assertSame(
            [],
            $offenders,
            'A form link was persisted to session storage. Offending keys: '.implode(', ', $offenders)
        );
    }

    /**
     * Walk an array to any depth, handing every string value to $onString with
     * the dotted key path it was found at. The path is reported on failure;
     * the value never is.
     *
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

    private function seedQuestionnaire(): void
    {
        $this->admin();

        $this->seed(ParticipantQuestionnaireSeeder::class);
    }

    private function batch(): Batch
    {
        return Batch::query()->firstOr(fn (): Batch => Batch::factory()->create([
            'program_id' => Program::factory()->create(['session_count' => 6])->getKey(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name = 'Handover Metalworks', string $code = 'C-HANDF'): array
    {
        $actor = $this->admin();

        $customer = Customer::factory()->create(['name' => $name, 'code' => $code]);

        CustomerContact::factory()->create([
            'customer_id' => $customer->getKey(),
            'is_primary' => true,
            'email' => strtolower(str_replace('-', '', $code)).'@example.test',
        ]);

        $enrollment = Enrollment::factory()->create([
            'customer_id' => $customer->getKey(),
            'batch_id' => $this->batch()->getKey(),
        ]);

        $builder = app(FormBuilderService::class);

        $template = $builder->createTemplate([
            'customer_id' => null,
            'key' => 'handover_'.strtolower($code),
            'name' => 'Business Intake',
            'is_scored' => false,
        ]);

        $version = $builder->createDraftVersion($template);
        $section = $builder->addSection($version, 'About the business', 0);
        $builder->addQuestion($version, $section, QuestionType::Text, 'What does the business make?', 0, ['is_required' => true]);

        app(FormPublishingService::class)->publish($version, $actor);

        return [
            'customer' => $customer,
            'enrollment' => $enrollment,
            'template' => $template,
        ];
    }

    private function urlOnScreen(string $html): string
    {
        preg_match('#https?://[^"\s]*/external/forms/[A-Za-z0-9_-]{20,}#', $html, $matches);

        $this->assertNotEmpty($matches, 'The operator must be shown a link they can copy.');

        return $matches[0];
    }
}
