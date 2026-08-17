<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Rbac\PermissionResolver;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\EmployeeNotResolvableException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

class DebriefController
{
    /**
     * The message is deliberately distinct from the host's generic API 404
     * ('Not found') so a test can tell "this controller answered" apart from
     * "no route matched". tests/SignedInstallBootTest.php pins this exact
     * string — change it there too, or that proof fails for a reason that has
     * nothing to do with signed install + boot.
     */
    private const NOT_FOUND = 'Debrief not found.';

    public function __construct(private readonly DebriefService $service) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:draft,in_progress,completed,cancelled',
            'limit' => 'sometimes|integer|min:1|max:100',
            'offset' => 'sometimes|integer|min:0',
        ]);

        // HR worklist order: urgent first, then soonest last day. Rows with no
        // last day sort last rather than ahead of everything.
        $debriefs = Debrief::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN urgency = ? THEN 0 ELSE 1 END', [Debrief::URGENCY_URGENT])
            ->orderByRaw('last_day IS NULL, last_day ASC')
            ->limit((int) ($validated['limit'] ?? 50))
            ->offset((int) ($validated['offset'] ?? 0))
            ->get()
            ->map(fn (Debrief $d) => $d->only(Debrief::SAFE_FIELDS))
            ->all();

        return ApiResponse::success(['debriefs' => $debriefs]);
    }

    public function show(string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error(self::NOT_FOUND, 404);
        }

        $responses = DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (DebriefResponse $r) => $r->only(DebriefResponse::SAFE_FIELDS))
            ->all();

        // PII gate: the SERVER decides. PermissionResolver over
        // TenantContext::permissions() — this is NOT $user->can().
        // Legitimately null once the employee is terminated, because the seam
        // filters them out; the identity snapshot on the row carries on.
        $workEmail = null;
        if (app(PermissionResolver::class)->grants($ctx->permissions(), 'staff.pii.view.rooftop')) {
            $staff = StaffLookup::lookup(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $debrief->employee_id,
                includePii: true,
            );
            $email = $staff['work_email'] ?? null;
            $workEmail = is_string($email) ? $email : null;
        }

        return ApiResponse::success([
            'debrief' => $debrief->only(Debrief::SAFE_FIELDS),
            'responses' => $responses,
            'workEmail' => $workEmail,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employeeId' => 'required|uuid',
            // HR-entered, NOT derived: hire_date and termination_date are not in
            // the staff seam's SAFE_FIELDS, so they can never be read from it.
            'lastDay' => 'sometimes|nullable|date',
            'tenureYears' => 'sometimes|nullable|numeric|min:0|max:99.9',
            'departureReason' => 'sometimes|nullable|string|in:voluntary,involuntary,retirement,other',
        ]);

        try {
            $debrief = $this->service->open($validated, app(TenantContext::class));
        } catch (EmployeeNotResolvableException $e) {
            // Client-correctable, not a server fault. Deliberately NOT a bare
            // `catch (RuntimeException)`: QueryException extends PDOException
            // extends RuntimeException, so that would answer a DB failure with
            // a 422 carrying raw SQL.
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success(['debrief' => $debrief->only(Debrief::SAFE_FIELDS)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'lastDay' => 'sometimes|nullable|date',
            'tenureYears' => 'sometimes|nullable|numeric|min:0|max:99.9',
            'departureReason' => 'sometimes|nullable|string|in:voluntary,involuntary,retirement,other',
            'status' => 'sometimes|string|in:cancelled',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error(self::NOT_FOUND, 404);
        }

        $map = [
            'lastDay' => 'last_day',
            'tenureYears' => 'tenure_years',
            'departureReason' => 'departure_reason',
            'status' => 'status',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $validated)) {
                $debrief->{$col} = $validated[$in];
            }
        }
        $debrief->save();

        return ApiResponse::success(['debrief' => $debrief->refresh()->only(Debrief::SAFE_FIELDS)]);
    }
}
