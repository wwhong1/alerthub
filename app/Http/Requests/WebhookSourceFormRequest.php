<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebhookSourceFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $projectId = $this->route('project')?->id;
        $webhookSourceId = $this->route('webhook_source')?->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'source_key' => [
                'required',
                'string',
                Rule::unique('webhook_sources', 'source_key')
                    ->where('project_id', $projectId)
                    ->ignore($webhookSourceId),
            ],
            'is_active' => ['required', 'boolean'],
            'signing_secret' => ['nullable', 'string'],
        ];
    }
}
