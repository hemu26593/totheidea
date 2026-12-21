<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\PublicAssessmentLink;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorDetails;
use App\Enums\VisitorMatchDecision;
use App\Livewire\Visitors\Index;
use App\Livewire\Visitors\Show;
use App\Models\User;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorMatchReview;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The internal half of the health check: the leads list, one lead, and the
 * printable QR code (ADR-020).
 *
 * Authorization is asserted at BOTH levels, because they answer different
 * questions. The route's can: middleware answers "may this actor open this
 * kind of screen"; the component re-authorizes on mount and on every action,
 * because a public Livewire method is an HTTP endpoint whatever the rendered
 * page offers.
 */
class VisitorScreensTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return Collection<int, VisitorAssessmentQuestion>
     */
    private function publish(): Collection
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedQuestions();
    }

    private function recordOne(
        Collection $questions,
        int $rating = 4,
        string $company = 'Patel Precision Components',
        string $email = 'rakesh@patelprecision.test',
        string $mobile = '9876543210',
        string $name = 'Rakesh Patel',
    ): VisitorAssessment {
        $ratings = [];

        foreach ($questions as $question) {
            $ratings[(int) $question->getKey()] = $rating;
        }

        return app(VisitorAssessmentService::class)->record(
            new VisitorDetails(
                visitorName: $name,
                companyName: $company,
                mobile: $mobile,
                email: $email,
                city: 'Rajkot',
                industry: 'CNC machined components',
            ),
            $ratings,
        );
    }

    /**
     * The rendered page as a human reads it, with the markup taken out.
     */
    private function plainText(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    private function withoutVisitorPermissions(): User
    {
        $this->seedAuthorization();

        // A real user with no role at all: holds no permission, so every
        // visitor surface must refuse them.
        return User::factory()->create();
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization — the list
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_guest_is_sent_to_sign_in_rather_than_shown_a_lead(): void
    {
        $this->publish();

        $this->get('/visitors')->assertRedirect('/login');
        $this->get('/visitors/qr-code')->assertRedirect('/login');
        $this->get('/visitors/1')->assertRedirect('/login');
    }

    #[Test]
    public function a_user_without_the_permission_is_refused_every_visitor_surface(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);
        $nobody = $this->withoutVisitorPermissions();

        $this->actingAs($nobody)->get('/visitors')->assertForbidden();
        $this->actingAs($nobody)->get('/visitors/qr-code')->assertForbidden();
        $this->actingAs($nobody)->get('/visitors/'.$assessment->getKey())->assertForbidden();
    }

    #[Test]
    public function the_component_refuses_a_user_the_route_would_have_let_through(): void
    {
        // The route's can: middleware is the coarse first line. The component
        // asks again, because it can be reached by a request that never passed
        // through the route - Livewire's own update endpoint, for one.
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);
        $nobody = $this->withoutVisitorPermissions();

        Livewire::actingAs($nobody)
            ->test(Index::class)
            ->assertForbidden();

        Livewire::actingAs($nobody)
            ->test(Show::class, ['assessment' => $assessment])
            ->assertForbidden();
    }

    #[Test]
    public function admin_and_staff_can_read_leads(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);

        foreach ([$this->admin(), $this->staff(), $this->superAdmin()] as $actor) {
            $this->actingAs($actor)->get('/visitors')->assertOk();
            $this->actingAs($actor)->get('/visitors/'.$assessment->getKey())->assertOk();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The list
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_list_shows_the_lead_with_its_stored_overall_score_and_band(): void
    {
        $questions = $this->publish();
        $this->recordOne($questions, 4);

        Livewire::actingAs($this->admin())
            ->test(Index::class)
            ->assertSee('Patel Precision Components')
            ->assertSee('Rakesh Patel')
            // 4 x 35 = 140 / 175, which the workbook's thresholds call Good.
            ->assertSee('140')
            ->assertSee('Good');
    }

    #[Test]
    public function the_list_offers_the_permanent_public_link_and_its_qr_code(): void
    {
        $this->publish();

        Livewire::actingAs($this->admin())
            ->test(Index::class)
            ->assertSee(app(PublicAssessmentLink::class)->url())
            ->assertSee(route('visitors.qr-code'));
    }

    #[Test]
    public function the_list_can_be_searched_by_company_email_or_number(): void
    {
        $questions = $this->publish();
        $this->recordOne($questions);
        $this->recordOne($questions, company: 'Shah Engineering', email: 'office@shah.test', mobile: '9000000001', name: 'Meena Shah');

        $component = Livewire::actingAs($this->admin())->test(Index::class);

        $component->set('search', 'Shah')->assertSee('Shah Engineering')->assertDontSee('Patel Precision');
        $component->set('search', 'rakesh@patelprecision.test')->assertSee('Patel Precision');

        // Searched on the NORMALISED number too, so typing it the way the
        // visitor did not is still a hit.
        $component->set('search', '+91 98765 43210')->assertSee('Patel Precision');
    }

    #[Test]
    public function a_repeat_is_flagged_on_the_list(): void
    {
        $questions = $this->publish();
        $this->recordOne($questions);
        $this->travel(1)->days();
        $this->recordOne($questions);

        Livewire::actingAs($this->admin())
            ->test(Index::class)
            ->assertSee('Repeat assessment');
    }

    #[Test]
    public function the_list_names_no_customer_and_offers_no_way_to_make_one(): void
    {
        $questions = $this->publish();
        $this->recordOne($questions);

        $html = Livewire::actingAs($this->admin())->test(Index::class)->html();

        foreach (['/customers', 'Convert', 'Enrol', 'Enroll', 'Batch'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | One lead
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_detail_screen_shows_the_contact_details_every_answer_and_every_score(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions, 4);

        $component = Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $assessment]);

        // Contact details.
        $component->assertSee('Rakesh Patel')
            ->assertSee('rakesh@patelprecision.test')
            ->assertSee('9876543210')
            ->assertSee('Rajkot')
            ->assertSee('CNC machined components');

        // Every question, in the published wording.
        foreach ($questions as $question) {
            $component->assertSee($question->text);
        }

        // Overall, as stored.
        $component->assertSee('Good');
        $this->assertStringContainsString('140 / 175', $this->plainText($component->html()));
    }

    #[Test]
    public function the_detail_screen_names_the_actual_departments_and_stages(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions, 4);

        $component = Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $assessment]);

        foreach ($questions->pluck('department')->unique() as $department) {
            $component->assertSee($department->value);
        }

        foreach ($questions->pluck('stage')->unique() as $stage) {
            $component->assertSee($stage->value);
        }
    }

    #[Test]
    public function the_detail_screen_shows_the_departments_priority_and_the_stages_interpretation(): void
    {
        $questions = $this->publish();
        // 4 across the board: every department 20/25 (Maintain), every stage
        // 28/35 (Strong). Both verdicts come from the stored scores.
        $assessment = $this->recordOne($questions, 4);

        $text = $this->plainText(
            Livewire::actingAs($this->admin())->test(Show::class, ['assessment' => $assessment])->html()
        );

        // Read as text rather than as markup: the figure and its denominator
        // are two spans, and asserting on the markup would make this test fail
        // when the styling changes rather than when the figures do.
        $this->assertStringContainsString('20 / 25', $text);
        $this->assertStringContainsString('Maintain', $text);
        $this->assertStringContainsString('28 / 35', $text);
        $this->assertStringContainsString('Strong', $text);
    }

    #[Test]
    public function the_detail_screen_carries_the_workbooks_own_caveat(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);

        Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $assessment])
            ->assertSee('not industry benchmarks');
    }

    #[Test]
    public function the_assessment_id_is_locked_against_the_browser(): void
    {
        // A component's state arrives from the browser on every request. An
        // unlocked record id is an invitation to swap it.
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);

        // #[Locked] refuses the write outright rather than rendering a 403:
        // the property never reaches the component, so there is nothing to
        // authorize against.
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $assessment])
            ->set('assessmentId', 999999);
    }

    /*
    |--------------------------------------------------------------------------
    | Reviewing a possible repeat
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_reviewer_can_confirm_or_dismiss_a_possible_repeat(): void
    {
        $questions = $this->publish();
        $first = $this->recordOne($questions);
        $this->travel(1)->days();
        $second = $this->recordOne($questions, email: 'rakesh@gmail.test', name: 'Rakesh Patel');

        $component = Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $second])
            ->assertSee('Possible repeat');

        $component->call('confirmMatch', $first->getKey())->assertHasNoErrors();

        $this->assertTrue(VisitorMatchReview::query()->sole()->isConfirmed());

        $component->call('dismissMatch', $first->getKey())->assertHasNoErrors();

        $this->assertSame(
            VisitorMatchDecision::Dismissed,
            VisitorMatchReview::query()->sole()->decision,
        );
    }

    #[Test]
    public function a_reader_without_the_review_permission_cannot_record_a_verdict(): void
    {
        $questions = $this->publish();
        $first = $this->recordOne($questions);
        $this->travel(1)->days();
        $second = $this->recordOne($questions, email: 'rakesh@gmail.test');

        // A real user holding visitors.view and nothing else. The buttons are
        // not rendered for them, but the method is still an endpoint.
        $reader = User::factory()->create();
        $reader->givePermissionTo('visitors.view');

        Livewire::actingAs($reader->fresh())
            ->test(Show::class, ['assessment' => $second])
            ->assertDontSee('Same business')
            ->call('confirmMatch', $first->getKey())
            ->assertForbidden();

        $this->assertSame(0, VisitorMatchReview::query()->count());
    }

    #[Test]
    public function an_assessment_that_is_not_a_candidate_cannot_be_linked_by_a_crafted_id(): void
    {
        // Otherwise anybody could declare any two leads related and the leads
        // screen would show a chain nobody can explain.
        $questions = $this->publish();
        $unrelated = $this->recordOne($questions, company: 'Shah Engineering', email: 'office@shah.test', mobile: '9000000001');
        $this->travel(1)->days();
        $mine = $this->recordOne($questions);

        Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $mine])
            ->call('confirmMatch', $unrelated->getKey())
            ->assertHasErrors('domain');

        $this->assertSame(0, VisitorMatchReview::query()->count());
    }

    #[Test]
    public function the_detail_screen_offers_no_way_to_edit_or_delete_an_assessment(): void
    {
        $questions = $this->publish();
        $assessment = $this->recordOne($questions);

        $public = array_map(
            fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(Show::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        // The only writes this component exposes are the two verdicts. No
        // save, no update, no delete, no convert.
        $own = array_values(array_intersect($public, [
            'mount', 'render', 'confirmMatch', 'dismissMatch',
        ]));

        foreach ($public as $method) {
            $this->assertStringNotContainsString('delete', strtolower($method));
            $this->assertStringNotContainsString('convert', strtolower($method));
        }

        $this->assertCount(4, $own);
        $this->assertSame(0, VisitorMatchReview::query()->count());
        $this->assertTrue($assessment->exists);
    }

    /*
    |--------------------------------------------------------------------------
    | The QR code
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_qr_code_downloads_as_a_vector_file(): void
    {
        $this->publish();

        $response = $this->actingAs($this->admin())->get('/visitors/qr-code')->assertOk();

        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.svg', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('<svg', $response->getContent());
    }

    #[Test]
    public function the_qr_code_is_produced_even_before_the_instrument_is_published(): void
    {
        // The address is permanent and the code is a function of it alone, so
        // printed material can be prepared before the form goes live.
        $this->seedAuthorization();

        $this->actingAs($this->admin())->get('/visitors/qr-code')->assertOk();
    }
}
