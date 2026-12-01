<?php

namespace App\Http\Requests;

use App\Models\AlertRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AlertRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rule = $this->route('alert_rule');

        // Built-in rules have no condition to edit: they can only be switched
        // on and off and given another severity.
        if ($rule instanceof AlertRule && $rule->isSystem()) {
            return [
                'severity' => ['sometimes', Rule::in(AlertRule::SEVERITIES)],
                'enabled' => ['sometimes', 'boolean'],
            ];
        }

        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'host_id' => ['nullable', 'integer', Rule::exists('hosts', 'id')],
            'metric' => [$required, 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/'],
            'operator' => [$required, Rule::in(AlertRule::OPERATORS)],
            'threshold' => [$required, 'numeric'],
            'for_sec' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'severity' => ['sometimes', Rule::in(AlertRule::SEVERITIES)],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}
