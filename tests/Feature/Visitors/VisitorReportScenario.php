<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorDetails;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentVersion;
use App\Models\VisitorReportVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The arrangement every visitor-report test needs: a published instrument, a
 * recorded assessment, and a narrative shaped the way a conforming model would
 * return it.
 *
 * The narrative is built FROM the stored figures rather than hard-coded, so its
 * question citations are real positions of the version under test. A fixture
 * with invented references would pass the schema and fail the cross-check, and
 * every test would then be testing the fixture.
 */
class VisitorReportScenario
{
    public VisitorAssessmentVersion $version;

    /** @var Collection<int, VisitorAssessmentQuestion> */
    public Collection $questions;

    public VisitorAssessment $assessment;

    /**
     * @param  array<int, int>|int  $ratings  A rating per question id, or one rating for all of them.
     */
    public function __construct(
        array|int $ratings = 3,
        ?VisitorDetails $details = null,
        ?VisitorAssessment $assessment = null,
    ) {
        $this->version = app(ManufacturingHealthCheck::class)->publishedVersion();
        $this->questions = $this->version->questions()->orderBy('position')->get();

        $this->assessment = $assessment ?? app(VisitorAssessmentService::class)->record(
            $details ?? self::details(),
            is_array($ratings) ? $ratings : $this->uniform($ratings),
            '203.0.113.9',
        );
    }

    /**
     * Wrap an assessment that already exists — the one a public submission just
     * recorded — so a narrative can be built for it without recording a second.
     */
    public static function forExisting(VisitorAssessment $assessment): self
    {
        $scenario = new self(details: null, assessment: $assessment);

        return $scenario;
    }

    public static function details(
        string $visitorName = 'Rakesh Patel',
        string $companyName = 'Patel Precision Components',
        string $email = 'rakesh@patelprecision.test',
        string $mobile = '9876543210',
    ): VisitorDetails {
        return new VisitorDetails(
            visitorName: $visitorName,
            companyName: $companyName,
            mobile: $mobile,
            email: $email,
            city: 'Rajkot',
            industry: 'CNC machined components',
            annualTurnoverRange: 'INR 5-10 crore',
            employeeCount: 48,
            yearsInOperation: 12,
            assessmentDate: Carbon::parse('2026-12-21'),
        );
    }

    /**
     * @return array<int, int>
     */
    public function uniform(int $rating): array
    {
        return $this->questions
            ->mapWithKeys(fn (VisitorAssessmentQuestion $q): array => [(int) $q->getKey() => $rating])
            ->all();
    }

    /**
     * One rating per question, with the questions of one department pushed down
     * so a test can assert that the weakest department really is that one.
     *
     * @return array<int, int>
     */
    public function weakIn(HealthCheckDepartment $department, int $weak = 1, int $rest = 4): array
    {
        return $this->questions
            ->mapWithKeys(fn (VisitorAssessmentQuestion $q): array => [
                (int) $q->getKey() => $q->department === $department ? $weak : $rest,
            ])
            ->all();
    }

    /**
     * A complete, conforming narrative for this assessment, as JSON.
     *
     * Pass $overrides to break exactly one thing: the tests for malformed output
     * mutate a single key rather than hand-writing a whole broken document.
     */
    public function narrativeJson(array $overrides = []): string
    {
        return json_encode(
            array_replace_recursive($this->narrative(), $overrides),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function narrative(): array
    {
        $figures = $this->figures();

        return [
            'executive_summary' => [
                'headline' => 'Steady delivery with weak costing discipline underneath it',
                'overview' => 'The answers describe a business that ships reliably and keeps its '
                    .'customers, while the systems that would tell it whether each order earns money '
                    .'are still informal. That gap is where the next improvement sits: it does not '
                    .'require new equipment, only a habit of recording what each product costs.',
                'strengths' => [
                    'Delivery commitments are met consistently according to the ratings given.',
                    'The team is described as stable, which makes process change easier to land.',
                ],
                'risks' => [
                    'Costing is tracked at the annual level rather than per product.',
                    'Quality problems are found late, after the work has been done.',
                ],
            ],
            'departments' => array_map(
                fn (HealthCheckDepartment $department): array => $this->departmentBlock($department, $figures),
                HealthCheckDepartment::cases(),
            ),
            'stages' => array_map(
                static fn (ProductivityStage $stage): array => [
                    'stage' => $stage->value,
                    'summary' => 'At the '.$stage->value.' stage the answers point to work that is '
                        .'understood by the people doing it but not yet written down, so it depends '
                        .'on the same individuals being present each time.',
                ],
                ProductivityStage::cases(),
            ),
            'consultation_priorities' => [
                [
                    'question' => 'How do you decide today whether a given product is profitable?',
                    'why' => 'The ratings place costing below the rest of the finance answers, so this '
                        .'is where a conversation will find the most to work with.',
                    'evidence_refs' => array_slice($figures->referencesFor(
                        HealthCheckDepartment::Finance->value,
                    ), 0, 2),
                    'owner_role' => 'finance manager',
                    'first_step' => 'Pick the three highest-volume products and work out what each '
                        .'one actually costs to make, using last month\'s real figures.',
                    'follow_up_measure' => 'Number of products with a current costed sheet',
                ],
                [
                    'question' => 'Where in the process is a defect usually caught?',
                    'why' => 'The quality answers suggest inspection happens after the fact rather '
                        .'than in-process, which changes what a fix would look like.',
                    'evidence_refs' => array_slice($figures->referencesFor(
                        HealthCheckDepartment::Quality->value,
                    ), 0, 2),
                    'owner_role' => 'quality lead',
                    'first_step' => 'Record, for one month, the stage at which each rejection is '
                        .'first noticed.',
                    'follow_up_measure' => 'Share of rejections caught in-process rather than at '
                        .'final inspection',
                ],
                [
                    'question' => 'Which decisions still need you personally before they can be made?',
                    'why' => 'Several autopilot answers describe informal systems, and this question '
                        .'tests how far that reaches into daily work.',
                    'evidence_refs' => array_slice($figures->referencesFor(
                        HealthCheckDepartment::Autopilot->value,
                    ), 0, 2),
                    'owner_role' => 'owner',
                    'first_step' => 'List every approval that currently waits on the owner and mark '
                        .'the ones a department head could already make.',
                    'follow_up_measure' => 'Count of approvals still routed through the owner',
                ],
            ],
        ];
    }

    /**
     * A narrative in the SHAPE APPROVED REPORTS ALREADY HAVE - the v1 schema,
     * before the deck redesign.
     *
     * This is what sits in visitor_report_versions.content for every report
     * approved before this change: findings and actions and stage summaries,
     * but no strength note, no gap note, no discussion question, and
     * priorities with nothing but a question and its reasoning.
     *
     * It is kept deliberately, because "historical reports keep working" is a
     * claim that needs a fixture to be worth anything. The deck must render
     * one of these without inventing the missing parts and without mistaking
     * an absent field for a zero, and only a real v1 document proves it does.
     *
     * It is never validated: the v2 schema requires fields this does not have,
     * and an already-approved report is never revalidated. That asymmetry is
     * the point - the validator guards what is being WRITTEN, the deck renders
     * what was written.
     *
     * @return array<string, mixed>
     */
    public function legacyNarrative(): array
    {
        $narrative = $this->narrative();

        foreach ($narrative['departments'] as $i => $block) {
            unset(
                $narrative['departments'][$i]['strength_note'],
                $narrative['departments'][$i]['gap_note'],
                $narrative['departments'][$i]['discussion_question'],
            );
        }

        foreach ($narrative['consultation_priorities'] as $i => $block) {
            unset(
                $narrative['consultation_priorities'][$i]['evidence_refs'],
                $narrative['consultation_priorities'][$i]['owner_role'],
                $narrative['consultation_priorities'][$i]['first_step'],
                $narrative['consultation_priorities'][$i]['follow_up_measure'],
            );
        }

        return $narrative;
    }

    /**
     * The figures as they were snapshotted onto the first version, read back
     * from the row rather than through the service, so building a narrative
     * never resolves the service that is resolving the provider.
     */
    public function figures(): VisitorReportFigures
    {
        $stored = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $this->assessment->getKey())
            ->orderBy('id')
            ->first();

        return $stored !== null
            ? VisitorReportFigures::fromArray($stored->figures)
            : app(VisitorReportService::class)->figuresFor($this->assessment);
    }

    /**
     * @return array<string, mixed>
     */
    private function departmentBlock(HealthCheckDepartment $department, VisitorReportFigures $figures): array
    {
        $refs = $figures->referencesFor($department->value);

        $deck = VisitorReportDeck::build($figures);
        $section = $deck->section($department->value);

        return [
            'department' => $department->value,
            // Written about the questions the SYSTEM picked as highest and
            // lowest rated, exactly as the prompt instructs a model to, so the
            // fixture exercises the same agreement the slide depends on.
            'strength_note' => match (true) {
                $section === null => 'This area has a practice in place that the rest can be built on.',
                // A department rated the same across all five questions has no
                // strongest question, and the prompt tells a model so. The
                // fixture answers the way a conforming model would, or it
                // would be testing a response nothing will ever send.
                $section->isUniform() => 'The whole area sits at one level, which means the habits '
                    .'here are at least consistent and can be moved together.',
                default => 'The answer to '.$section->strongest->ref.' describes a routine that is '
                    .'already in place, which is what makes the rest of this area improvable.',
            },
            'gap_note' => match (true) {
                $section === null => 'The weakest answer here depends on memory rather than a routine.',
                $section->isUniform() => 'Nothing in this area is further ahead than the rest, so '
                    .'there is no internal example to copy from.',
                default => 'The answer to '.$section->gap->ref.' is where the work currently '
                    .'depends on someone remembering, which costs time and makes the outcome uneven.',
            },
            'discussion_question' => 'Who currently decides what good looks like in this area, and '
                .'how would they know if it slipped?',
            'findings' => [
                [
                    'observation' => 'The answers in this area describe practices that work but are '
                        .'carried in people rather than in a documented routine.',
                    'question_refs' => array_slice($refs, 0, 2),
                ],
                [
                    'observation' => 'Where a rating is low, the gap is in recording and reviewing '
                        .'rather than in the work itself being done badly.',
                    'question_refs' => array_slice($refs, 2, 2) ?: array_slice($refs, 0, 1),
                ],
            ],
            'actions' => [
                [
                    'action' => 'Write down the current routine for this area in one page and have '
                        .'the people doing the work correct it.',
                    'why_now' => 'It costs nothing, and it is the step every later improvement here '
                        .'depends on.',
                ],
                [
                    'action' => 'Agree one figure for this area that gets reviewed every month.',
                    'why_now' => 'Without a figure the improvement cannot be seen, so it stops being '
                        .'worked on.',
                ],
            ],
        ];
    }
}
