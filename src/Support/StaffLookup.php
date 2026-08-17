<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

use Vctrs\Plugins\StaffHub\StaffDirectory;

/**
 * The single guarded entry point to the staff-hub seam.
 *
 * The standalone test harness — and a real host with staff-hub disabled — may
 * not have StaffDirectory at all, so every call is guarded and degrades to an
 * empty/null result rather than fataling. This is why Debrief snapshots the
 * employee identity at open time: once the sibling is gone, or once the
 * employee is terminated (lookup() filters is_active AND status='active'),
 * nothing here can resolve them again.
 *
 * Nothing else in this plugin may reference StaffDirectory directly — this is
 * the choke-point, so a disabled sibling degrades in exactly one place.
 */
final class StaffLookup
{
    public static function available(): bool
    {
        return class_exists(StaffDirectory::class) && app()->bound(StaffDirectory::class);
    }

    /** @return array<int, array<string, mixed>> */
    public static function listAssignable(
        string $tenantType,
        string $tenantId,
        ?string $search = null,
        int $limit = 100,
    ): array {
        if (! self::available()) {
            return [];
        }

        try {
            return app(StaffDirectory::class)
                ->listAssignable($tenantType, $tenantId, null, $search, $limit);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * $includePii adds work_email ONLY. The CALLER must have already asserted
     * staff.pii.view.rooftop via PermissionResolver::grants() — this method
     * does not gate, it only projects.
     *
     * @return array<string, mixed>|null
     */
    public static function lookup(
        string $tenantType,
        string $tenantId,
        string $id,
        bool $includePii = false,
    ): ?array {
        if (! self::available()) {
            return null;
        }

        try {
            return app(StaffDirectory::class)->lookup($tenantType, $tenantId, $id, $includePii);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
