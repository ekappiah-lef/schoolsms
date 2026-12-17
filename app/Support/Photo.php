<?php

namespace App\Support;

/** Photos from phones: saved sideways with a note to turn them. PDFs ignore the note, so the picture itself is turned. */
class Photo
{
    /** Turn a JPEG the right way up in place (and drop the note). Returns whether it was turned. */
    public static function upright(string $path): bool
    {
        if (!is_file($path) || !function_exists('exif_read_data') || !function_exists('imagecreatefromjpeg')) return false;
        $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if (!$deg) return false;
        $img = @imagecreatefromjpeg($path);
        if (!$img) return false;
        $turned = imagerotate($img, $deg, 0);
        $ok = $turned && imagejpeg($turned, $path, 90);
        imagedestroy($img);
        if ($turned) imagedestroy($turned);

        return (bool) $ok;
    }
}
