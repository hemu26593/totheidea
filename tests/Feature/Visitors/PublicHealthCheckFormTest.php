<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Http\Controllers\Visitors\HealthCheckController;
use App\Models\AccessGrant;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Enrollment;
use App\Models\FormSubmission;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentRating;
use App\Models\VisitorAssessmentScore;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public assessment form — the second unauthenticated surface (ADR-020).
 *
 * What is proved here is the whole of what a stranger can do: see a blank form
 * and post one, exactly once per sitting, and be told nothing back but that it
 * arrived.
 */
class PublicHealthCheckFormTest extends TestCase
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

    /**
     * A complete, valid submission.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return array<string, mixed>
     */
    private function payload(Collection $questions, int $rating = 3, array $overrides = []): array
    {
        $ratings = [];

        foreach ($questions as $question) {
            // Posted as strings, which is the only thing an HTML form can send.
            $ratings[(string) $question->getKey()] = (string) $rating;
        }

        return array_merge([
            'submission_token' => str_repeat('a', 32),
            'visitor_name' => 'Rakesh Patel',
            'company_name' => 'Patel Precision Components',
            'mobile' => '+91 98765 43210',
            'email' => 'rakesh@patelprecision.test',
            'ratings' => $ratings,
        ], $overrides);
    }

    /*
    |--------------------------------------------------------------------------
    | Opening the form
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_stranger_can_open_the_form_without_signing_in(): void
    {
        $this->publish();

        $this->get('/health-check')
            ->assertOk()
            // The PUBLIC name. The page renders under the name a visitor
            // knows; the instrument's recorded TITLE belongs to the data and
            // to reports, and PublicHealthCheckLayoutTest asserts it stays off
            // this page.
            ->assertSee(ManufacturingHealthCheck::PUBLIC_NAME)
            ->assertDontSee('Sign in')
            ->assertDontSee('Dashboard');
    }

    #[Test]
    public function all_thirty_five_questions_are_rendered_in_the_published_wording(): void
    {
        $questions = $this->publish();

        $response = $this->get('/health-check')->assertOk();

        $this->assertCount(35, $questions);

        foreach ($questions as $question) {
            $response->assertSee($question->text, escape: true);
        }
    }

    #[Test]
    public function every_department_and_every_stage_is_named_on_the_form(): void
    {
        $questions = $this->publish();

        $response = $this->get('/health-check')->assertOk();

        foreach ($questions->pluck('department')->unique() as $department) {
            $response->assertSee($department->value, escape: true);
        }

        foreach ($questions->pluck('stage')->unique() as $stage) {
            $response->assertSee($stage->value, escape: true);
        }
    }

    #[Test]
    public function every_point_on_the_scale_is_offered_and_labelled(): void
    {
        $this->publish();

        $response = $this->get('/health-check')->assertOk();

        foreach (ManufacturingHealthCheck::SCALE as $value => $label) {
            $response->assertSee($label, escape: true);
            $response->assertSee('value="'.$value.'"', escape: false);
        }
    }

    #[Test]
    public function nothing_is_preselected(): void
    {
        // Nought is a real answer about a business, so a preselected nought
        // would put a figure the visitor never gave into a report somebody
        // then acts on. The form therefore ships with no checked radio at all.
        $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $this->assertStringContainsString('type="radio"', $html);

        // Matched as an ATTRIBUTE, not as a substring: the word also appears in
        // the stylesheet class that highlights whichever one the visitor picks.
        $this->assertSame(
            0,
            preg_match('/<input[^>]*\\schecked/i', $html),
            'No rating may arrive preselected.',
        );
    }

    #[Test]
    public function the_form_says_nothing_about_a_score_or_a_band(): void
    {
        $this->publish();

        $response = $this->get('/health-check')->assertOk();

        // Only the verdicts that are not also labels on the 0-5 scale: "Good"
        // and "Excellent" are both a band and a rating label, so their
        // presence on the form says nothing either way.
        foreach ([
            'Critical', 'Weak', 'Developing', 'Maintain', 'Medium',
            'Needs attention', 'Improve consistency', 'Strong',
        ] as $verdict) {
            $response->assertDontSee($verdict, escape: true);
        }

        // And no total of any kind.
        $response->assertDontSee('/ 175', escape: false);
        $response->assertDontSee('out of 175', escape: true);
    }

    #[Test]
    public function an_unpublished_instrument_shows_a_page_rather_than_an_error(): void
    {
        // A printed QR code cannot be recalled, so this path has to be a page.
        $this->get('/health-check')
            ->assertStatus(503)
            ->assertSee('not available right now');
    }

    /*
    |--------------------------------------------------------------------------
    | Submitting
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_complete_submission_is_recorded_with_its_ratings_and_scores(): void
    {
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 4))
            ->assertOk()
            ->assertSee(HealthCheckController::CONFIRMATION);

        $assessment = VisitorAssessment::query()->sole();

        $this->assertSame('Patel Precision Components', $assessment->company_name);
        $this->assertSame(35, $assessment->ratings()->count());
        $this->assertSame(13, $assessment->scores()->count());
        $this->assertSame(140, $assessment->scores()->where('scope', 'overall')->sole()->raw_score);
        $this->assertSame('Good', $assessment->scores()->where('scope', 'overall')->sole()->band);
    }

    #[Test]
    public function the_visitor_is_told_only_that_it_arrived(): void
    {
        $questions = $this->publish();

        $response = $this->post('/health-check', $this->payload($questions, 5))->assertOk();

        $response->assertSee('Thank you. Your assessment has been submitted to TotheIdea.');

        // Not the score, not the band, not their answers back, and no link into
        // the application. The review comes first.
        $response->assertDontSee('175');
        $response->assertDontSee('Excellent');
        $response->assertDontSee(route('visitors.index'));
        $response->assertDontSee('/dashboard');
    }

    #[Test]
    public function a_rating_of_zero_is_accepted_for_every_question(): void
    {
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 0))->assertOk();

        $assessment = VisitorAssessment::query()->sole();

        $this->assertSame(35, $assessment->ratings()->where('rating', 0)->count());
        $this->assertSame(0, $assessment->scores()->where('scope', 'overall')->sole()->raw_score);
        $this->assertSame('Critical', $assessment->scores()->where('scope', 'overall')->sole()->band);
    }

    #[Test]
    public function a_single_missing_rating_refuses_the_whole_submission(): void
    {
        $questions = $this->publish();

        $payload = $this->payload($questions, 2);
        $missing = $questions->firstWhere('position', 11);
        unset($payload['ratings'][(string) $missing->getKey()]);

        $this->post('/health-check', $payload)
            ->assertSessionHasErrors('ratings.'.$missing->getKey());

        // Nothing at all is written: not the visitor, not thirty-four ratings,
        // not a partial score.
        $this->assertSame(0, VisitorAssessment::query()->count());
        $this->assertSame(0, VisitorAssessmentRating::query()->count());
        $this->assertSame(0, VisitorAssessmentScore::query()->count());
    }

    #[Test]
    public function the_refusal_names_the_question_and_says_a_blank_is_not_nought(): void
    {
        $questions = $this->publish();

        $payload = $this->payload($questions, 2);
        $missing = $questions->firstWhere('position', 7);
        unset($payload['ratings'][(string) $missing->getKey()]);

        $errors = $this->post('/health-check', $payload)
            ->assertSessionHasErrors()
            ->getSession()
            ->get('errors')
            ->getBag('default')
            ->first('ratings.'.$missing->getKey());

        $this->assertStringContainsString('question 7', $errors);
        $this->assertStringContainsString('Not available', $errors);
    }

    #[Test]
    public function the_four_identifying_fields_are_required(): void
    {
        $questions = $this->publish();

        foreach (['visitor_name', 'company_name', 'mobile', 'email'] as $field) {
            $payload = $this->payload($questions, 3, [$field => '']);

            $this->post('/health-check', $payload)->assertSessionHasErrors($field);
        }

        $this->assertSame(0, VisitorAssessment::query()->count());
    }

    #[Test]
    public function the_other_business_fields_are_optional(): void
    {
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 3, [
            'city' => '',
            'industry' => '',
            'annual_turnover_range' => '',
            'employee_count' => '',
            'years_in_operation' => '',
        ]))->assertOk();

        $assessment = VisitorAssessment::query()->sole();

        $this->assertNull($assessment->city);
        $this->assertNull($assessment->industry);
        $this->assertNull($assessment->employee_count);
        $this->assertSame(35, $assessment->ratings()->count());
    }

    #[Test]
    public function a_rating_outside_the_scale_is_refused(): void
    {
        $questions = $this->publish();

        $payload = $this->payload($questions, 3);
        $payload['ratings'][(string) $questions->first()->getKey()] = '6';

        $this->post('/health-check', $payload)
            ->assertSessionHasErrors('ratings.'.$questions->first()->getKey());

        $this->assertSame(0, VisitorAssessment::query()->count());
    }

    #[Test]
    public function the_assessment_date_is_the_servers_and_cannot_be_posted(): void
    {
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 3, [
            'assessment_date' => '2001-01-01',
            'submitted_at' => '2001-01-01 00:00:00',
        ]))->assertOk();

        $assessment = VisitorAssessment::query()->sole();

        $this->assertSame(now()->toDateString(), $assessment->assessment_date->toDateString());
        $this->assertTrue($assessment->submitted_at->isToday());
    }

    /*
    |--------------------------------------------------------------------------
    | One sitting, one assessment
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_double_tapped_submit_records_one_assessment(): void
    {
        $questions = $this->publish();
        $payload = $this->payload($questions, 3);

        $this->post('/health-check', $payload)->assertOk();
        $this->post('/health-check', $payload)->assertOk()->assertSee(HealthCheckController::CONFIRMATION);

        $this->assertSame(1, VisitorAssessment::query()->count());
        $this->assertSame(35, VisitorAssessmentRating::query()->count());
        $this->assertSame(13, VisitorAssessmentScore::query()->count());
    }

    #[Test]
    public function a_retried_post_with_changed_answers_does_not_overwrite_the_first(): void
    {
        // A browser retrying a stalled POST sends the same body, but a retry
        // the visitor caused by going back and resubmitting might not. The
        // first complete submission is the record; a later one on the same
        // sitting is not a correction.
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 5))->assertOk();
        $this->post('/health-check', $this->payload($questions, 0))->assertOk();

        $assessment = VisitorAssessment::query()->sole();

        $this->assertSame(175, $assessment->scores()->where('scope', 'overall')->sole()->raw_score);
        $this->assertSame(35, $assessment->ratings()->where('rating', 5)->count());
    }

    #[Test]
    public function two_separate_sittings_record_two_assessments(): void
    {
        // Two people at one stall are two leads, not one. The token identifies
        // the filling-in, never the visitor.
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 3, [
            'submission_token' => str_repeat('a', 32),
        ]))->assertOk();

        $this->post('/health-check', $this->payload($questions, 4, [
            'submission_token' => str_repeat('b', 32),
            'visitor_name' => 'Meena Shah',
            'email' => 'meena@patelprecision.test',
        ]))->assertOk();

        $this->assertSame(2, VisitorAssessment::query()->count());
    }

    #[Test]
    public function a_submission_without_a_sitting_token_is_refused(): void
    {
        $questions = $this->publish();

        $payload = $this->payload($questions, 3);
        unset($payload['submission_token']);

        $this->post('/health-check', $payload)->assertSessionHasErrors('submission_token');

        $this->assertSame(0, VisitorAssessment::query()->count());
    }

    #[Test]
    public function the_sitting_token_is_server_issued_and_survives_a_refusal(): void
    {
        $questions = $this->publish();

        // Issued on GET, thirty-two hex characters, and different every time.
        preg_match('/name="submission_token" value="([0-9a-f]{32})"/', $this->get('/health-check')->getContent(), $first);
        preg_match('/name="submission_token" value="([0-9a-f]{32})"/', $this->get('/health-check')->getContent(), $second);

        $this->assertNotEmpty($first[1] ?? null);
        $this->assertNotSame($first[1], $second[1]);

        // A refusal keeps the same sitting rather than starting a new one.
        $payload = $this->payload($questions, 3, ['submission_token' => $first[1], 'email' => 'not-an-email']);

        $html = $this->followingRedirects()->post('/health-check', $payload)->getContent();

        $this->assertStringContainsString('name="submission_token" value="'.$first[1].'"', $html);
    }

    /*
    |--------------------------------------------------------------------------
    | What a visitor is NOT
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function completing_the_form_creates_no_customer_enrolment_or_grant(): void
    {
        $questions = $this->publish();
        $customersBefore = Customer::query()->count();

        $this->post('/health-check', $this->payload($questions, 3))->assertOk();

        $this->assertSame($customersBefore, Customer::query()->count());
        $this->assertSame(0, Enrollment::query()->count());
        $this->assertSame(0, AccessGrant::query()->count());
        $this->assertSame(0, FormSubmission::query()->count());
    }

    #[Test]
    public function the_public_form_never_reveals_an_earlier_assessment(): void
    {
        // A stranger who learns that their company is already on file has been
        // told something about that business nobody authorised telling them.
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 3))->assertOk();

        $second = $this->post('/health-check', $this->payload($questions, 4, [
            'submission_token' => str_repeat('c', 32),
        ]))->assertOk();

        $second->assertDontSee('Repeat');
        $second->assertDontSee('previous');
        $second->assertDontSee('Rakesh Patel');
        $second->assertDontSee('Patel Precision Components');
    }

    #[Test]
    public function the_arrival_of_a_lead_is_audited_as_a_system_write(): void
    {
        // The only write path in the application with no user and no grant
        // behind it. An unauthenticated write with no trail is a blind spot.
        $questions = $this->publish();

        $this->post('/health-check', $this->payload($questions, 3))->assertOk();

        $entry = AuditLog::query()->where('action', 'visitor_assessment.recorded')->sole();

        $this->assertNull($entry->actor_id);
        $this->assertNull($entry->access_grant_id);
        $this->assertSame('system', $entry->source->value);
        $this->assertSame(VisitorAssessment::query()->sole()->getMorphClass(), $entry->auditable_type);
    }

    #[Test]
    public function a_refused_submission_writes_no_audit_entry(): void
    {
        $questions = $this->publish();

        $payload = $this->payload($questions, 3);
        unset($payload['ratings'][(string) $questions->first()->getKey()]);

        $this->post('/health-check', $payload)->assertSessionHasErrors();

        $this->assertSame(0, AuditLog::query()->where('action', 'visitor_assessment.recorded')->count());
    }
}
