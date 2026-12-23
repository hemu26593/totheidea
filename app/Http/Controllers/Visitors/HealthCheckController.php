<?php

declare(strict_types=1);

namespace App\Http\Controllers\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Visitors\SubmitHealthCheckRequest;
use App\Models\VisitorAssessmentVersion;
use App\Support\Visitors\HealthCheckSteps;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * The public Manufacturing Business Health Check 360° (ADR-020).
 *
 * THE SECOND UNAUTHENTICATED SURFACE, and a different kind of thing from the
 * first. The external form surface (ADR-015) is a CAPABILITY: a secret token
 * names one enrolment, and everything depends on proving it. This is an
 * ADDRESS: a permanent public path that names nobody, expires never, and
 * authorises nothing - because there is nothing behind it to authorise. A
 * stranger can see a blank form and post one. That is the entire surface.
 *
 * WHAT IT CANNOT DO, structurally rather than by checking:
 *   - read any stored record. Not an assessment, not a lead, not a customer.
 *     The only query it makes is for the published questions.
 *   - accept any id of an existing row. There is no assessment id, customer
 *     id, enrolment id, version id or question id in its input that it trusts;
 *     the version and its questions are resolved server-side.
 *   - tell a visitor anything about a previous assessment. A repeat is
 *     recognised internally and shown on the internal screens only - a
 *     stranger who learns that their company is already in the system has been
 *     told something about that business nobody authorised telling them.
 *   - create a customer, enrolment, batch assignment or access grant. The
 *     service it calls takes none of them (ADR-019).
 *
 * PLAIN HTML, NOT LIVEWIRE, and that is deliberate twice over. A visitor is on
 * an unknown phone on an exhibition hall's WiFi, so the form has to work with
 * no JavaScript and survive one bad request rather than a stream of them. And
 * a Livewire component is a set of callable endpoints: exposing one to
 * anonymous callers means every public method on it is a public endpoint
 * forever. A form that posts once has one.
 *
 * THIN. It resolves the published version, renders it, hands the request to
 * VisitorAssessmentService and renders the result. It validates nothing itself
 * (SubmitHealthCheckRequest), decides nothing about scoring (HealthCheckScorer)
 * and holds no rule of its own.
 */
class HealthCheckController extends Controller
{
    /**
     * The one thing a visitor is told, and the whole of it.
     *
     * No score, no band, no comparison, no "we already have you on file", and
     * no copy of their answers. What the assessment says about a business is
     * reviewed internally before anybody is told anything, which is the
     * sequence the whole module exists to protect - so the confirmation says
     * that it arrived and stops.
     */
    public const CONFIRMATION = 'Thank you. Your assessment has been submitted to TotheIdea.';

    public function __construct(
        private readonly ManufacturingHealthCheck $healthCheck,
        private readonly VisitorAssessmentService $assessments,
    ) {}

    /**
     * Open the form.
     */
    public function show(Request $request): View|Response
    {
        $version = $this->healthCheck->publishedVersion();

        if ($version === null) {
            return $this->unavailable();
        }

        return $this->form($version);
    }

    /**
     * Record the assessment.
     *
     * RENDERS THE CONFIRMATION DIRECTLY rather than redirecting to it. A
     * visitor who reloads the confirmation page re-posts the same form, which
     * carries the same submission token, which the service recognises as the
     * sitting it has already recorded - so a reload shows the same thank-you
     * and writes nothing. A redirect would need a flashed session value to
     * survive instead, and would show an expired page to the one visitor whose
     * session had timed out while they were filling in thirty-five questions.
     */
    public function store(SubmitHealthCheckRequest $request): View|Response
    {
        $version = $this->healthCheck->publishedVersion();

        if ($version === null) {
            return $this->unavailable();
        }

        // Recorded against the version resolved HERE, never one named in the
        // request. The token makes this idempotent: a double-tapped Submit and
        // a POST the browser retried both leave exactly one assessment.
        $this->assessments->recordAgainst(
            version: $version,
            details: $request->details(),
            ratings: $request->ratings(),
            ip: $request->ip(),
            submissionToken: $request->submissionToken(),
        );

        // The assessment itself is deliberately not passed to the view. There
        // is nothing on it a visitor is shown, and a view that cannot reach it
        // cannot start showing one.
        return response()->view('visitors.submitted', [
            'confirmation' => self::CONFIRMATION,
        ]);
    }

    private function form(VisitorAssessmentVersion $version): View
    {
        $questions = $version->questions()->get();

        // The steps are derived from the published questions, so a department
        // cannot appear on the form that the instrument does not ask about,
        // and the numbering cannot drift from what is rendered.
        $steps = HealthCheckSteps::build($questions);

        return view('visitors.health-check', [
            'version' => $version,
            'questions' => $questions,
            'steps' => $steps,
            // Which step to open on. Zero for a fresh form; after a refusal,
            // the step the refusal is about - a visitor who missed one rating
            // in Quality Control lands back in Quality Control rather than at
            // the top of a form they have already filled in.
            'initialStep' => HealthCheckSteps::firstStepWithError($steps, $this->errorBag()),
            'scale' => ManufacturingHealthCheck::SCALE,
            // The PUBLIC name, which is what the browser tab and the heading
            // both have to say. TITLE is the instrument's recorded name - it
            // belongs to the data and to every report drafted from it, not to
            // the page that sells the form.
            'title' => ManufacturingHealthCheck::PUBLIC_NAME,
            // A fresh sitting, unless the visitor is being shown the form
            // again after a validation refusal - in which case it is still the
            // same sitting and keeps its token.
            'submissionToken' => $this->submissionToken(),
        ]);
    }

    /**
     * The errors this render is showing, if it is a re-render after a refusal.
     *
     * Read from the session's bag rather than taken as an argument, because
     * show() is also reached by the redirect Laravel performs after a failed
     * POST - at which point the errors are in the session and nothing is
     * passed down.
     */
    private function errorBag(): MessageBag
    {
        $errors = session('errors');

        return $errors instanceof ViewErrorBag
            ? $errors->getBag('default')
            : new MessageBag;
    }

    /**
     * Thirty-two hex characters from the CSPRNG.
     *
     * Server-side, so a client cannot choose it, and random rather than
     * derived from the visitor's details, so two people at one company filling
     * the form in at the same stall do not collide.
     */
    private function submissionToken(): string
    {
        $previous = (string) old('submission_token', '');

        return preg_match('/^[0-9a-f]{32}$/', $previous) === 1
            ? $previous
            : bin2hex(random_bytes(16));
    }

    /**
     * Nothing is published yet.
     *
     * A printed QR code cannot be recalled, so this path has to be a page
     * rather than an exception: somebody scanning a banner must be told the
     * form is not ready, not shown a stack trace. 503 so that a crawler or an
     * uptime check reads it as temporary, which it is.
     */
    private function unavailable(): Response
    {
        return response()->view('visitors.unavailable', [
            // Same public surface, so the same public name: a visitor who
            // scanned the banner should not be told the form is unavailable
            // under a product name they have never seen.
            'title' => ManufacturingHealthCheck::PUBLIC_NAME,
        ], 503);
    }
}
