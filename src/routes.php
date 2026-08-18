<?php

declare(strict_types=1);

use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\DebriefController;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\ExportController;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\ResponseController;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\StaffPickerController;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;

/**
 * `id` is a Postgres `uuid` column, so the route constraint must be the full
 * uuid SHAPE, not merely the uuid ALPHABET. A looser `[0-9a-f-]+` matches
 * `/debriefs/abc`, which then reaches find() and raises `invalid input syntax
 * for type uuid` — a 500 for what is plainly a client typo. Constrained here,
 * the router simply never matches and the request 404s.
 *
 * A local variable, not a const: Route::group() `require`s this file (not
 * require_once), so every provider boot in a long-lived process re-executes
 * it — a file-scoped const would be a redeclaration.
 */
$uuidPattern = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

/**
 * Session-authed client-fetch API. Every route carries its own coarse `can:`
 * gate; fine-grained and PII gates live in the controller bodies via
 * PermissionResolver::grants(). Responses use the ApiResponse envelope.
 */
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-departure-debrief')
    ->name('vb-departure-debrief.api.')
    ->group(function () use ($uuidPattern) {
        Route::get('/debriefs', [DebriefController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->name('debriefs.index');

        Route::get('/debriefs/{id}', [DebriefController::class, 'show'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->where('id', $uuidPattern)
            ->name('debriefs.show');

        // Read-gated so a department_manager (holds debriefs.read/manage but NOT
        // admin.manage) can learn whether the AI affordances should show. The
        // admin-gated host settings surface 403s for them, silently hiding AI;
        // this exposes just the two on/off flags behind the READ ability.
        Route::get('/config', function () {
            return ApiResponse::success([
                'aiEnabled' => DebriefSettings::aiEnabled(),
                'aiProvider' => DebriefSettings::aiProvider(),
            ]);
        })
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->name('config');

        // Its OWN ability — deliberately separate from debriefs.read: this file
        // concentrates the tenant's tribal knowledge plus candid feedback about
        // the employer, so a read-only viewer must NOT be able to download it.
        // Returns a raw file download (Content-Disposition: attachment), not the
        // ApiResponse envelope every other route uses.
        Route::get('/debriefs/{id}/export', [ExportController::class, 'show'])
            ->middleware('can:vb-departure-debrief.debriefs.export.rooftop')
            ->where('id', $uuidPattern)
            ->name('debriefs.export');

        Route::post('/debriefs', [DebriefController::class, 'store'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('debriefs.store');

        Route::put('/debriefs/{id}', [DebriefController::class, 'update'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', $uuidPattern)
            ->name('debriefs.update');

        // Assignable = still active. Opening a debrief after termination is
        // impossible by design, so the picker only ever offers active staff.
        Route::get('/staff/assignable', [StaffPickerController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('staff.assignable');

        Route::put('/debriefs/{id}/responses/{responseId}', [ResponseController::class, 'update'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where(['id' => $uuidPattern, 'responseId' => $uuidPattern])
            ->name('responses.update');

        Route::post('/debriefs/{id}/responses', [ResponseController::class, 'store'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', $uuidPattern)
            ->name('responses.store');

        Route::post('/debriefs/{id}/complete', [ResponseController::class, 'complete'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', $uuidPattern)
            ->name('debriefs.complete');

        Route::get('/question-bank', function () {
            return ApiResponse::success([
                'categories' => QuestionBank::categories(),
                'questions' => QuestionBank::questions(
                    DebriefSettings::includeCandidFeedback(),
                ),
            ]);
        })
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('question-bank');
    });
