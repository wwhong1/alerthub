<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubscriberFormRequest extends FormRequest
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
        $subscriberId = $this->route('subscriber')?->id;

        return [
            'email' => [
                'required',
                'email',
                Rule::unique('subscribers', 'email')
                    ->where('project_id', $projectId)
                    ->ignore($subscriberId),
            ],
            'external_id' => ['nullable', 'string', 'max:255'],
        ];
    }
}
