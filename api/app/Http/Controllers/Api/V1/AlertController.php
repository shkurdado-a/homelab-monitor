<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AlertResource;
use App\Models\Alert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class AlertController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([Alert::STATUS_FIRING, Alert::STATUS_RESOLVED])],
            'host_id' => ['sometimes', 'integer'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $alerts = Alert::query()
            ->with(['rule', 'host'])
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['host_id']), fn ($query) => $query->where('host_id', $filters['host_id']))
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit($filters['limit'] ?? 50)
            ->get();

        return AlertResource::collection($alerts);
    }
}
