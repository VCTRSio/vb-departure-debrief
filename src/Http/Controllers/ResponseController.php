<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\DebriefNotOpenException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;

class ResponseController
{
    public function __construct(private readonly DebriefService $service) {}

    public function update(Request $request, string $id, string $responseId): JsonResponse
    {
        $validated = $request->validate([
            'answerText' => 'present|nullable|string|max:20000',
        ]);

        $response = DebriefResponse::query()
            ->where('debrief_id', $id)
            ->find($responseId);

        if ($response === null) {
            return ApiResponse::error('Response not found', 404);
        }

        $updated = $this->service->answer($response, $validated['answerText'], app(TenantContext::class));

        return ApiResponse::success(['response' => $updated->only(DebriefResponse::SAFE_FIELDS)]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', QuestionBank::categories())],
            'questionText' => 'required|string|max:2000',
            'questionSource' => 'sometimes|string|in:ai,manual',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        $response = $this->service->addQuestion(
            $debrief,
            $validated['category'],
            $validated['questionText'],
            $validated['questionSource'] ?? DebriefResponse::SOURCE_MANUAL,
        );

        return ApiResponse::success(['response' => $response->only(DebriefResponse::SAFE_FIELDS)], 201);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'summaryMarkdown' => 'required|string|max:100000',
            'summarySource' => 'required|string|in:ai_assisted,manual',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        try {
            $completed = $this->service->complete(
                $debrief,
                $validated['summaryMarkdown'],
                $validated['summarySource'],
                app(TenantContext::class),
            );
        } catch (DebriefNotOpenException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success(['debrief' => $completed->only(Debrief::SAFE_FIELDS)]);
    }
}
