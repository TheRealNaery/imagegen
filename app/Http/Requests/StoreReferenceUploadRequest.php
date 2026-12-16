<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** An uploaded reference image. Only formats GD can re-save; never SVG, which can carry scripts. */
class StoreReferenceUploadRequest extends FormRequest
{
    public const int MAX_MEGABYTES = 5;

    /** Checked from the file header before decoding, so a huge image never reaches memory. */
    public const int MAX_PIXELS_A_SIDE = 4096;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'image' => [
                'bail', 'required', 'file', 'mimes:jpg,jpeg,png,webp',
                'max:'.(self::MAX_MEGABYTES * 1024),
                'dimensions:max_width='.self::MAX_PIXELS_A_SIDE.',max_height='.self::MAX_PIXELS_A_SIDE,
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'image.required' => 'Choose an image to upload.',
            'image.file' => "That image couldn't be uploaded. Images must be ".self::MAX_MEGABYTES.' MB or smaller.',
            'image.uploaded' => "That image couldn't be uploaded. Images must be ".self::MAX_MEGABYTES.' MB or smaller.',
            'image.mimes' => 'Upload a JPG, PNG or WebP image.',
            'image.max' => 'Images must be '.self::MAX_MEGABYTES.' MB or smaller.',
            'image.dimensions' => 'Images must be at most '.number_format(self::MAX_PIXELS_A_SIDE).' pixels on each side.',
        ];
    }
}
