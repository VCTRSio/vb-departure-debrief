<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefExporter;

class ExportController
{
    public function __construct(private readonly DebriefExporter $exporter) {}

    /**
     * Server-rendered so the artifact is byte-identical regardless of UI
     * state. Gated on the separate export ability: this file concentrates the
     * tenant's tribal knowledge plus candid feedback about the employer.
     */
    public function show(Request $request, string $id): Response
    {
        $validated = $request->validate([
            'format' => 'sometimes|string|in:md,json',
        ]);
        $format = $validated['format'] ?? 'md';

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        [$body, $contentType] = $format === 'json'
            ? [json_encode($this->exporter->toArray($debrief), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 'application/json']
            : [$this->exporter->toMarkdown($debrief), 'text/markdown'];

        $filename = $this->exporter->filename($debrief, $format);

        return response((string) $body, 200, [
            'Content-Type' => $contentType.'; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
