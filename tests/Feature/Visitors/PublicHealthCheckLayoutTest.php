<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorAssessmentQuestion;
use App\Support\Visitors\DepartmentStyle;
use App\Support\Visitors\HealthCheckSteps;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * How the public form is laid out, and what that layout may never cost.
 *
 * The redesign turned one long page into a details step and seven department
 * steps. The steps are progressive enhancement - the server still renders
 * every one of them, in one form, and the stepper hides all but the current
 * one in the browser - so the rules worth holding here are the ones a
 * redesign can quietly break: that the whole instrument is still on the page,
 * that nothing arrives preselected, that a refusal comes back to the right
 * place, and that the page still promises a visitor nothing.
 */
class PublicHealthCheckLayoutTest extends TestCase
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

    /*
    |--------------------------------------------------------------------------
    | The steps
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_form_is_one_details_step_and_one_step_for_each_department(): void
    {
        $steps = HealthCheckSteps::build($this->publish());

        $this->assertCount(count(HealthCheckDepartment::cases()), $steps);

        // Numbered from one, because the details step is zero.
        $this->assertSame(
            range(1, count(HealthCheckDepartment::cases())),
            array_column($steps, 'index'),
        );

        // Five questions each, thirty-five in all - the arithmetic the
        // scoring depends on.
        foreach ($steps as $step) {
            $this->assertCount(5, $step['questions'], $step['department'].' should carry five questions');
        }
    }

    #[Test]
    public function the_steps_keep_the_instruments_own_order(): void
    {
        // Reordering the departments reorders the instrument, so the form may
        // not impose an order of its own - not alphabetical, not by id.
        $steps = HealthCheckSteps::build($this->publish());

        $this->assertSame(
            array_map(fn (HealthCheckDepartment $d) => $d->value, HealthCheckDepartment::cases()),
            array_column($steps, 'department'),
        );
    }

    #[Test]
    public function every_step_is_rendered_by_the_server(): void
    {
        // The whole form is one POST. If the server ever started rendering
        // one step at a time, Back and Continue would become requests, the
        // page would stop working without scripting, and a visitor on an
        // exhibition hall's WiFi would be one dropped request from losing
        // thirty answers.
        $questions = $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $this->assertSame(
            count(HealthCheckDepartment::cases()) + 1,
            substr_count($html, 'data-hc-step="'),
            'Every step must be in the page the server sends.',
        );

        // And exactly one <form>, posting once.
        $this->assertSame(1, substr_count($html, '<form method="POST"'));

        foreach ($questions as $question) {
            $this->assertStringContainsString('data-hc-question="'.$question->getKey().'"', $html);
        }
    }

    #[Test]
    public function no_step_is_hidden_in_the_html_the_server_sends(): void
    {
        // The stepper hides the other steps after it boots. If the server did
        // it, the page with scripting switched off would show one step and no
        // way to reach the rest.
        $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $this->assertSame(
            0,
            preg_match('/<section[^>]*data-hc-step[^>]*\shidden/i', $html),
            'No step may arrive hidden.',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Coming back from a refusal
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_missing_rating_reopens_the_department_it_belongs_to(): void
    {
        $questions = $this->publish();
        $steps = HealthCheckSteps::build($questions);

        // A question in the fourth department.
        $question = $questions[17];
        $errors = new MessageBag(['ratings.'.$question->getKey() => 'Please choose a rating.']);

        $expected = collect($steps)
            ->firstWhere('department', $question->department->value)['index'];

        $this->assertSame($expected, HealthCheckSteps::firstStepWithError($steps, $errors));
    }

    #[Test]
    public function a_bad_email_reopens_the_details_step_even_with_ratings_missing(): void
    {
        // An invalid email is worth fixing before the answers attached to it,
        // and the details step is also where the summary of the refusal is
        // read.
        $questions = $this->publish();
        $steps = HealthCheckSteps::build($questions);

        $errors = new MessageBag([
            'email' => 'The email must be valid.',
            'ratings.'.$questions[17]->getKey() => 'Please choose a rating.',
        ]);

        $this->assertSame(HealthCheckSteps::DETAILS, HealthCheckSteps::firstStepWithError($steps, $errors));
    }

    #[Test]
    public function a_fresh_form_opens_on_the_details_step(): void
    {
        $steps = HealthCheckSteps::build($this->publish());

        $this->assertSame(HealthCheckSteps::DETAILS, HealthCheckSteps::firstStepWithError($steps, new MessageBag));

        $this->get('/health-check')
            ->assertOk()
            ->assertSee('data-hc-initial-step="0"', escape: false);
    }

    #[Test]
    public function a_refusal_sends_the_visitor_back_to_the_step_at_fault(): void
    {
        $questions = $this->publish();

        $payload = [
            'visitor_name' => 'Rupal Mehta',
            'company_name' => 'Navrangpura Precision Castings',
            'mobile' => '9825043311',
            'email' => 'rupal@navrangpuracastings.test',
            'submission_token' => str_repeat('a', 32),
            'ratings' => [],
        ];

        foreach ($questions as $question) {
            $payload['ratings'][$question->getKey()] = 3;
        }

        // Drop one answer from the fourth department.
        $missing = $questions[17];
        unset($payload['ratings'][$missing->getKey()]);

        $expected = collect(HealthCheckSteps::build($questions))
            ->firstWhere('department', $missing->department->value)['index'];

        // Post, be refused, then follow the redirect as a browser does: the
        // errors are flashed, and the next GET is what has to reopen the
        // right step.
        $this->from('/health-check')
            ->post('/health-check', $payload)
            ->assertRedirect('/health-check');

        $this->get('/health-check')
            ->assertOk()
            ->assertSee('data-hc-initial-step="'.$expected.'"', escape: false);
    }

    /*
    |--------------------------------------------------------------------------
    | What the page may not say
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_form_does_not_promise_to_send_anything_back(): void
    {
        // It used to say the details were needed "so we can send your results
        // back", and that results were "reviewed before they are sent to
        // you". Nothing is sent: a person reviews the assessment internally
        // and decides what to do. A promise the application cannot keep is
        // worse on a lead-generation form than on any other page.
        $this->publish();

        $response = $this->get('/health-check')->assertOk();

        foreach ([
            'send your results back',
            'sent to you',
            'send you',
            'emailed to you',
            'your report',
        ] as $promise) {
            $response->assertDontSee($promise, escape: true);
        }

        $response->assertSee('identify and review your', escape: true);
    }

    #[Test]
    public function the_confirmation_still_says_only_that_it_arrived(): void
    {
        $questions = $this->publish();

        $payload = [
            'visitor_name' => 'Rupal Mehta',
            'company_name' => 'Navrangpura Precision Castings',
            'mobile' => '9825043311',
            'email' => 'rupal@navrangpuracastings.test',
            'submission_token' => str_repeat('b', 32),
            'ratings' => $questions->mapWithKeys(fn ($q) => [$q->getKey() => 4])->all(),
        ];

        $response = $this->post('/health-check', $payload)->assertOk();

        $response->assertSee('Thank you. Your assessment has been submitted to TotheIdea.', escape: true);

        // Still no result of any kind, however the page is styled.
        foreach (['out of 175', '140', 'score', 'band', '%'] as $leak) {
            $response->assertDontSee($leak, escape: true);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Colour
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function every_department_has_an_accent_and_an_icon_of_its_own(): void
    {
        $styles = DepartmentStyle::all();

        $this->assertCount(count(HealthCheckDepartment::cases()), $styles);

        // Distinct, or the accent says nothing.
        $this->assertCount(count($styles), array_unique(array_column($styles, 'accent')));
        $this->assertCount(count($styles), array_unique(array_column($styles, 'icon')));
        $this->assertCount(count($styles), array_unique(array_column($styles, 'slug')));

        foreach ($styles as $department => $style) {
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $style['accent'], $department);
        }
    }

    #[Test]
    public function colour_is_never_the_only_thing_that_names_a_department(): void
    {
        // A visitor who cannot tell emerald from teal must still know where
        // they are, so every department is also named and numbered on screen.
        $this->publish();

        $response = $this->get('/health-check')->assertOk();

        foreach (HealthCheckDepartment::cases() as $position => $department) {
            $response->assertSee($department->value, escape: true);
            $response->assertSee('Department '.($position + 1).' of 7', escape: true);
        }
    }

    // ----------------------------------------------- the public introduction

    #[Test]
    public function the_page_leads_with_the_public_name_as_its_only_h1(): void
    {
        $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $this->assertSame(
            1,
            substr_count($html, '<h1'),
            'The public name is the page heading, and a page has one.',
        );

        $this->assertMatchesRegularExpression(
            '/<h1[^>]*>\s*'.preg_quote(ManufacturingHealthCheck::PUBLIC_NAME, '/').'\s*<\/h1>/',
            $html,
            'The public name must be the H1 itself, not a line near it.',
        );
    }

    /**
     * The instrument's recorded name is NOT on the public page.
     *
     * ManufacturingHealthCheck::TITLE is what every approved report says it
     * measured, and it has to keep saying that. The page a visitor reads is
     * branding and moves independently. If the two ever appear together on
     * this page it means somebody has collapsed the constants back into one,
     * and the next rebrand will silently rewrite what historical reports claim.
     */
    #[Test]
    public function the_public_page_does_not_show_the_instruments_recorded_name(): void
    {
        $this->publish();

        $this->get('/health-check')
            ->assertOk()
            ->assertSee(ManufacturingHealthCheck::PUBLIC_NAME, escape: true)
            ->assertDontSee(ManufacturingHealthCheck::TITLE, escape: true);
    }

    #[Test]
    public function the_tagline_sits_under_the_heading_and_the_time_sits_under_that(): void
    {
        $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $heading = strpos($html, ManufacturingHealthCheck::PUBLIC_NAME);
        $tagline = strpos($html, e(ManufacturingHealthCheck::PUBLIC_TAGLINE));
        $minutes = strpos($html, 'About 10 minutes');

        $this->assertNotFalse($heading);
        $this->assertNotFalse($tagline, 'The tagline must be on the page.');
        $this->assertNotFalse($minutes, 'The time estimate stays beneath the tagline.');

        $this->assertLessThan($tagline, $heading);
        $this->assertLessThan($minutes, $tagline);
    }

    /**
     * THE TAGLINE'S NUMBERS ARE THE INSTRUMENT'S NUMBERS.
     *
     * The line is written out rather than interpolated, because the client
     * wrote the sentence. That is a reasonable choice and a quiet trap: a
     * questionnaire that ever changed shape would leave three wrong figures on
     * the page that sells it, and nothing would say so. This is what says so.
     */
    #[Test]
    public function every_number_in_the_tagline_is_true_of_the_published_instrument(): void
    {
        $questions = $this->publish();

        $departments = count(HealthCheckDepartment::cases());
        $stages = count(ProductivityStage::cases());

        $this->assertStringContainsString(
            $departments.' Departments.',
            ManufacturingHealthCheck::PUBLIC_TAGLINE,
            'The tagline names a different number of departments from the instrument.',
        );

        $this->assertStringContainsString(
            $stages.' Management Pillars.',
            ManufacturingHealthCheck::PUBLIC_TAGLINE,
            'The five management pillars are the five ProductivityStage cases.',
        );

        $this->assertStringContainsString(
            $questions->count().' Questions.',
            ManufacturingHealthCheck::PUBLIC_TAGLINE,
            'The tagline names a different number of questions from the published version.',
        );

        $this->assertSame(ManufacturingHealthCheck::QUESTION_COUNT, $questions->count());
    }

    /**
     * The counts the tagline now carries are not ALSO listed beside it.
     *
     * They were two separate labels before, computed from the instrument. The
     * tagline states them, so repeating them is noise on the one screen where
     * a visitor decides whether to start at all.
     */
    #[Test]
    public function the_separate_department_and_question_labels_are_gone(): void
    {
        $questions = $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $this->assertStringNotContainsString(count(HealthCheckDepartment::cases()).' departments', $html);
        $this->assertStringNotContainsString($questions->count().' questions<', $html);
    }

    /**
     * Neither line is cut off to fit.
     *
     * The heading is long and the tagline is longer, and a phone is narrow.
     * They are meant to wrap - so nothing on the hero may truncate, clip, or
     * hold them to one line.
     */
    #[Test]
    public function the_heading_and_tagline_are_allowed_to_wrap(): void
    {
        $this->publish();

        $html = $this->get('/health-check')->assertOk()->getContent();

        $start = strpos($html, '<header');
        $end = strpos($html, '</header>');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        $hero = substr($html, $start, $end - $start);

        foreach (['truncate', 'whitespace-nowrap', 'text-ellipsis', 'line-clamp-'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $hero,
                "The hero must let both lines wrap; [{$forbidden}] stops that.",
            );
        }
    }
}
