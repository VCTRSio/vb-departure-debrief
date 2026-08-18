<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief;

use App\Events\FeedEventRequested;
use App\Plugins\Contracts\PluginModule;
use App\Plugins\Contracts\ProvidesScheduledTasks;
use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbDepartureDebrief\Jobs\ChaseOpenDebriefsJob;
use Vctrs\Plugins\VbDepartureDebrief\Listeners\StaffHubEventListener;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;

/**
 * Departure Debrief — plugin module contract.
 *
 * Constructed by the host as new self(PluginManifest $manifest, string $dir).
 * This is NOT a Laravel ServiceProvider: no boot(), no $this->app.
 *
 * WIDGET CONTRACT: every key returned by widgets() must also appear in
 * manifest.json widgets[], and vice versa. Declare one without the other and
 * the dashboard card renders, then 404s. WidgetsTest pins the two sets equal.
 */
class VbDepartureDebriefServiceProvider implements PluginModule, ProvidesScheduledTasks
{
    public function __construct(
        private readonly PluginManifest $manifest,
        private readonly string $dir,
    ) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');

        // staff-hub reports employee terminations on the shared feed event.
        // The listener ESCALATES an already-open debrief; it never creates one.
        Event::listen(FeedEventRequested::class, [StaffHubEventListener::class, 'handle']);
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    /**
     * WIDGET CONTRACT: every key here must also appear in manifest.json
     * widgets[], and vice versa. Tenant context is resolved AT CALL TIME
     * inside each resolver, never captured at registration; BelongsToTenant
     * scopes each query, so there is never a hand-written tenant filter.
     */
    public function widgets(): array
    {
        return [
            'vb-departure-debrief.openDebriefs' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    $count = Debrief::query()
                        ->whereNull('deleted_at')
                        ->whereIn('status', Debrief::OPEN_STATUSES)
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => ['label' => 'Open departure debriefs', 'value' => $count],
                    ];
                },
            ],
            'vb-departure-debrief.overdueDebriefs' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    // Strictly past the last day: a debrief whose last day is
                    // today is not yet overdue.
                    $count = Debrief::query()
                        ->whereNull('deleted_at')
                        ->whereIn('status', Debrief::OPEN_STATUSES)
                        ->whereNotNull('last_day')
                        ->whereDate('last_day', '<', now()->toDateString())
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => ['label' => 'Overdue departure debriefs', 'value' => $count],
                    ];
                },
            ],
            'vb-departure-debrief.recentCompletions' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    $rows = Debrief::query()
                        ->whereNull('deleted_at')
                        ->where('status', Debrief::STATUS_COMPLETED)
                        ->orderByDesc('completed_at')
                        ->limit(5)
                        ->get()
                        ->map(fn (Debrief $d): array => [
                            // The SNAPSHOT is what makes this renderable at
                            // all — the employee is long gone from the seam.
                            'label' => $d->employee_name,
                            'sublabel' => $d->employee_department_name,
                            'value' => $d->completed_at?->toDateString() ?? '',
                        ])
                        ->all();

                    return [
                        'type' => 'list',
                        'payload' => ['label' => 'Recently completed debriefs', 'rows' => $rows],
                    ];
                },
            ],
        ];
    }

    /** Abilities are declared in manifest.json, never here. */
    public function permissions(): array
    {
        return [];
    }

    /**
     * Daily per-tenant chase sweep. The key MUST match manifest.json jobs[] — a
     * drift between the two silently detaches the schedule (the vb-oem-cert bug).
     *
     * @return array<int, array{key: string, cron: string, perTenant: bool, job: class-string<\App\Plugins\Scheduling\PluginScheduledJob>}>
     */
    public function scheduledTasks(): array
    {
        return [
            [
                'key' => 'vb-departure-debrief/chase-open-debriefs',
                'cron' => '0 7 * * *',
                'perTenant' => true,
                'job' => ChaseOpenDebriefsJob::class,
            ],
        ];
    }
}
