<?php

namespace App\Http\Requests;

use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use App\References\ReferenceLink;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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

    /**
     * An uploaded image's link works for a day. Checked here, when the user can still
     * upload it again, and never when a generation is sent or resent to Pixelforge.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('reference_images', []) as $index => $url) {
                if (is_string($url) && ! $validator->errors()->has("reference_images.{$index}") && ReferenceLink::isDead($url)) {
                    $validator->errors()->add("reference_images.{$index}", 'This uploaded image has expired. Upload it again.');
                }
            }
        }];
    }

    /** @return list<string> */
    public function referenceImages(): array
    {
        /** @var list<string> $images */
        $images = $this->validated('reference_images') ?? [];

        return $images;
    }
}
