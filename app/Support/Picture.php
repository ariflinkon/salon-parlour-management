<?php

namespace App\Support;

use App\Exceptions\Refused;
use Illuminate\Support\Facades\Storage;

/** A picture somebody uploaded is drawn again, so nothing but the picture is kept: no place where it was taken, no hidden code. */
class Picture
{
    /** @return string the name of the file in the folder */
    public static function keep(string $bytes, string $folder, int $most): string
    {
        $size = @getimagesizefromstring($bytes);
        // Looked at before it is opened: a small file can hold a picture that fills the memory.
        if ($size === false || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $size[0] * $size[1] > 25_000_000 || ! ($image = @imagecreatefromstring($bytes))) {
            throw new Refused('PICTURE', 'ছবিটি খোলা যায়নি। PNG, JPG বা WebP দিন।', 'The picture could not be opened. Use PNG, JPG or WebP.');
        }
        $scale = min(1, $most / max($size[0], $size[1]));
        [$width, $height] = [max(1, (int) round($size[0] * $scale)), max(1, (int) round($size[1] * $scale))];
        $small = imagecreatetruecolor($width, $height);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagepng($small);
        $png = (string) ob_get_clean();
        $name = substr(hash('sha256', $png), 0, 32).'.png';
        Storage::disk('local')->put("$folder/$name", $png);

        return $name;
    }
}
