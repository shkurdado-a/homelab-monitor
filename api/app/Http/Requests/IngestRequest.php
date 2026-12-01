<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IngestRequest extends FormRequest
{
    /** Statuses the Docker Engine API can report. */
    private const array CONTAINER_STATUSES = [
        'created', 'running', 'paused', 'restarting', 'removing', 'exited', 'dead',
    ];

    public function authorize(): bool
    {
        // The host token has already been checked by AuthenticateHost.
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // An agent replays up to 100 buffered reports after an outage, so
            // old timestamps are expected; a clock that is days off is not.
            'collected_at' => ['required', 'date', 'after:-7 days', 'before:+10 minutes'],

            'metrics' => ['present', 'array', 'max:2000'],
            'metrics.*.name' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/'],
            'metrics.*.value' => ['required', 'numeric'],
            'metrics.*.labels' => ['sometimes', 'array', 'max:8'],
            'metrics.*.labels.*' => ['string', 'max:255'],

            'state' => ['required', 'array'],
            'state.os' => ['nullable', 'string', 'max:255'],
            'state.uptime_sec' => ['required', 'integer', 'min:0'],
            'state.load' => ['required', 'array', 'size:3'],
            'state.load.*' => ['numeric', 'min:0'],
            'state.pending_updates' => ['nullable', 'integer', 'min:0'],
            'state.reboot_required' => ['required', 'boolean'],
            // Newer agents only; an older one simply does not send these.
            'state.packages' => ['sometimes', 'nullable', 'array', 'max:300'],
            'state.packages.*.name' => ['required', 'string', 'max:255'],
            'state.packages.*.current' => ['present', 'nullable', 'string', 'max:255'],
            'state.packages.*.new' => ['present', 'nullable', 'string', 'max:255'],
            'state.updates_enabled' => ['sometimes', 'boolean'],

            // Absent: Docker was unreachable, leave known containers alone.
            // Present, even empty: the complete list of containers on the host.
            'state.containers' => ['sometimes', 'array', 'max:500'],
            'state.containers.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'state.containers.*.name' => ['required', 'string', 'max:255'],
            'state.containers.*.project' => ['nullable', 'string', 'max:255'],
            'state.containers.*.service' => ['nullable', 'string', 'max:255'],
            'state.containers.*.image' => ['required', 'string', 'max:512'],
            'state.containers.*.image_digest' => ['nullable', 'string', 'max:128'],
            'state.containers.*.status' => ['required', Rule::in(self::CONTAINER_STATUSES)],
            'state.containers.*.restarts' => ['required', 'integer', 'min:0'],
            'state.containers.*.started_at' => ['nullable', 'date'],
            'state.containers.*.finished_at' => ['nullable', 'date'],
            'state.containers.*.exit_code' => ['nullable', 'integer'],
            'state.containers.*.image_version' => ['sometimes', 'nullable', 'string', 'max:255'],
            'state.containers.*.image_source' => ['sometimes', 'nullable', 'string', 'max:512'],
            'state.containers.*.updatable' => ['sometimes', 'boolean'],
            'state.containers.*.rollback_available' => ['sometimes', 'boolean'],
        ];
    }
}
