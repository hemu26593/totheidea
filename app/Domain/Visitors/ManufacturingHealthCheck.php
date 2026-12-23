<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\User;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Manufacturing Business Health Check 360° — the canonical definition
 * (ADR-019).
 *
 * THE INSTRUMENT LIVES IN THIS FILE, IN CODE. The client supplied it as a
 * Question Bank CSV and an Excel workbook, and the two agree exactly on all
 * thirty-five rows — department, stage and wording. Those files are the source
 * this was transcribed from; they are NOT read at runtime, and no deployment
 * depends on either of them being present. A spreadsheet that has to be on
 * disk for the application to know what it asks is a spreadsheet that can go
 * missing, be edited by hand, or be replaced with a different one.
 *
 * THE ORDER IS CANONICAL. Seven departments in the source order, each with the
 * five productivity stages in the source order, is what makes the arithmetic
 * mean anything: five questions give a department total out of 25, and the one
 * question each department carries for a given stage gives a stage total out
 * of 35. Reordering this array reorders the instrument.
 *
 * WHAT GETS WRITTEN TO THE DATABASE. publish() copies this definition into an
 * immutable visitor_assessment_versions row and its thirty-five questions. An
 * assessment binds to that row, so a later edit to the array below cannot
 * change what an earlier visitor was asked — which is the whole reason the
 * definition is both here and there.
 *
 * SCORING IS NOT HERE. HealthCheckScorer computes the scorecard and the three
 * banding enums hold the thresholds, all transcribed from the workbook's own
 * Dashboard formulas. This class only says what is asked.
 */
final class ManufacturingHealthCheck
{
    /** Stable code for the instrument. */
    public const KEY = 'manufacturing_health_check_360';

    public const TITLE = 'Manufacturing Business Health Check 360°';

    /**
     * WHAT A VISITOR READS. Not what the instrument is called.
     *
     * TITLE above is the instrument's recorded name: it is written onto every
     * published version, carried inside the immutable `figures` snapshot of
     * every report drafted from one, and printed on the PDF and the deck. A
     * report approved last month still says it, and must keep saying it.
     *
     * This is the name on the public page, which is marketing and may be
     * changed whenever the client wants a different one. The two are
     * deliberately separate constants so that changing the page cannot rewrite
     * what an approved report says it measured.
     */
    public const PUBLIC_NAME = 'TOTHEIDEA BUSINESS HEALTH INDEX';

    /**
     * The client's own line, under the public name.
     *
     * Its three numbers are the instrument's actual shape - seven departments,
     * five management stages, thirty-five questions - and they are written out
     * rather than interpolated because the client wrote the sentence and its
     * rhythm is the point. PublicHealthCheckLayoutTest asserts each number
     * against the published instrument, so this cannot quietly go stale: a
     * questionnaire that changed shape would fail the suite rather than leave
     * a wrong figure on the page that sells it.
     */
    public const PUBLIC_TAGLINE = '7 Departments. 5 Management Pillars. 35 Questions. 1 Clear Growth Roadmap.';

    /**
     * Which scoring rules apply to a version published from this definition.
     *
     * Recorded on the version and on every score row. Changing a band
     * threshold means a new scheme version and a new instrument version — it
     * never silently re-grades an assessment that has already been delivered.
     */
    public const SCORING_SCHEME_VERSION = 'mhc360-v1';

    /**
     * The rating scale, transcribed from the workbook's "Start Here" sheet:
     *
     *   0 = Not available | 1 = Very poor | 2 = Needs major improvement
     *   3 = Average | 4 = Good | 5 = Excellent
     *
     * The Question Bank CSV describes the same thing as a "Linear scale" from
     * 0 to 5 with the end labels "Not available" and "Excellent".
     *
     * EVERY POINT ON THE SCALE IS LABELLED, including zero, because zero is a
     * real answer here and not an absence of one.
     */
    public const SCALE = [
        0 => 'Not available',
        1 => 'Very poor',
        2 => 'Needs major improvement',
        3 => 'Average',
        4 => 'Good',
        5 => 'Excellent',
    ];

    public const MINIMUM_RATING = 0;

    public const MAXIMUM_RATING = 5;

    /** Five stages per department. */
    public const QUESTIONS_PER_DEPARTMENT = 5;

    /** Seven departments times five stages. */
    public const QUESTION_COUNT = 35;

    /**
     * The client's own caveat, from the workbook's "Start Here" sheet.
     *
     * Carried verbatim because it governs how a result may be presented: these
     * are proposed internal assessment bands, and a report that drops this
     * sentence turns a conversation starter into a claim.
     */
    public const CAVEAT = 'These are proposed internal assessment bands, not industry benchmarks. '
        .'Scores indicate self-reported system maturity, not an audit certification.';

    /**
     * The thirty-five questions, in the source order.
     *
     * @return array<int, array{0: HealthCheckDepartment, 1: ProductivityStage, 2: string}>
     */
    public static function definition(): array
    {
        return [
            // Finance & Profitability — questions 1-5
            [
                HealthCheckDepartment::Finance,
                ProductivityStage::Planning,
                'Do you prepare an annual budget with clear revenue, expense and profitability targets?',
            ],
            [
                HealthCheckDepartment::Finance,
                ProductivityStage::Enabling,
                'Do you have a qualified finance team or a structured accounting system to provide accurate financial information?',
            ],
            [
                HealthCheckDepartment::Finance,
                ProductivityStage::Execution,
                'Are you regularly reviewing product-wise costing, pricing, gross margins and operating expenses?',
            ],
            [
                HealthCheckDepartment::Finance,
                ProductivityStage::Monitoring,
                'Do you review cash flow, receivables, payables and profitability through a monthly financial dashboard?',
            ],
            [
                HealthCheckDepartment::Finance,
                ProductivityStage::Controlling,
                'Do you take timely corrective actions to control unnecessary expenses, improve margins and maintain healthy cash flow?',
            ],

            // Marketing & Sales — questions 6-10
            [
                HealthCheckDepartment::MarketingAndSales,
                ProductivityStage::Planning,
                'Do you have a documented marketing and sales strategy with defined annual and monthly targets?',
            ],
            [
                HealthCheckDepartment::MarketingAndSales,
                ProductivityStage::Enabling,
                'Does your business have a capable sales team, defined roles, marketing resources and a structured CRM system?',
            ],
            [
                HealthCheckDepartment::MarketingAndSales,
                ProductivityStage::Execution,
                'Does your team consistently execute lead generation, customer follow-ups, quotations and sales conversion activities?',
            ],
            [
                HealthCheckDepartment::MarketingAndSales,
                ProductivityStage::Monitoring,
                'Do you regularly track enquiries, conversion ratios, order value, sales performance and salesperson productivity?',
            ],
            [
                HealthCheckDepartment::MarketingAndSales,
                ProductivityStage::Controlling,
                'Do you analyse lost orders, sales gaps and customer feedback and take corrective action to improve conversions?',
            ],

            // HR & Team Productivity — questions 11-15
            [
                HealthCheckDepartment::HumanResources,
                ProductivityStage::Planning,
                'Do you have a defined organisation structure with clear job descriptions, responsibilities and performance targets?',
            ],
            [
                HealthCheckDepartment::HumanResources,
                ProductivityStage::Enabling,
                'Do you have a systematic recruitment, induction, training and employee development process?',
            ],
            [
                HealthCheckDepartment::HumanResources,
                ProductivityStage::Execution,
                'Are employees consistently executing their responsibilities according to defined SOPs and performance expectations?',
            ],
            [
                HealthCheckDepartment::HumanResources,
                ProductivityStage::Monitoring,
                'Do you regularly measure employee productivity, attendance, performance and departmental efficiency through KPIs?',
            ],
            [
                HealthCheckDepartment::HumanResources,
                ProductivityStage::Controlling,
                'Do you conduct structured performance reviews and take corrective actions for underperformance through coaching, training or accountability?',
            ],

            // Production & Operations — questions 16-20
            [
                HealthCheckDepartment::Production,
                ProductivityStage::Planning,
                'Do you prepare production plans based on confirmed orders, demand forecasts, capacity and delivery commitments?',
            ],
            [
                HealthCheckDepartment::Production,
                ProductivityStage::Enabling,
                'Are your machines, manpower, materials, technology and infrastructure adequately planned and available for production?',
            ],
            [
                HealthCheckDepartment::Production,
                ProductivityStage::Execution,
                'Does your production team follow standard operating procedures and achieve planned production schedules?',
            ],
            [
                HealthCheckDepartment::Production,
                ProductivityStage::Monitoring,
                'Do you regularly monitor production output, machine utilisation, downtime, rejection and on-time delivery?',
            ],
            [
                HealthCheckDepartment::Production,
                ProductivityStage::Controlling,
                'Do you systematically identify production bottlenecks and take corrective actions to reduce wastage, delays and operational costs?',
            ],

            // Inventory & Purchase Management — questions 21-25
            [
                HealthCheckDepartment::Inventory,
                ProductivityStage::Planning,
                'Do you have a systematic purchase and inventory planning process based on production requirements and demand forecasts?',
            ],
            [
                HealthCheckDepartment::Inventory,
                ProductivityStage::Enabling,
                'Do you maintain approved vendor lists, purchase policies, stock norms and inventory management systems?',
            ],
            [
                HealthCheckDepartment::Inventory,
                ProductivityStage::Execution,
                'Are purchase orders, material receipts, stock entries and material issues processed through a defined system?',
            ],
            [
                HealthCheckDepartment::Inventory,
                ProductivityStage::Monitoring,
                'Do you regularly monitor stock levels, inventory ageing, material consumption, purchase prices and stock accuracy?',
            ],
            [
                HealthCheckDepartment::Inventory,
                ProductivityStage::Controlling,
                'Do you take corrective actions to minimise excess stock, stockouts, dead inventory and unnecessary purchase costs?',
            ],

            // Quality Control — questions 26-30
            [
                HealthCheckDepartment::Quality,
                ProductivityStage::Planning,
                'Do you have documented quality standards, inspection criteria and quality objectives for every major product?',
            ],
            [
                HealthCheckDepartment::Quality,
                ProductivityStage::Enabling,
                'Do you have trained quality personnel, calibrated inspection equipment and appropriate testing facilities?',
            ],
            [
                HealthCheckDepartment::Quality,
                ProductivityStage::Execution,
                'Are quality checks systematically conducted at incoming material, in-process and final product stages?',
            ],
            [
                HealthCheckDepartment::Quality,
                ProductivityStage::Monitoring,
                'Do you regularly measure rejection rates, rework, customer complaints and product defects?',
            ],
            [
                HealthCheckDepartment::Quality,
                ProductivityStage::Controlling,
                'Do you implement root cause analysis and corrective and preventive actions (CAPA) to prevent recurring quality issues?',
            ],

            // Business Autopilot Systems — questions 31-35
            [
                HealthCheckDepartment::Autopilot,
                ProductivityStage::Planning,
                'Have you identified the key business processes that must operate independently of the owner\'s daily involvement?',
            ],
            [
                HealthCheckDepartment::Autopilot,
                ProductivityStage::Enabling,
                'Do you have documented SOPs, delegated responsibilities, approval authorities and technology systems for key business activities?',
            ],
            [
                HealthCheckDepartment::Autopilot,
                ProductivityStage::Execution,
                'Can your departments execute their regular operations smoothly without requiring the owner\'s intervention for routine decisions?',
            ],
            [
                HealthCheckDepartment::Autopilot,
                ProductivityStage::Monitoring,
                'Do you receive timely MIS reports and dashboard updates to understand business performance without personally chasing employees?',
            ],
            [
                HealthCheckDepartment::Autopilot,
                ProductivityStage::Controlling,
                'Can your business maintain productivity, quality, customer service and financial discipline even when you are away for 7–15 days?',
            ],
        ];
    }

    /**
     * The published version of the instrument, or null if none is published.
     */
    public function publishedVersion(): ?VisitorAssessmentVersion
    {
        return VisitorAssessmentVersion::query()
            ->where('key', self::KEY)
            ->where('status', 'published')
            ->orderByDesc('version_number')
            ->first();
    }

    public function isAvailable(): bool
    {
        return $this->publishedVersion() !== null;
    }

    /**
     * The questions of the published version, in order.
     *
     * @return Collection<int, VisitorAssessmentQuestion>
     */
    public function publishedQuestions(): Collection
    {
        $version = $this->publishedVersion();

        if ($version === null) {
            /** @var Collection<int, VisitorAssessmentQuestion> */
            return VisitorAssessmentQuestion::query()->whereRaw('1 = 0')->get();
        }

        return $version->questions()->get();
    }

    /**
     * Write this definition into a new published version.
     *
     * IDEMPOTENT BY REFUSAL, not by overwriting: if a version is already
     * published, this returns it untouched. A published version is immutable
     * because assessments bind to it as the record of what was asked, so
     * rewriting one is not something a caller is permitted to do — which is
     * also what makes running the seeder twice safe.
     *
     * ONE PUBLISHED VERSION AT A TIME. The previous one is archived in the
     * same transaction rather than left published alongside the new one, so
     * "which questions is a visitor being asked right now?" has exactly one
     * answer. That invariant is not a partial unique index, because those are
     * not portable between SQLite and MySQL (ADR-005/006), so it lives here
     * and a test proves it.
     */
    public function publish(User $actor): VisitorAssessmentVersion
    {
        $existing = $this->publishedVersion();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($actor): VisitorAssessmentVersion {
            $next = (int) VisitorAssessmentVersion::query()
                ->where('key', self::KEY)
                ->max('version_number') + 1;

            $version = new VisitorAssessmentVersion;
            $version->forceFill([
                'key' => self::KEY,
                'version_number' => $next,
                'title' => self::TITLE,
                'description' => self::CAVEAT,
                'status' => 'draft',
                'scoring_scheme_version' => self::SCORING_SCHEME_VERSION,
            ])->save();

            $this->writeQuestions($version);

            $version->forceFill([
                'status' => 'published',
                'published_at' => now(),
                'published_by' => $actor->getKey(),
            ])->save();

            return $version->fresh();
        });
    }

    /**
     * Copy the definition into a draft version's question rows.
     */
    private function writeQuestions(VisitorAssessmentVersion $version): void
    {
        $definition = self::definition();

        // A guard against an edit to the array above that quietly drops or
        // duplicates a row: the arithmetic of the whole scorecard depends on
        // there being exactly thirty-five questions, seven departments and
        // five per department.
        $this->assertDefinitionIsWellFormed($definition);

        foreach ($definition as $index => [$department, $stage, $text]) {
            $question = new VisitorAssessmentQuestion;
            $question->forceFill([
                'visitor_assessment_version_id' => $version->getKey(),
                'position' => $index + 1,
                'department' => $department->value,
                'stage' => $stage->value,
                'text' => $text,
            ])->save();
        }
    }

    /**
     * @param  array<int, array{0: HealthCheckDepartment, 1: ProductivityStage, 2: string}>  $definition
     */
    private function assertDefinitionIsWellFormed(array $definition): void
    {
        if (count($definition) !== self::QUESTION_COUNT) {
            throw new RuntimeException(sprintf(
                'The health check is %d questions; the definition holds %d.',
                self::QUESTION_COUNT,
                count($definition),
            ));
        }

        $seen = [];

        foreach ($definition as $index => [$department, $stage]) {
            $pair = $department->value.'|'.$stage->value;

            if (isset($seen[$pair])) {
                throw new RuntimeException(sprintf(
                    'The definition asks %s / %s twice, at positions %d and %d. '
                    .'Every department carries each stage exactly once.',
                    $department->value,
                    $stage->value,
                    $seen[$pair] + 1,
                    $index + 1,
                ));
            }

            $seen[$pair] = $index;
        }

        $expected = count(HealthCheckDepartment::cases()) * count(ProductivityStage::cases());

        if (count($seen) !== $expected) {
            throw new RuntimeException(sprintf(
                'The definition covers %d department/stage pairs; %d are expected.',
                count($seen),
                $expected,
            ));
        }
    }
}
