<?php

namespace App\Http\Requests;

use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A generation request, checked against the limits Pixelforge documents for POST /v1/generations. */
class StoreGenerationRequest extends FormRequest
{
    public const int MAX_PROMPT_CHARACTERS = 4000;

    public const int MAX_REFERENCE_IMAGES = 4;

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $images = $this->input('reference_images');

        if (is_array($images)) {
            $this->merge(['reference_images' => array_values(array_filter(
                array_map(fn ($url) => is_string($url) ? trim($url) : $url, $images),
                fn ($url) => $url !== '' && $url !== null,
            ))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Laravel counts characters, not bytes, as Pixelforge does.
            'prompt' => ['required', 'string', 'max:'.self::MAX_PROMPT_CHARACTERS],
            'size' => ['required', Rule::enum(ImageSize::class)],
            'quality' => ['required', Rule::enum(ImageQuality::class)],
            'reference_images' => ['nullable', 'array', 'max:'.self::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['string', 'url:http,https', 'max:2048'],
        ];
    }

    /** @return list<string> */
    public function referenceImages(): array
    {
        /** @var list<string> $images */
        $images = $this->validated('reference_images') ?? [];

        return $images;
    }
}
