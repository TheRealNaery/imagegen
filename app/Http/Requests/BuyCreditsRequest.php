<?php

namespace App\Http\Requests;

use App\Credits\CreditPack;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BuyCreditsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pack' => ['required', 'integer', Rule::enum(CreditPack::class)],
        ];
    }

    public function pack(): CreditPack
    {
        return CreditPack::from((int) $this->validated('pack'));
    }
}
