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
}
