<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class DebriefController
{
    public function index(): JsonResponse
    {
        return ApiResponse::success(['debriefs' => []]);
    }

    /**
     * Stub: the route exists and is reachable, but the read model does not land
     * until the debrief detail task. The message is deliberately distinct from
     * the host's generic API 404 ('Not found') so a test can tell "this
     * controller answered" apart from "no route matched".
     */
    public function show(string $id): JsonResponse
    {
        return ApiResponse::error('Debrief not found.', 404);
    }
}
