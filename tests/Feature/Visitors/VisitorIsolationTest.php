<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\PublicAssessmentLink;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorDetails;
use App\Models\AccessGrant;
use App\Models\AiGeneration;
use App\Models\Answer;
use App\Models\Customer;
use App\Models\Enrollment;
use App\Models\FormSubmission;
use App\Models\FormTemplate;
use App\Models\User;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Policies\VisitorAssessmentPolicy;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Visitor data stays separate from customer data (ADR-019).
 *
 * This is the rule the whole module is shaped around, so it is asserted
 * structurally rather than behaviourally wherever possible: not "no code
 * currently joins these" but "there is no column to join on". A behavioural
 * test passes until somebody writes the join; a missing column refuses it.
 */
class VisitorIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function publishedQuestions()
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedVersion()->questions()->get();
    }

    private function recordOne(): VisitorAssessment
    {
        $questions = $this->publishedQuestions();

        return app(VisitorAssessmentService::class)->record(
            new VisitorDetails(
                visitorName: 'Rakesh Patel',
                companyName: 'Patel Precision Components',
                mobile: '9876543210',
                email: 'rakesh@patelprecision.test',
                city: 'Rajkot',
                industry: 'CNC machined components',
            ),
            $questions->mapWithKeys(
                fn (VisitorAssessmentQuestion $q): array => [(int) $q->getKey() => 3]
            )->all(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | No ownership columns exist to be joined on
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_visitor_tables_carry_no_customer_or_enrolment_column(): void
    {
        $this->publishedQuestions();

        foreach ([
            'visitor_assessment_versions',
            'visitor_assessment_questions',
            'visitor_assessments',
            'visitor_assessment_ratings',
            'visitor_assessment_scores',
        ] as $table) {
            $columns = Schema::getColumnListing($table);

            $this->assertNotContains('customer_id', $columns, "{$table} must not name a customer.");
            $this->assertNotContains('enrollment_id', $columns, "{$table} must not name an enrolment.");
            $this->assertNotContains('batch_id', $columns, "{$table} must not name a batch.");
            $this->assertNotContains('access_grant_id', $columns, "{$table} must not name a customer access grant.");
        }
    }

    #[Test]
    public function the_assessment_model_offers_no_customer_or_enrolment_relation(): void
    {
        $methods = array_map(
            fn (\ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(VisitorAssessment::class))->getMethods(),
        );

        foreach (['customer', 'enrollment', 'batch', 'accessGrant'] as $forbidden) {
            $this->assertNotContains(
                $forbidden,
                $methods,
                "VisitorAssessment::{$forbidden}() would make a lead look like a participant.",
            );
        }

        // What it does offer.
        $this->assertContains('version', $methods);
        $this->assertContains('ratings', $methods);
        $this->assertContains('scores', $methods);
    }

    /*
    |--------------------------------------------------------------------------
    | A visitor never becomes a customer
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function completing_an_assessment_creates_no_customer_enrolment_or_grant(): void
    {
        $this->recordOne();

        $this->assertSame(1, VisitorAssessment::query()->count());

        $this->assertSame(0, Customer::query()->count(), 'A visitor is not a customer.');
        $this->assertSame(0, Enrollment::query()->count(), 'A visitor has no enrolment.');
        $this->assertSame(0, AccessGrant::query()->count(), 'A visitor holds no customer access grant.');
        $this->assertSame(0, FormSubmission::query()->count(), 'A visitor files no customer form submission.');
        $this->assertSame(0, AiGeneration::query()->count(), 'Nothing has been drafted yet in this phase.');
    }

    #[Test]
    public function an_existing_customer_is_untouched_by_a_visitor_completing_the_health_check(): void
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        $customer = Customer::factory()->create();
        $enrollment = Enrollment::factory()->create(['customer_id' => $customer->getKey()]);

        $before = [
            'customers' => Customer::query()->count(),
            'enrollments' => Enrollment::query()->count(),
            'submissions' => FormSubmission::query()->count(),
            'updated_at' => $customer->fresh()->updated_at?->toDateTimeString(),
        ];

        $this->recordOne();

        $this->assertSame($before['customers'], Customer::query()->count());
        $this->assertSame($before['enrollments'], Enrollment::query()->count());
        $this->assertSame($before['submissions'], FormSubmission::query()->count());
        $this->assertSame($before['updated_at'], $customer->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($enrollment->getKey(), $enrollment->fresh()->getKey());
    }

    #[Test]
    public function the_service_accepts_no_customer_enrolment_or_internal_user(): void
    {
        // The signature is the guarantee: there is no parameter through which
        // a customer, an enrolment or a staff user could be passed, so the
        // service cannot be made to reach customer-owned data and needs no
        // dummy customer to function.
        foreach (['record', 'recordAgainst'] as $method) {
            foreach ((new \ReflectionMethod(VisitorAssessmentService::class, $method))->getParameters() as $parameter) {
                $type = (string) $parameter->getType();

                foreach ([Customer::class, Enrollment::class, User::class, AccessGrant::class] as $forbidden) {
                    $this->assertStringNotContainsString(
                        $forbidden,
                        $type,
                        "VisitorAssessmentService::{$method}() must not take a ".class_basename($forbidden).'.',
                    );
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The instrument is not reachable through the customer form engine
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_health_check_is_not_offered_on_a_customers_forms_tab(): void
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        $customer = Customer::factory()->create();

        // Exactly the query Livewire\Customers\Forms::availableTemplates()
        // runs: every global template with a published version. The health
        // check must not be among them, or staff could issue a customer access
        // grant for it.
        $offered = FormTemplate::query()
            ->where(function ($query) use ($customer): void {
                $query->whereNull('customer_id')->orWhere('customer_id', $customer->getKey());
            })
            ->whereHas('versions', fn ($v) => $v->where('status', 'published'))
            ->pluck('key')
            ->all();

        $this->assertNotContains(ManufacturingHealthCheck::KEY, $offered);
    }

    #[Test]
    public function a_visitor_rating_cannot_be_recorded_as_a_customer_answer(): void
    {
        $assessment = $this->recordOne();

        // Visitor ratings live in their own table and point at visitor
        // questions. Nothing in `answers` refers to them, and nothing could:
        // answers.question_id constrains to the customer form engine's
        // `questions` table.
        $this->assertSame(35, $assessment->ratings()->count());
        $this->assertSame(0, Answer::query()->count());

        $this->assertContains(
            'visitor_assessment_question_id',
            Schema::getColumnListing('visitor_assessment_ratings'),
        );
        $this->assertNotContains('question_id', Schema::getColumnListing('visitor_assessment_ratings'));
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function reading_leads_needs_its_own_permission(): void
    {
        $this->seedAuthorization();

        $this->assertTrue($this->admin()->can('visitors.view'));
        $this->assertTrue($this->staff()->can('visitors.view'));
        $this->assertTrue($this->superAdmin()->can('visitors.view'));

        // A user with no role holds nothing.
        $this->assertFalse(User::factory()->create()->can('visitors.view'));
    }

    #[Test]
    public function the_policy_refuses_to_edit_or_delete_an_assessment(): void
    {
        $assessment = $this->recordOne();

        foreach ([$this->admin(), $this->staff()] as $actor) {
            $this->assertTrue($actor->can('view', $assessment));
            $this->assertFalse($actor->can('update', $assessment), 'What a visitor answered is not editable.');
            $this->assertFalse($actor->can('delete', $assessment), 'An assessment is the record that it happened.');
        }
    }

    #[Test]
    public function the_policy_alone_does_not_stop_a_super_admin_which_is_why_the_model_guards_it(): void
    {
        $assessment = $this->recordOne();
        $superAdmin = $this->superAdmin();

        // Gate::before grants a Super Admin every ability that is not listed
        // in authorization.guarded_abilities, and `update` is not listed —
        // nor should it be, because that list is global and Super Admins
        // legitimately update most things. So the Gate says yes here. This
        // assertion records that fact rather than wishing it away: it is
        // exactly why the invariant cannot live in the policy.
        $this->assertTrue($superAdmin->can('update', $assessment));
    }

    #[Test]
    public function the_model_refuses_an_edit_whoever_attempts_it(): void
    {
        $assessment = $this->recordOne();

        $this->actingAs($this->superAdmin());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never rewritten');

        $assessment->forceFill(['company_name' => 'Renamed Pvt Ltd'])->save();
    }

    #[Test]
    public function the_model_refuses_a_delete_whoever_attempts_it(): void
    {
        $assessment = $this->recordOne();

        $this->actingAs($this->superAdmin());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never deleted');

        $assessment->delete();
    }

    #[Test]
    public function a_visitors_ratings_cannot_be_rewritten_through_the_assessment(): void
    {
        $assessment = $this->recordOne();
        $before = $assessment->ratings()->orderBy('id')->pluck('rating')->all();

        try {
            $assessment->forceFill(['visitor_name' => 'Somebody Else'])->save();
        } catch (\RuntimeException) {
            // Expected.
        }

        $this->assertSame($before, $assessment->fresh()->ratings()->orderBy('id')->pluck('rating')->all());
        $this->assertSame('Rakesh Patel', $assessment->fresh()->visitor_name);
    }

    #[Test]
    public function a_user_without_the_permission_cannot_read_a_lead(): void
    {
        $assessment = $this->recordOne();
        $nobody = User::factory()->create();

        $this->assertFalse($nobody->can('viewAny', VisitorAssessment::class));
        $this->assertFalse($nobody->can('view', $assessment));
    }

    #[Test]
    public function there_is_no_ability_to_create_a_lead_from_inside_the_application(): void
    {
        $methods = array_map(
            fn (\ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(VisitorAssessmentPolicy::class))->getMethods(),
        );

        // A visitor creates their own assessment on a public URL; no member of
        // staff does, so there is no create ability to grant.
        $this->assertNotContains('create', $methods);
    }

    /*
    |--------------------------------------------------------------------------
    | The public surface, and its exact extent
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_unauthenticated_surface_is_exactly_four_routes(): void
    {
        // Two capabilities and one address (ADR-015, ADR-020), and nothing
        // else. This is the assertion that would fail if a later phase added a
        // public endpoint without deciding to.
        // Filtered to THIS APPLICATION'S OWN handlers rather than by an
        // allowlist of paths: Fortify's sign-in routes, Livewire's asset and
        // update endpoints and the framework's /up are unauthenticated by
        // design and are not this module's business, and their paths move
        // between versions - Livewire's carry a build hash. What must not
        // change without a decision is which of OUR controllers a stranger can
        // reach.
        $ours = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => ! in_array('auth', $route->gatherMiddleware(), true))
            ->map(fn ($route): string => (string) ($route->getAction('controller') ?? ''))
            ->filter(fn (string $controller): bool => str_starts_with($controller, 'App\\'))
            ->values()
            ->sort()
            ->values()
            ->all();

        $this->assertSame([
            // ADR-015: a capability. The token names one enrolment and expires.
            'App\\Http\\Controllers\\External\\ExternalFormController@show',
            'App\\Http\\Controllers\\External\\ExternalFormController@store',
            // ADR-020: an address. It names nobody and authorises nothing.
            'App\\Http\\Controllers\\Visitors\\HealthCheckController@show',
            'App\\Http\\Controllers\\Visitors\\HealthCheckController@store',
        ], $ours);

        // And no Livewire component of ours is reachable without signing in: a
        // component is a set of callable endpoints, so exposing one to
        // strangers exposes every public method it will ever have.
        foreach (collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => ! in_array('auth', $route->gatherMiddleware(), true)) as $route) {
            $this->assertStringNotContainsString(
                'App\\Livewire',
                (string) ($route->getAction('controller') ?? ''),
                'A Livewire component must not be reachable unauthenticated.',
            );
        }
    }

    #[Test]
    public function the_public_health_check_is_an_address_and_not_a_capability(): void
    {
        // The whole point of a permanent printed QR code: no token, no
        // version, no id of any kind in the path, so the code keeps working
        // when the questionnaire is reauthored (ADR-020).
        $route = app('router')->getRoutes()->getByName('visitors.health-check');

        $this->assertNotNull($route);
        $this->assertSame('health-check', $route->uri());
        $this->assertSame([], $route->parameterNames());
        $this->assertSame(route('visitors.health-check'), app(PublicAssessmentLink::class)->url());
    }

    #[Test]
    public function every_internal_visitor_route_is_authenticated_and_permissioned(): void
    {
        $internal = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->uri(), 'visitors'))
            ->values();

        $this->assertCount(
            4,
            $internal,
            'Expected the list, the QR download, the detail screen and the report download.',
        );

        foreach ($internal as $route) {
            $middleware = $route->gatherMiddleware();

            $this->assertContains('auth', $middleware, "[{$route->uri()}] must be authenticated.");
            $this->assertContains('active', $middleware, "[{$route->uri()}] must refuse a deactivated user.");
            $this->assertContains('can:visitors.view', $middleware, "[{$route->uri()}] must ask for visitors.view.");
        }
    }
}
