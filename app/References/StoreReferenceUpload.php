<?php

namespace App\References;

use App\Models\ReferenceUpload;
use App\Models\User;
use GdImage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Keeps an uploaded reference image. It is decoded and re-saved as WebP, so what we store
 * and serve is only pixels: EXIF and GPS data, and anything hidden in the file, are gone.
 */
final class StoreReferenceUpload
{
    /** Longest side kept. Plenty for a style reference, and a few hundred KB as WebP. */
    public const int MAX_SIDE = 2048;

    public const int PER_USER_PER_DAY = 30;

    /**
     * Each account's uploads in the last 24 hours, counted as stored text. An ordinary image
     * is a few hundred KB, so 30 of them still fit; the largest possible is about 1.3 MB.
     * With the total cap, it takes 50 accounts in a day to fill the storage.
     */
    public const int PER_USER_STORED_BYTES = 20_000_000;

    /** All stored uploads together, counted as stored text (base64), so about 750 MB of images. */
    public const int MAX_STORED_BYTES = 1_000_000_000;

    private const int WEBP_QUALITY = 85;

    /**
     * Decoding the largest image allowed takes about 112 MB for half a second. One at a
     * time across the app, so parallel uploads cannot add up past the container's memory.
     */
    private const string DECODE_LOCK = 'reference-uploads:decode';

    public function __construct(
        private readonly int $perUserPerDay = self::PER_USER_PER_DAY,
        private readonly int $perUserStoredBytes = self::PER_USER_STORED_BYTES,
        private readonly int $maxStoredBytes = self::MAX_STORED_BYTES,
        private readonly int $decodeWaitSeconds = 10,
    ) {}

    /**
     * @throws ValidationException when the file cannot be read, or a cap is reached
     */
    public function handle(User $user, UploadedFile $file): ReferenceUpload
    {
        // A cheap check first, so a user at a cap never costs a decode.
        $this->ensureUnderDailyCaps($user);

        try {
            [$data, $width, $height] = Cache::lock(self::DECODE_LOCK, 30)->block(
                $this->decodeWaitSeconds,
                function () use ($file): array {
                    $image = $this->upright($this->shrink($this->decode($file)), $file);

                    return [base64_encode($this->webp($image)), imagesx($image), imagesy($image)];
                },
            );
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'image' => 'Lots of images are being uploaded right now. Try again in a moment.',
            ]);
        }

        return DB::transaction(function () use ($user, $data, $width, $height) {
            // Lock the user so two uploads at the same moment cannot both slip under the cap.
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $this->ensureUnderDailyCaps($locked, strlen($data));

            if ($this->storedBytes() + strlen($data) > $this->maxStoredBytes) {
                Log::warning('Reference uploads are at their storage cap; new uploads are refused.', [
                    'max_stored_bytes' => $this->maxStoredBytes,
                ]);

                throw ValidationException::withMessages([
                    'image' => 'Uploads are full right now. Paste a link to the image instead.',
                ]);
            }

            return $locked->referenceUploads()->create([
                'width' => $width,
                'height' => $height,
                'data' => $data,
            ]);
        });
    }

    /** @param  int  $adding  the new upload's stored size, once it is known */
    private function ensureUnderDailyCaps(User $user, int $adding = 0): void
    {
        $today = fn () => $user->referenceUploads()->where('created_at', '>', now()->subDay());

        if ($today()->count() >= $this->perUserPerDay) {
            throw ValidationException::withMessages([
                'image' => "You've uploaded {$this->perUserPerDay} images today. Paste a link instead, or try again tomorrow.",
            ]);
        }

        // Before decoding the size is not known yet: count it as at least one byte.
        if ((int) $today()->sum(DB::raw('octet_length(data)')) + max($adding, 1) > $this->perUserStoredBytes) {
            $megabytes = intdiv($this->perUserStoredBytes, 1_000_000);

            throw ValidationException::withMessages([
                'image' => "You've used your {$megabytes} MB of uploads for today. Paste a link instead, or try again tomorrow.",
            ]);
        }
    }

    private function decode(UploadedFile $file): GdImage
    {
        $path = $file->getRealPath();
        $image = $path === false ? false : @imagecreatefromstring((string) file_get_contents($path));

        if ($image === false) {
            throw ValidationException::withMessages([
                'image' => "That file couldn't be read as an image. Try a JPG, PNG or WebP.",
            ]);
        }

        imagepalettetotruecolor($image);

        return $image;
    }

    private function shrink(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);

        if ($longest <= self::MAX_SIDE) {
            return $image;
        }

        $scaled = imagescale(
            $image,
            max(1, intdiv($width * self::MAX_SIDE, $longest)),
            max(1, intdiv($height * self::MAX_SIDE, $longest)),
            IMG_BICUBIC,
        );

        return $scaled === false ? $image : $scaled;
    }

    /**
     * Phones store a photo as the sensor saw it and say in EXIF how to turn it. Re-saving
     * drops EXIF, so the turn is applied to the pixels first. Done after shrinking, on the
     * smaller image.
     */
    private function upright(GdImage $image, UploadedFile $file): GdImage
    {
        $path = $file->getRealPath();

        if ($path === false || $file->getMimeType() !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        // EXIF orientations 2-8: a mirror (2, 4), a half turn (3), or a quarter turn,
        // mirrored after it (5, 7) or not (6, 8). GD turns anticlockwise for a positive angle.
        $turn = match ($orientation) {
            3 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($turn !== 0) {
            $image = imagerotate($image, $turn, 0) ?: $image;
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    private function webp(GdImage $image): string
    {
        imagesavealpha($image, true);
        ob_start();
        imagewebp($image, null, self::WEBP_QUALITY);

        return (string) ob_get_clean();
    }

    private function storedBytes(): int
    {
        return (int) DB::table('reference_uploads')->sum(DB::raw('octet_length(data)'));
    }
}
