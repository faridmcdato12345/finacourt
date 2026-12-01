<?php

namespace App\Http\Requests;

use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayVisibility;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveOpenPlayRequest extends FormRequest
{
    public function authorize(): bool
    {
        $context = app(TenantContext::class);

        return $context->hasOrganization()
            && $this->user()?->can('manageInventory', $context->organization()) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // resource_id remains accepted so an older form submission and
            // existing automated clients upgrade cleanly to a one-court array.
            'resource_id' => ['sometimes', 'integer'],
            'resource_ids' => ['required', 'array', 'min:1', 'max:20'],
            'resource_ids.*' => ['required', 'integer', 'distinct'],
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'description' => ['nullable', 'string', 'max:3000'],
            'rules' => ['nullable', 'string', 'max:3000'],
            'session_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'price_per_player' => ['required', 'decimal:0,2', 'gt:0', 'max:999999.99'],
            'capacity' => ['required', 'integer', 'min:2', 'max:500'],
            'players_per_court' => ['required', 'integer', Rule::in([2, 4])],
            'skill_level' => ['required', Rule::enum(OpenPlaySkillLevel::class)],
            'visibility' => ['required', Rule::enum(OpenPlayVisibility::class)],
            'loyalty_eligible' => ['sometimes', 'boolean'],
            'publish_now' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'resource_ids' => $this->input('resource_ids', $this->filled('resource_id') ? [(int) $this->input('resource_id')] : []),
            'players_per_court' => $this->input('players_per_court', 4),
            'title' => is_string($this->input('title')) ? trim($this->input('title')) : $this->input('title'),
            'description' => is_string($this->input('description')) ? trim($this->input('description')) : $this->input('description'),
            'rules' => is_string($this->input('rules')) ? trim($this->input('rules')) : $this->input('rules'),
            'publish_now' => $this->boolean('publish_now'),
            'loyalty_eligible' => $this->boolean('loyalty_eligible'),
        ]);
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $start = $this->input('start_time');
            $end = $this->input('end_time');

            if (is_string($start) && is_string($end) && $end <= $start) {
                $validator->errors()->add('end_time', 'The session end time must be after its start time.');
            }

            $courts = $this->input('resource_ids', []);
            $playersPerCourt = (int) $this->input('players_per_court', 0);
            $capacity = (int) $this->input('capacity', 0);

            if (is_array($courts) && $playersPerCourt > 0 && $capacity < count($courts) * $playersPerCourt) {
                $validator->errors()->add('capacity', 'Capacity must cover at least one game on every selected court.');
            }
        }];
    }
}
