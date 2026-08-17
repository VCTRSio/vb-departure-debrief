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

/**
 * Departure Debrief — plugin module contract.
 *
 * Constructed by the host as new self(PluginManifest $manifest, string $dir).
 * This is NOT a Laravel ServiceProvider: no boot(), no $this->app.
 *
 * WIDGET CONTRACT: every key returned by widgets() must also appear in
 * manifest.json widgets[], and vice versa. Declare one without the other and
 * the dashboard card renders, then 404s. Widgets land in Task 10.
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

    public function widgets(): array
    {
        return [];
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
