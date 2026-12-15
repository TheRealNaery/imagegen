<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/** The same checks as a real request, except that the prompt may still be empty while typing. */
class EstimateGenerationRequest extends StoreGenerationRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'prompt' => ['nullable', 'string', 'max:'.self::MAX_PROMPT_CHARACTERS],
        ];
    }
}
