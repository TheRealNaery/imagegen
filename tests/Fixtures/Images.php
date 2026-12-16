<?php

namespace Tests\Fixtures;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Images for the reference upload tests. Uploads are real files, so their type is sniffed
 * from the bytes as it is in production, not taken from the file name.
 */
final class Images
{
    public static function upload(string $bytes, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, test: true);
    }

    public static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 90, 200));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public static function gif(): string
    {
        $image = imagecreate(8, 8);
        imagecolorallocate($image, 200, 40, 40);
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }

    /**
     * A landscape JPEG, red on the left and blue on the right, stored the way a phone stores
     * a portrait photo: with EXIF orientation 6 ("turn 90 degrees clockwise to view"), plus a
     * comment standing in for the location data a photo carries.
     */
    public static function sidewaysPhoto(string $secret): string
    {
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 20, 0, 39, 19, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();

        // A big-endian TIFF block with one entry: Orientation (0x0112), SHORT, 1 value, 6.
        $exif = "Exif\x00\x00"."MM\x00\x2A\x00\x00\x00\x08"."\x00\x01"
            ."\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00"."\x00\x00\x00\x00";
        $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $comment = "\xFF\xFE".pack('n', strlen($secret) + 2).$secret;

        return substr($jpeg, 0, 2).$app1.$comment.substr($jpeg, 2);
    }

    /** Uploads a small PNG as the user, the way the form does, and returns its signed link. */
    public static function uploadAs(TestCase $test, User $user): string
    {
        return $test->actingAs($user)
            ->post(route('references.store'), ['image' => self::upload(self::png(64, 32), 'style.png')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('url');
    }
}
