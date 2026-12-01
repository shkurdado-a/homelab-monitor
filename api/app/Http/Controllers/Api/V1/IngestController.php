<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\IngestReport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateHost;
use App\Http\Requests\IngestRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class IngestController extends Controller
{
    public function __invoke(IngestRequest $request, IngestReport $ingest): JsonResponse
    {
        $ingest->handle(AuthenticateHost::host($request), $request->validated());

        // 202, not 200: the state is stored, but the metrics are only queued
        // and reach ClickHouse a few seconds later.
        return response()->json(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }
}
