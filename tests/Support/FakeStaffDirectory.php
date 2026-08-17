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
    /**
     * Mirrors Vctrs\Plugins\StaffHub\Models\StaffHubEmployee::SAFE_FIELDS
     * (vctrbase-php/plugins/staff-hub/src/Models/StaffHubEmployee.php). The real
     * seam PROJECTS this list — a caller can never see a column outside it. Keep
     * this copy in sync with that const; if core adds a field, add it here too.
     *
     * Deliberately absent (and load-bearing for this plugin's design):
     * hire_date, termination_date, probation_ends_at, work_phone, personal_phone,
     * personal_email, hr_notes, user_id. Tenure and last-day are HR-entered on our
     * own record precisely BECAUSE the seam cannot supply them — a fake that leaked
     * hire_date would let an implementation derive tenure from a source production
     * returns null for, and watch the test go green.
     *
     * @var list<string>
     */
    private const SAFE_FIELDS = [
        'id', 'tenant_type', 'tenant_id', 'employee_number', 'display_name', 'title',
        'department_id', 'department_name', 'employment_type', 'status',
        'profile_photo_url', 'is_active', 'created_at', 'updated_at', 'edited_at', 'edited_by_id',
    ];

    /** @param array<int, array<string, mixed>> $employees */
    public function __construct(private array $employees = []) {}

    /**
     * Project a seeded row down to $fields, exactly as the real seam's
     * ->only(...) does. Keys the seed did not supply stay absent (the real query
     * selects only these columns, so no caller can distinguish).
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function project(array $row, array $fields): array
    {
        return array_intersect_key($row, array_flip($fields));
    }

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

        // Mirrors the real seam: listAssignable() projects StaffHubEmployee::SAFE_FIELDS
        // and takes NO $includePii — work_email is only ever reachable via lookup().
        return array_map(
            fn (array $e): array => self::project($e, self::SAFE_FIELDS),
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

            // Mirrors the real seam's StaffDirectory::fields($includePii):
            // SAFE_FIELDS, plus work_email — and ONLY work_email — when the caller
            // has asserted the PII permission. personal_email is never exposed.
            return self::project(
                $e,
                $includePii ? [...self::SAFE_FIELDS, 'work_email'] : self::SAFE_FIELDS,
            );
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
