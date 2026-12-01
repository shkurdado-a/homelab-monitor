<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\HostResource;
use App\Models\Host;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class HostController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $hosts = Host::query()
            ->with(['state', 'containers' => fn ($query) => $query->select('containers.*')->withRemoteDigest()->present()->orderBy('name')])
            ->orderBy('name')
            ->get();

        return HostResource::collection($hosts);
    }

    public function show(Host $host): HostResource
    {
        return new HostResource(
            $host->load(['state', 'containers' => fn ($query) => $query->select('containers.*')->withRemoteDigest()->present()->orderBy('name')])
        );
    }
}
