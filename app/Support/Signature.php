<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Staff signatures for report cards. A photo or scan of a signature on paper is turned into
 * the ink alone (paper, shadows and folds made see-through), cropped and kept on the user as a PNG data URI.
 */
class Signature
{
    const WIDTH = 600;   // stored width at most (px)

    /** The ink of a signature photo as a PNG data URI, or null when no ink is found. */
    public static function fromUpload(UploadedFile $file): ?string
    {
        @ini_set('memory_limit', '512M');
        $src = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (!$src) return null;
        $src = self::upright($src, $file->getRealPath());

        // Work at a modest size: enough detail for a signature, quick to process.
        $w0 = imagesx($src); $h0 = imagesy($src);
        $scale = min(1, 1000 / max($w0, $h0));
        $w = max(1, (int) round($w0 * $scale)); $h = max(1, (int) round($h0 * $scale));
        $img = imagecreatetruecolor($w, $h);
        imagecopyresampled($img, $src, 0, 0, 0, 0, $w, $h, $w0, $h0);
        imagedestroy($src);

        // Brightness of every pixel, and of the paper around it (a wide local average),
        // so uneven light and shadows are not mistaken for ink.
        $lum = []; $rgb = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y) & 0xFFFFFF;
                $lum[] = (int) ((299 * (($c >> 16) & 255) + 587 * (($c >> 8) & 255) + 114 * ($c & 255)) / 1000);
                $rgb[] = $c;
            }
        }
        imagedestroy($img);
        $paper = self::localMean($lum, $w, $h, max(8, (int) round(max($w, $h) / 40)));

        // Ink: clearly darker than the paper around it, or clearly coloured (blue/black pen on grey paper).
        $alpha = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $i = $y * $w + $x;
                $c = $rgb[$i]; $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                $dark = $paper[$i] - $lum[$i];
                $chroma = max($r, $g, $b) - min($r, $g, $b);
                $a = max(($dark - 18) * 6, ($chroma - 45) * 4 * ($dark > 4 ? 1 : 0));
                $alpha[] = (int) max(0, min(255, $a));
            }
        }
        unset($lum, $paper);
        $box = self::inkBox($alpha, $w, $h);
        if (!$box) return null;
        [$minX, $minY, $maxX, $maxY] = $box;

        $cw = $maxX - $minX + 1; $ch = $maxY - $minY + 1;

        $out = imagecreatetruecolor($cw, $ch);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        for ($y = 0; $y < $ch; $y++) {
            for ($x = 0; $x < $cw; $x++) {
                $i = ($y + $minY) * $w + ($x + $minX);
                $a = $alpha[$i];
                if ($a < 12) continue;
                $c = $rgb[$i]; $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                // Deepen the pen colour so it prints clearly.
                $k = 0.45;
                $col = imagecolorallocatealpha($out, (int) ($r * $k), (int) ($g * $k), (int) min(255, $b * 0.75), 127 - min(127, (int) ($a * 0.8)));
                imagesetpixel($out, $x, $y, $col);
            }
        }

        if ($cw > self::WIDTH) {
            $nh = max(1, (int) round($ch * self::WIDTH / $cw));
            $small = imagecreatetruecolor(self::WIDTH, $nh);
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagefill($small, 0, 0, imagecolorallocatealpha($small, 255, 255, 255, 127));
            imagecopyresampled($small, $out, 0, 0, 0, 0, self::WIDTH, $nh, $cw, $ch);
            imagedestroy($out);
            $out = $small;
        }

        ob_start();
        imagepng($out, null, 9);
        $png = ob_get_clean();
        imagedestroy($out);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /**
     * The box around the signature: the larger strokes, plus small marks close to them (dots, short strokes);
     * specks of dirt elsewhere on the paper are left out. Small marks outside the box are cleared.
     */
    protected static function inkBox(array &$alpha, int $w, int $h): ?array
    {
        $n = $w * $h;
        $label = array_fill(0, $n, 0);
        $parts = [0 => null];   // label => [count, minX, minY, maxX, maxY]
        $total = 0;
        for ($start = 0; $start < $n; $start++) {
            if ($alpha[$start] <= 90 || $label[$start]) continue;
            $id = count($parts);
            $stack = [$start]; $label[$start] = $id;
            $p = [0, $w, $h, -1, -1];
            while ($stack) {
                $i = array_pop($stack); $p[0]++;
                $x = $i % $w; $y = intdiv($i, $w);
                if ($x < $p[1]) $p[1] = $x; if ($y < $p[2]) $p[2] = $y; if ($x > $p[3]) $p[3] = $x; if ($y > $p[4]) $p[4] = $y;
                // Neighbours up to 2 px away, so a broken pen line stays one stroke.
                for ($yy = max(0, $y - 2), $ye = min($h - 1, $y + 2); $yy <= $ye; $yy++) {
                    for ($xx = max(0, $x - 2), $xe = min($w - 1, $x + 2); $xx <= $xe; $xx++) {
                        $j = $yy * $w + $xx;
                        if (!$label[$j] && $alpha[$j] > 90) { $label[$j] = $id; $stack[] = $j; }
                    }
                }
            }
            $total += $p[0];
            $parts[] = $p;
        }
        unset($parts[0]);
        if (!$parts) return null;

        $min = $total * 0.03;
        $big = array_filter($parts, function ($p) use ($min) { return $p[0] >= $min; });
        $minX = min(array_column($big, 1)); $minY = min(array_column($big, 2));
        $maxX = max(array_column($big, 3)); $maxY = max(array_column($big, 4));
        $near = (int) round(max($maxX - $minX, $maxY - $minY) * 0.08);

        $drop = [];
        foreach ($parts as $id => $p) {
            if ($p[0] >= $min) continue;
            $close = $p[1] >= $minX - $near && $p[3] <= $maxX + $near && $p[2] >= $minY - $near && $p[4] <= $maxY + $near;
            if (!$close) $drop[$id] = true;   // a speck away from the signature
        }
        if ($drop) for ($i = 0; $i < $n; $i++) if ($label[$i] && isset($drop[$label[$i]])) $alpha[$i] = 0;
        if (($maxX - $minX) < 10 || ($maxY - $minY) < 5) return null;

        $pad = 8;
        return [max(0, $minX - $pad), max(0, $minY - $pad), min($w - 1, $maxX + $pad), min($h - 1, $maxY + $pad)];
    }

    /** Phone photos carry their rotation separately; turn the picture the right way up. */
    protected static function upright($img, string $path)
    {
        if (!function_exists('exif_read_data')) return $img;
        $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        return $deg ? imagerotate($img, $deg, 0) : $img;
    }

    /** Average of each pixel's (2r+1)² neighbourhood, from a summed-area table. */
    protected static function localMean(array $v, int $w, int $h, int $r): array
    {
        $s = array_fill(0, ($w + 1) * ($h + 1), 0);
        $W = $w + 1;
        for ($y = 1; $y <= $h; $y++) {
            $row = 0;
            for ($x = 1; $x <= $w; $x++) {
                $row += $v[($y - 1) * $w + ($x - 1)];
                $s[$y * $W + $x] = $s[($y - 1) * $W + $x] + $row;
            }
        }
        $out = [];
        for ($y = 0; $y < $h; $y++) {
            $y0 = max(0, $y - $r); $y1 = min($h, $y + $r + 1);
            for ($x = 0; $x < $w; $x++) {
                $x0 = max(0, $x - $r); $x1 = min($w, $x + $r + 1);
                $sum = $s[$y1 * $W + $x1] - $s[$y0 * $W + $x1] - $s[$y1 * $W + $x0] + $s[$y0 * $W + $x0];
                $out[] = intdiv($sum, ($y1 - $y0) * ($x1 - $x0));
            }
        }
        return $out;
    }

    /** A user's saved signature (data URI) or null. */
    public static function of(?int $userId): ?string
    {
        return $userId ? (DB::table('users')->where('id', $userId)->value('signature') ?: null) : null;
    }

    /**
     * The picture for one signature line of a report: lines naming a head use the design's headteacher,
     * other teacher lines use the class teacher (the first one who has a signature).
     */
    public static function forLine(string $label, array $tpl, $exr): ?string
    {
        $l = strtoupper($label);
        if (str_contains($l, 'HEAD') || str_contains($l, 'PRINCIPAL') || str_contains($l, 'DIRECTOR')) {
            return self::of(!empty($tpl['head_id']) ? (int) $tpl['head_id'] : null);
        }
        if (str_contains($l, 'TEACHER') && $exr) {
            $ids = ClassTeachers::idsBySection([(int) $exr->section_id])[(int) $exr->section_id] ?? [];
            foreach ($ids as $id) if ($s = self::of((int) $id)) return $s;
        }
        return null;
    }
}
