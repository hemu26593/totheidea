<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\RepeatAssessmentResolver;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorDetails;
use App\Domain\Visitors\VisitorIdentity;
use App\Domain\Visitors\VisitorMatchReviewService;
use App\Enums\VisitorMatchDecision;
use App\Models\AuditLog;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorMatchReview;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Recognising a business that has been here before (ADR-020).
 *
 * THE RULE THAT GOVERNS THIS WHOLE FILE: recognising a repeat never writes to
 * an assessment. Several tests below assert that explicitly, because it is the
 * reason the verdict lives in its own table at all - an assessment that staff
 * can annotate is no longer evidence of what the visitor said.
 */
class RepeatAssessmentTest extends TestCase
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
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     */
    private function record(
        Collection $questions,
        string $company,
        string $email,
        string $mobile,
        string $name = 'Someone',
        int $rating = 3,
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
            ),
            $ratings,
        );
    }

    private function resolver(): RepeatAssessmentResolver
    {
        return app(RepeatAssessmentResolver::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Normalisation
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_company_name_is_matched_without_its_punctuation_or_spacing(): void
    {
        $this->assertSame(
            VisitorIdentity::companyKey('Patel Precision Components'),
            VisitorIdentity::companyKey('  PATEL   precision, components.  '),
        );
    }

    #[Test]
    public function a_mobile_number_is_matched_without_its_dialling_conventions(): void
    {
        $expected = VisitorIdentity::mobileKey('9876543210');

        foreach (['+91 98765 43210', '0098765 43210', '098765-43210', '+91-9876543210'] as $written) {
            $this->assertSame($expected, VisitorIdentity::mobileKey($written), "[{$written}] should normalise alike.");
        }
    }

    #[Test]
    public function two_different_legal_entities_are_not_merged(): void
    {
        // Collapsing suffixes would file one business's answers under another,
        // and one promoter frequently owns both.
        $this->assertNotSame(
            VisitorIdentity::companyKey('Acme Pvt Ltd'),
            VisitorIdentity::companyKey('Acme LLP'),
        );
    }

    #[Test]
    public function gmail_dot_and_plus_addressing_is_not_undone(): void
    {
        // Provider-specific, so applying it generally would be wrong more often
        // than right. A near-match is what the review is for.
        $this->assertNotSame(
            VisitorIdentity::emailKey('a.b@gmail.com'),
            VisitorIdentity::emailKey('ab@gmail.com'),
        );
    }

    #[Test]
    public function a_blank_key_matches_nothing(): void
    {
        // Otherwise every incomplete lead would be a repeat of every other one.
        $identity = VisitorIdentity::of('', '', '');

        $this->assertFalse($identity->canMatchOnEmail());
        $this->assertFalse($identity->canMatchOnMobile());
    }

    /*
    |--------------------------------------------------------------------------
    | Repeats: same company, same email
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_first_assessment_from_a_business_is_not_a_repeat(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');

        $matches = $this->resolver()->resolve($first);

        $this->assertNull($matches->repeatOf);
        $this->assertFalse($matches->isRepeat());
        $this->assertNull($matches->label());
        $this->assertSame(1, $matches->ordinal);
    }

    #[Test]
    public function a_second_assessment_from_the_same_company_and_email_is_a_repeat_of_the_first(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'PATEL  Precision.', 'RAKESH@patel.test', '+91 98765 43210');

        $matches = $this->resolver()->resolve($second);

        $this->assertTrue($matches->repeatOf?->is($first));
        $this->assertSame('Repeat assessment', $matches->label());
        $this->assertSame(2, $matches->ordinal);
        $this->assertTrue($matches->linkedTo()->is($first));
    }

    #[Test]
    public function a_third_assessment_links_to_the_second_and_not_the_first(): void
    {
        // "What changed since last time" is the question a reviewer is asking,
        // so the link is to the one immediately before.
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(30)->days();
        $second = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(30)->days();
        $third = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');

        $this->assertTrue($this->resolver()->resolve($second)->repeatOf?->is($first));
        $this->assertTrue($this->resolver()->resolve($third)->repeatOf?->is($second));

        $this->assertSame(1, $this->resolver()->resolve($first)->ordinal);
        $this->assertSame(2, $this->resolver()->resolve($second)->ordinal);
        $this->assertSame(3, $this->resolver()->resolve($third)->ordinal);
    }

    #[Test]
    public function an_earlier_assessment_never_points_at_a_later_one(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');

        $this->assertNull($this->resolver()->resolve($first)->repeatOf);
    }

    #[Test]
    public function two_assessments_submitted_in_the_same_second_still_have_an_order(): void
    {
        // submitted_at alone is not a total order; the id breaks the tie, and
        // the same ordering is used wherever a "preceding" assessment is chosen.
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $second = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');

        $this->assertSame(
            $first->submitted_at->toDateTimeString(),
            $second->submitted_at->toDateTimeString(),
        );

        $this->assertTrue($this->resolver()->resolve($second)->repeatOf?->is($first));
        $this->assertNull($this->resolver()->resolve($first)->repeatOf);
    }

    /*
    |--------------------------------------------------------------------------
    | Possible repeats: same company and number, different email
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_same_company_and_number_with_a_different_email_is_a_possible_repeat(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210', 'Rakesh Patel');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'rakesh.patel@gmail.test', '9876543210', 'Rakesh Patel');

        $matches = $this->resolver()->resolve($second);

        $this->assertNull($matches->repeatOf);
        $this->assertSame('Possible repeat', $matches->label());
        $this->assertTrue($matches->awaitsReview());
        $this->assertCount(1, $matches->possible);
        $this->assertTrue($matches->possible[0]->assessment->is($first));
        $this->assertTrue($matches->possible[0]->isUndecided());

        // Nothing to link to until a person says so.
        $this->assertNull($matches->linkedTo());
    }

    #[Test]
    public function two_employees_of_the_same_company_are_two_leads(): void
    {
        // Different address and different number: a firm can have more than one
        // person enquire, and company alone is never a match.
        $questions = $this->publish();

        $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210', 'Rakesh Patel');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'meena@patel.test', '9000000001', 'Meena Shah');

        $matches = $this->resolver()->resolve($second);

        $this->assertNull($matches->repeatOf);
        $this->assertSame([], $matches->possible);
        $this->assertNull($matches->label());
        $this->assertFalse($matches->awaitsReview());
    }

    #[Test]
    public function the_same_number_at_a_different_company_is_not_a_match(): void
    {
        $questions = $this->publish();

        $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Shah Engineering', 'office@shah.test', '9876543210');

        $this->assertNull($this->resolver()->resolve($second)->repeatOf);
        $this->assertSame([], $this->resolver()->resolve($second)->possible);
    }

    /*
    |--------------------------------------------------------------------------
    | The verdict, and what it does not touch
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function confirming_a_possible_repeat_records_it_separately_from_the_answers(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210', rating: 5);
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'rakesh@gmail.test', '9876543210', rating: 2);

        $before = [
            'ratings' => $second->ratings()->orderBy('id')->pluck('rating')->all(),
            'scores' => $second->scores()->orderBy('id')->pluck('raw_score')->all(),
            'updated_at' => $second->updated_at->toDateTimeString(),
        ];

        app(VisitorMatchReviewService::class)->decide(
            assessment: $second,
            matched: $first,
            decision: VisitorMatchDecision::Confirmed,
            actor: $this->admin(),
        );

        // The verdict exists, in its own table.
        $review = VisitorMatchReview::query()->sole();
        $this->assertSame((int) $second->getKey(), (int) $review->visitor_assessment_id);
        $this->assertSame((int) $first->getKey(), (int) $review->matched_visitor_assessment_id);
        $this->assertTrue($review->isConfirmed());
        $this->assertNotNull($review->decided_by);
        $this->assertNotNull($review->decided_at);

        // And NOTHING about either assessment changed.
        $second->refresh();
        $this->assertSame($before['ratings'], $second->ratings()->orderBy('id')->pluck('rating')->all());
        $this->assertSame($before['scores'], $second->scores()->orderBy('id')->pluck('raw_score')->all());
        $this->assertSame($before['updated_at'], $second->updated_at->toDateTimeString());
    }

    #[Test]
    public function a_confirmed_near_match_reads_as_a_repeat_and_links_to_it(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'rakesh@gmail.test', '9876543210');

        app(VisitorMatchReviewService::class)->decide(
            $second, $first, VisitorMatchDecision::Confirmed, $this->admin(),
        );

        $matches = $this->resolver()->resolve($second);

        $this->assertSame('Repeat assessment', $matches->label());
        $this->assertTrue($matches->isRepeat());
        $this->assertFalse($matches->awaitsReview());
        $this->assertTrue($matches->linkedTo()->is($first));
    }

    #[Test]
    public function a_dismissed_near_match_stops_being_a_question(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'meena@patel.test', '9876543210');

        app(VisitorMatchReviewService::class)->decide(
            $second, $first, VisitorMatchDecision::Dismissed, $this->admin(),
        );

        $matches = $this->resolver()->resolve($second);

        $this->assertFalse($matches->isRepeat());
        $this->assertFalse($matches->awaitsReview());
        $this->assertNull($matches->label());
        $this->assertNull($matches->linkedTo());

        // The candidate is still reported, carrying the verdict - a dismissal
        // is a conclusion somebody reached, not a deletion.
        $this->assertCount(1, $matches->possible);
        $this->assertTrue($matches->possible[0]->isDismissed());
    }

    #[Test]
    public function a_verdict_can_be_changed_and_the_change_is_audited(): void
    {
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'meena@patel.test', '9876543210');
        $actor = $this->admin();

        $service = app(VisitorMatchReviewService::class);
        $service->decide($second, $first, VisitorMatchDecision::Dismissed, $actor);
        $service->decide($second, $first, VisitorMatchDecision::Confirmed, $actor);

        // One row per pair, so the current verdict is unambiguous.
        $this->assertSame(1, VisitorMatchReview::query()->count());
        $this->assertTrue(VisitorMatchReview::query()->sole()->isConfirmed());

        $entries = AuditLog::query()->where('action', 'visitor_match.reviewed')->orderBy('id')->get();

        $this->assertCount(2, $entries);
        $this->assertNull($entries[0]->old_values);
        $this->assertSame('dismissed', $entries[1]->old_values['decision']);
        $this->assertSame('confirmed', $entries[1]->new_values['decision']);
        $this->assertSame($actor->getKey(), $entries[1]->actor_id);
    }

    #[Test]
    public function an_assessment_cannot_be_a_repeat_of_itself(): void
    {
        $questions = $this->publish();
        $only = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be a repeat of itself');

        app(VisitorMatchReviewService::class)->decide(
            $only, $only, VisitorMatchDecision::Confirmed, $this->admin(),
        );
    }

    #[Test]
    public function a_verdict_cannot_point_forwards_in_time(): void
    {
        // Otherwise two assessments could each claim to be the repeat of the
        // other and no screen could say which came first.
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'meena@patel.test', '9876543210');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('points at the EARLIER assessment');

        app(VisitorMatchReviewService::class)->decide(
            $first, $second, VisitorMatchDecision::Confirmed, $this->admin(),
        );
    }

    #[Test]
    public function a_review_is_never_visible_to_a_visitor(): void
    {
        // Belt and braces for the rule the public controller is built around.
        $questions = $this->publish();

        $first = $this->record($questions, 'Patel Precision', 'rakesh@patel.test', '9876543210');
        $this->travel(1)->days();
        $second = $this->record($questions, 'Patel Precision', 'meena@patel.test', '9876543210');

        app(VisitorMatchReviewService::class)->decide(
            $second, $first, VisitorMatchDecision::Confirmed, $this->admin(),
        );

        $this->get('/health-check')
            ->assertOk()
            ->assertDontSee('Patel Precision')
            ->assertDontSee('Repeat');
    }
}
