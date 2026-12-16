<?php

namespace Database\Factories;

use App\Models\ReferenceUpload;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReferenceUpload>
 */
class ReferenceUploadFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagewebp($image);

        return [
            'user_id' => User::factory(),
            'width' => 2,
            'height' => 2,
            'data' => base64_encode((string) ob_get_clean()),
        ];
    }
}
