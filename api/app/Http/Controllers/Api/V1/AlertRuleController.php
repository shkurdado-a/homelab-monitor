<?php

namespace App\Http\Controllers\Api\V1;

use App\Alerts\AlertManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\AlertRuleRequest;
use App\Http\Resources\AlertRuleResource;
use App\Models\Alert;
use App\Models\AlertRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AlertRuleController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return AlertRuleResource::collection(
            // Built-in rules first, then in creation order.
            AlertRule::query()->orderByRaw("kind = 'metric'")->orderBy('id')->get()
        );
    }

    public function store(AlertRuleRequest $request): JsonResponse
    {
        $rule = AlertRule::query()->create([...$request->validated(), 'kind' => AlertRule::KIND_METRIC]);

        return (new AlertRuleResource($rule->refresh()))->response()->setStatusCode(201);
    }

    public function update(AlertRuleRequest $request, AlertRule $alertRule): AlertRuleResource
    {
        $alertRule->update($request->validated());

        return new AlertRuleResource($alertRule);
    }

    public function destroy(AlertRule $alertRule, AlertManager $alerts): Response|JsonResponse
    {
        if ($alertRule->isSystem()) {
            return response()->json(['message' => 'Built-in rules cannot be deleted, only disabled.'], 409);
        }

        // Whoever was told "disk is full" must also be told it is over. The
        // resolutions and the delete commit together; the outbox events
        // survive the cascade that removes the alerts.
        DB::transaction(function () use ($alertRule, $alerts): void {
            Alert::query()->firing()->where('rule_id', $alertRule->id)->with(['rule', 'host'])->get()
                ->each(fn (Alert $alert) => $alerts->resolve($alert));

            $alertRule->delete();
        });

        return response()->noContent();
    }
}
