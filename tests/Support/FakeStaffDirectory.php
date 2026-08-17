<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Tests\Support;

/**
 * Test double for Vctrs\Plugins\StaffHub\StaffDirectory.
 *
 * Signature is pinned to CURRENT core:
 *   listAssignable(string, string, ?string, ?string, int): array
 *   lookup(string, string, string, bool = false): ?array
 *
 * Bind with app()->instance(StaffDirectory::class, new FakeStaffDirectory([...]))
 * — test-only, never a src/ change.
 *
 * Nothing autoloads this namespace (tests/bootstrap.php maps only
 * Vctrs\Plugins\VbDepartureDebrief\ → PLUGIN_SRC/src, and the host's composer
 * autoload-dev maps Tests\ → tests/), so a consuming test must
 * `require_once __DIR__.'/Support/FakeStaffDirectory.php';` before use.
 */
class FakeStaffDirectory
{
    /** @param array<int, array<string, mixed>> $employees */
    public function __construct(private array $employees = []) {}

    /** @return array<int, array<string, mixed>> */
    public function listAssignable(
        string $tenantType,
        string $tenantId,
        ?string $departmentId = null,
        ?string $search = null,
        int $limit = 100,
    ): array {
        $rows = array_filter(
            $this->employees,
            fn (array $e): bool => ($e['is_active'] ?? true) && ($e['status'] ?? 'active') === 'active',
        );

        if ($search !== null && $search !== '') {
            $rows = array_filter(
                $rows,
                fn (array $e): bool => stripos((string) ($e['display_name'] ?? ''), $search) !== false,
            );
        }

        // Mirrors the real seam: listAssignable() projects StaffHubEmployee::SAFE_FIELDS,
        // which carries NEITHER work_email NOR personal_email. There is no
        // $includePii on this method — PII is only ever reachable via lookup().
        return array_map(
            function (array $e): array {
                unset($e['work_email'], $e['personal_email']);

                return $e;
            },
            array_slice(array_values($rows), 0, $limit),
        );
    }

    /** @return array<string, mixed>|null */
    public function lookup(
        string $tenantType,
        string $tenantId,
        string $id,
        bool $includePii = false,
    ): ?array {
        foreach ($this->employees as $e) {
            if (($e['id'] ?? null) !== $id) {
                continue;
            }

            // Mirrors the real seam: a terminated employee is invisible.
            if (! ($e['is_active'] ?? true) || ($e['status'] ?? 'active') !== 'active') {
                return null;
            }

            $out = $e;
            if (! $includePii) {
                unset($out['work_email']);
            }
            unset($out['personal_email']);

            return $out;
        }

        return null;
    }

    public function staffIdForUser(string $tenantType, string $tenantId, string $userId): ?string
    {
        foreach ($this->employees as $e) {
            if (($e['user_id'] ?? null) === $userId) {
                return (string) $e['id'];
            }
        }

        return null;
    }
}
