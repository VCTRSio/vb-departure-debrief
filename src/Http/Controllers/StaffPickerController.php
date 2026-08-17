<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

class StaffPickerController
{
    /**
     * Assignable = still ACTIVE. That is the whole point: a debrief can only
     * be opened before termination. Returns [] with available=false when
     * staff-hub is not installed, so the UI can say so plainly.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'sometimes|string|max:120',
            'limit' => 'sometimes|integer|min:1|max:200',
        ]);

        $ctx = app(TenantContext::class);

        return ApiResponse::success([
            'available' => StaffLookup::available(),
            'staff' => StaffLookup::listAssignable(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $validated['search'] ?? null,
                (int) ($validated['limit'] ?? 100),
            ),
        ]);
    }
}
