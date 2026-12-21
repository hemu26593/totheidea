<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\Customer;
use App\Models\Enrollment;
use App\Models\FormSubmission;
use App\Models\FormTemplate;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The canonical instrument: that what is published is what the client's two
 * source files say, in the order they say it, and that publishing it twice
 * changes nothing.
 *
 * THE POSITIONAL ASSERTIONS ARE THE REAL GUARD. A scoring test with a clever
 * fixture proves the arithmetic; only reading all thirty-five rows back in
 * order proves that question 14 is HR / Monitoring and not HR / Execution. The
 * expected table below is transcribed from the Question Bank CSV and the
 * workbook's Question Bank sheet, which agree on every row.
 */
class HealthCheckDefinitionTest extends TestCase
{
    use RefreshDatabase;

    private function seedHealthCheck(): VisitorAssessmentVersion
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedVersion();
    }

    /*
    |--------------------------------------------------------------------------
    | Shape
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_published_instrument_has_thirty_five_questions(): void
    {
        $version = $this->seedHealthCheck();

        $this->assertNotNull($version);
        $this->assertSame(35, $version->questions()->count());
        $this->assertSame(ManufacturingHealthCheck::QUESTION_COUNT, $version->questions()->count());
    }

    #[Test]
    public function it_preserves_all_seven_departments_in_the_supplied_order(): void
    {
        $version = $this->seedHealthCheck();

        $order = $version->questions()->get()
            ->map(fn (VisitorAssessmentQuestion $q): string => $q->department->value)
            ->unique()
            ->values()
            ->all();

        $this->assertSame([
            'Finance & Profitability',
            'Marketing & Sales',
            'HR & Team Productivity',
            'Production & Operations',
            'Inventory & Purchase Management',
            'Quality Control',
            'Business Autopilot Systems',
        ], $order);

        // And the enum agrees with the published rows, so neither can drift
        // from the other unnoticed.
        $this->assertSame(HealthCheckDepartment::values(), $order);
    }

    #[Test]
    public function every_department_carries_all_five_stages_in_the_supplied_order(): void
    {
        $version = $this->seedHealthCheck();
        $questions = $version->questions()->get();

        foreach (HealthCheckDepartment::cases() as $department) {
            $stages = $questions
                ->filter(fn (VisitorAssessmentQuestion $q): bool => $q->department === $department)
                ->sortBy('position')
                ->map(fn (VisitorAssessmentQuestion $q): string => $q->stage->value)
                ->values()
                ->all();

            $this->assertSame(
                ['Planning', 'Enabling', 'Execution', 'Monitoring', 'Controlling'],
                $stages,
                "{$department->value} must carry the five stages in the source order.",
            );
        }

        $this->assertSame(ProductivityStage::values(), ['Planning', 'Enabling', 'Execution', 'Monitoring', 'Controlling']);
    }

    #[Test]
    public function positions_run_one_to_thirty_five_without_a_gap(): void
    {
        $version = $this->seedHealthCheck();

        $positions = $version->questions()->get()
            ->map(fn (VisitorAssessmentQuestion $q): int => (int) $q->position)
            ->all();

        $this->assertSame(range(1, 35), $positions);
    }

    /*
    |--------------------------------------------------------------------------
    | Wording and placement, question by question
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function every_question_is_filed_under_the_department_and_stage_the_sources_give_it(): void
    {
        $version = $this->seedHealthCheck();
        $questions = $version->questions()->get()->keyBy('position');

        foreach (self::expectedQuestions() as $position => [$department, $stage, $text]) {
            $question = $questions[$position] ?? null;

            $this->assertNotNull($question, "Question {$position} is missing.");
            $this->assertSame($department, $question->department->value, "Question {$position} is in the wrong department.");
            $this->assertSame($stage, $question->stage->value, "Question {$position} is at the wrong stage.");
            $this->assertSame($text, $question->text, "Question {$position} is not worded as the sources word it.");
        }
    }

    #[Test]
    public function the_wording_keeps_the_sources_own_punctuation(): void
    {
        $version = $this->seedHealthCheck();

        // The last question carries an EN DASH in "7-15 days" in both source
        // files. A hyphen here would mean the text had been retyped rather
        // than transcribed.
        $last = $version->questions()->where('position', 35)->first();

        $this->assertStringContainsString('7–15 days', $last->text);
        $this->assertStringNotContainsString('7-15 days', $last->text);

        // And the ampersands of the department names are not entity-encoded.
        $this->assertSame('Finance & Profitability', HealthCheckDepartment::Finance->value);
    }

    /*
    |--------------------------------------------------------------------------
    | The rating scale
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_scale_is_the_workbooks_own_zero_to_five(): void
    {
        $this->assertSame([
            0 => 'Not available',
            1 => 'Very poor',
            2 => 'Needs major improvement',
            3 => 'Average',
            4 => 'Good',
            5 => 'Excellent',
        ], ManufacturingHealthCheck::SCALE);

        $this->assertSame(0, ManufacturingHealthCheck::MINIMUM_RATING);
        $this->assertSame(5, ManufacturingHealthCheck::MAXIMUM_RATING);

        // Zero is a labelled point on the scale, not an absence of an answer.
        $this->assertArrayHasKey(0, ManufacturingHealthCheck::SCALE);
    }

    #[Test]
    public function the_clients_own_caveat_is_carried_verbatim(): void
    {
        $version = $this->seedHealthCheck();

        $this->assertStringContainsString(
            'proposed internal assessment bands, not industry benchmarks',
            $version->description,
        );
        $this->assertStringContainsString('not an audit certification', ManufacturingHealthCheck::CAVEAT);
    }

    /*
    |--------------------------------------------------------------------------
    | Seeding twice, and immutability
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function running_the_seeder_twice_publishes_nothing_twice(): void
    {
        $version = $this->seedHealthCheck();

        $this->seed(ManufacturingHealthCheckSeeder::class);
        $this->seed(ManufacturingHealthCheckSeeder::class);

        $this->assertSame(1, VisitorAssessmentVersion::query()->count());
        $this->assertSame(35, VisitorAssessmentQuestion::query()->count());
        $this->assertSame(
            $version->getKey(),
            app(ManufacturingHealthCheck::class)->publishedVersion()->getKey(),
            'A rerun must leave the same published version in place.',
        );
    }

    #[Test]
    public function publishing_again_returns_the_existing_version_rather_than_a_second_one(): void
    {
        $this->seedAuthorization();
        $actor = $this->superAdmin();
        $healthCheck = app(ManufacturingHealthCheck::class);

        $first = $healthCheck->publish($actor);
        $second = $healthCheck->publish($actor);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, VisitorAssessmentVersion::query()->where('status', 'published')->count());
    }

    #[Test]
    public function a_published_version_cannot_be_rewritten(): void
    {
        $version = $this->seedHealthCheck();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is published and cannot be rewritten');

        $version->forceFill(['title' => 'Something else'])->save();
    }

    #[Test]
    public function a_published_version_cannot_be_deleted(): void
    {
        $version = $this->seedHealthCheck();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('never deleted');

        $version->delete();
    }

    #[Test]
    public function a_draft_version_is_still_editable_so_authoring_the_next_one_is_possible(): void
    {
        $draft = VisitorAssessmentVersion::factory()->create(['version_number' => 2]);

        $draft->forceFill(['title' => 'Draft retitled'])->save();

        $this->assertSame('Draft retitled', $draft->fresh()->title);
    }

    #[Test]
    public function publication_is_attributed_to_a_real_user(): void
    {
        $this->seedAuthorization();
        $actor = $this->superAdmin();

        $version = app(ManufacturingHealthCheck::class)->publish($actor);

        $this->assertSame((int) $actor->getKey(), (int) $version->published_by);
        $this->assertNotNull($version->published_at);
        $this->assertSame(ManufacturingHealthCheck::SCORING_SCHEME_VERSION, $version->scoring_scheme_version);
    }

    #[Test]
    public function the_seeder_publishes_nothing_when_there_is_no_user_to_attribute_it_to(): void
    {
        $this->seed(ManufacturingHealthCheckSeeder::class);

        $this->assertSame(0, VisitorAssessmentVersion::query()->count());
        $this->assertFalse(app(ManufacturingHealthCheck::class)->isAvailable());
    }

    /*
    |--------------------------------------------------------------------------
    | Nothing about the instrument touches customer data
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function seeding_the_instrument_creates_no_customer_and_no_submission(): void
    {
        $this->seedHealthCheck();

        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Enrollment::query()->count());
        $this->assertSame(0, FormSubmission::query()->count());
        $this->assertSame(0, VisitorAssessment::query()->count());
    }

    #[Test]
    public function the_visitor_instrument_is_not_a_customer_form_template(): void
    {
        $this->seedHealthCheck();

        // It must not appear in the customer form engine at all: a global
        // form_templates row is offered on every customer's Forms tab and can
        // be issued as a customer access grant.
        $this->assertSame(0, FormTemplate::query()
            ->where('key', ManufacturingHealthCheck::KEY)
            ->count());
        $this->assertSame(0, FormTemplate::query()
            ->where('name', 'like', '%Health Check%')
            ->count());
    }

    /**
     * The thirty-five questions as the client's two source files give them,
     * keyed by position.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private static function expectedQuestions(): array
    {
        return [
            1 => ['Finance & Profitability', 'Planning',
                'Do you prepare an annual budget with clear revenue, expense and profitability targets?'],
            2 => ['Finance & Profitability', 'Enabling',
                'Do you have a qualified finance team or a structured accounting system to provide accurate financial information?'],
            3 => ['Finance & Profitability', 'Execution',
                'Are you regularly reviewing product-wise costing, pricing, gross margins and operating expenses?'],
            4 => ['Finance & Profitability', 'Monitoring',
                'Do you review cash flow, receivables, payables and profitability through a monthly financial dashboard?'],
            5 => ['Finance & Profitability', 'Controlling',
                'Do you take timely corrective actions to control unnecessary expenses, improve margins and maintain healthy cash flow?'],
            6 => ['Marketing & Sales', 'Planning',
                'Do you have a documented marketing and sales strategy with defined annual and monthly targets?'],
            7 => ['Marketing & Sales', 'Enabling',
                'Does your business have a capable sales team, defined roles, marketing resources and a structured CRM system?'],
            8 => ['Marketing & Sales', 'Execution',
                'Does your team consistently execute lead generation, customer follow-ups, quotations and sales conversion activities?'],
            9 => ['Marketing & Sales', 'Monitoring',
                'Do you regularly track enquiries, conversion ratios, order value, sales performance and salesperson productivity?'],
            10 => ['Marketing & Sales', 'Controlling',
                'Do you analyse lost orders, sales gaps and customer feedback and take corrective action to improve conversions?'],
            11 => ['HR & Team Productivity', 'Planning',
                'Do you have a defined organisation structure with clear job descriptions, responsibilities and performance targets?'],
            12 => ['HR & Team Productivity', 'Enabling',
                'Do you have a systematic recruitment, induction, training and employee development process?'],
            13 => ['HR & Team Productivity', 'Execution',
                'Are employees consistently executing their responsibilities according to defined SOPs and performance expectations?'],
            14 => ['HR & Team Productivity', 'Monitoring',
                'Do you regularly measure employee productivity, attendance, performance and departmental efficiency through KPIs?'],
            15 => ['HR & Team Productivity', 'Controlling',
                'Do you conduct structured performance reviews and take corrective actions for underperformance through coaching, training or accountability?'],
            16 => ['Production & Operations', 'Planning',
                'Do you prepare production plans based on confirmed orders, demand forecasts, capacity and delivery commitments?'],
            17 => ['Production & Operations', 'Enabling',
                'Are your machines, manpower, materials, technology and infrastructure adequately planned and available for production?'],
            18 => ['Production & Operations', 'Execution',
                'Does your production team follow standard operating procedures and achieve planned production schedules?'],
            19 => ['Production & Operations', 'Monitoring',
                'Do you regularly monitor production output, machine utilisation, downtime, rejection and on-time delivery?'],
            20 => ['Production & Operations', 'Controlling',
                'Do you systematically identify production bottlenecks and take corrective actions to reduce wastage, delays and operational costs?'],
            21 => ['Inventory & Purchase Management', 'Planning',
                'Do you have a systematic purchase and inventory planning process based on production requirements and demand forecasts?'],
            22 => ['Inventory & Purchase Management', 'Enabling',
                'Do you maintain approved vendor lists, purchase policies, stock norms and inventory management systems?'],
            23 => ['Inventory & Purchase Management', 'Execution',
                'Are purchase orders, material receipts, stock entries and material issues processed through a defined system?'],
            24 => ['Inventory & Purchase Management', 'Monitoring',
                'Do you regularly monitor stock levels, inventory ageing, material consumption, purchase prices and stock accuracy?'],
            25 => ['Inventory & Purchase Management', 'Controlling',
                'Do you take corrective actions to minimise excess stock, stockouts, dead inventory and unnecessary purchase costs?'],
            26 => ['Quality Control', 'Planning',
                'Do you have documented quality standards, inspection criteria and quality objectives for every major product?'],
            27 => ['Quality Control', 'Enabling',
                'Do you have trained quality personnel, calibrated inspection equipment and appropriate testing facilities?'],
            28 => ['Quality Control', 'Execution',
                'Are quality checks systematically conducted at incoming material, in-process and final product stages?'],
            29 => ['Quality Control', 'Monitoring',
                'Do you regularly measure rejection rates, rework, customer complaints and product defects?'],
            30 => ['Quality Control', 'Controlling',
                'Do you implement root cause analysis and corrective and preventive actions (CAPA) to prevent recurring quality issues?'],
            31 => ['Business Autopilot Systems', 'Planning',
                'Have you identified the key business processes that must operate independently of the owner\'s daily involvement?'],
            32 => ['Business Autopilot Systems', 'Enabling',
                'Do you have documented SOPs, delegated responsibilities, approval authorities and technology systems for key business activities?'],
            33 => ['Business Autopilot Systems', 'Execution',
                'Can your departments execute their regular operations smoothly without requiring the owner\'s intervention for routine decisions?'],
            34 => ['Business Autopilot Systems', 'Monitoring',
                'Do you receive timely MIS reports and dashboard updates to understand business performance without personally chasing employees?'],
            35 => ['Business Autopilot Systems', 'Controlling',
                'Can your business maintain productivity, quality, customer service and financial discipline even when you are away for 7–15 days?'],
        ];
    }
}
