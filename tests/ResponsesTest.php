<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\DebriefNotOpenException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const RESP_EMP_ID = '55555555-5555-5555-5555-555555555555';

function openTestDebrief(): array
{
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => RESP_EMP_ID,
        'lastDay' => now()->addDays(7)->toDateString(),
    ], $ctx);

    return [$debrief, $ctx];
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => RESP_EMP_ID,
        'display_name' => 'Sam Okafor',
        'department_name' => 'Parts',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('promotes draft to in_progress on the first real answer', function () {
    [$debrief, $ctx] = openTestDebrief();
    expect($debrief->status)->toBe(Debrief::STATUS_DRAFT);

    $response = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();
    app(DebriefService::class)->answer($response, 'I ran the parts counter every morning.', $ctx);

    expect(Debrief::findOrFail($debrief->id)->status)->toBe(Debrief::STATUS_IN_PROGRESS);
    expect($response->refresh()->answer_text)->toBe('I ran the parts counter every morning.');
    expect($response->answered_at)->not->toBeNull();
    expect($response->answered_by_user_id)->toBe($ctx->userId());
});

it('does not promote on a blank or whitespace-only answer', function () {
    [$debrief, $ctx] = openTestDebrief();
    $response = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();

    app(DebriefService::class)->answer($response, '   ', $ctx);

    expect(Debrief::findOrFail($debrief->id)->status)->toBe(Debrief::STATUS_DRAFT);
    expect($response->refresh()->answered_at)->toBeNull();
});

it('appends an ad-hoc question after every seeded question', function () {
    [$debrief] = openTestDebrief();
    $seeded = DebriefResponse::where('debrief_id', $debrief->id)->count();

    $added = app(DebriefService::class)->addQuestion(
        $debrief, 'Risks & Landmines', 'Who else knows the alarm code?', DebriefResponse::SOURCE_AI,
    );

    expect($added->sort_order)->toBe($seeded);
    expect($added->question_key)->toBeNull();
    expect($added->question_source)->toBe(DebriefResponse::SOURCE_AI);
    expect(DebriefResponse::where('debrief_id', $debrief->id)->count())->toBe($seeded + 1);
});

it('completes the debrief and stamps the summary source', function () {
    Event::fake([FeedEventRequested::class]);
    [$debrief, $ctx] = openTestDebrief();

    $completed = app(DebriefService::class)->complete(
        $debrief, '## Handover\n\nParts counter opens at 07:00.', Debrief::SUMMARY_SOURCE_AI_ASSISTED, $ctx,
    );

    expect($completed->status)->toBe(Debrief::STATUS_COMPLETED);
    expect($completed->completed_at)->not->toBeNull();
    expect($completed->summary_source)->toBe(Debrief::SUMMARY_SOURCE_AI_ASSISTED);
    expect($completed->summary_markdown)->toContain('Parts counter opens at 07:00.');

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'departure_debrief.completed');
});

it('refuses to complete an already-completed debrief', function () {
    [$debrief, $ctx] = openTestDebrief();
    app(DebriefService::class)->complete($debrief, 'first', Debrief::SUMMARY_SOURCE_MANUAL, $ctx);

    expect(fn () => app(DebriefService::class)->complete($debrief->refresh(), 'second', Debrief::SUMMARY_SOURCE_MANUAL, $ctx))
        ->toThrow(DebriefNotOpenException::class);
});
