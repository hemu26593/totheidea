<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\VisitorAssessment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A visitor's assessment is on the record (ADR-023).
 *
 * WHY AN EVENT AND NOT A DIRECT CALL. VisitorAssessmentService recording a
 * report draft itself would make the module that writes answers depend on the
 * module that interprets them, and the recorder is deliberately narrow:
 * ADR-019 made its signature the guarantee that nothing about a customer, an
 * enrolment or an internal user passes through it. An event keeps that true
 * while still making the draft automatic on EVERY recording path, which a
 * call from the controller would not - the console and any future importer
 * would quietly skip it.
 *
 * ShouldDispatchAfterCommit IS THE WHOLE POINT, not decoration. Recording is
 * one transaction: the assessment, thirty-five ratings and thirteen scores.
 * The framework holds this event until that transaction commits and DISCARDS
 * it if the transaction rolls back - which is exactly what happens when two
 * concurrent submissions race on the submission token and the loser unwinds.
 * So the brief's "queue generation only after the database transaction
 * commits" is enforced by the framework rather than by remembering to, and a
 * rolled-back submission queues nothing.
 *
 * IT CARRIES THE MODEL, UNLIKE A JOB. Listeners here run in-process, in the
 * same request, against the row that was just written - there is no
 * serialisation boundary for a snapshot to go stale across. The job the
 * listener dispatches carries an id, because that one does cross it.
 */
class VisitorAssessmentRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly VisitorAssessment $assessment) {}
}
