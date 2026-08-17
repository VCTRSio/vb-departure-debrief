<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\DebriefController;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\StaffPickerController;

/**
 * Session-authed client-fetch API. Every route carries its own coarse `can:`
 * gate; fine-grained and PII gates live in the controller bodies via
 * PermissionResolver::grants(). Responses use the ApiResponse envelope.
 */
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-departure-debrief')
    ->name('vb-departure-debrief.api.')
    ->group(function () {
        Route::get('/debriefs', [DebriefController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->name('debriefs.index');

        Route::get('/debriefs/{id}', [DebriefController::class, 'show'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.show');

        Route::post('/debriefs', [DebriefController::class, 'store'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('debriefs.store');

        Route::put('/debriefs/{id}', [DebriefController::class, 'update'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.update');

        // Assignable = still active. Opening a debrief after termination is
        // impossible by design, so the picker only ever offers active staff.
        Route::get('/staff/assignable', [StaffPickerController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('staff.assignable');
    });
