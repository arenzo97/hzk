<?php

namespace App\Support;

use App\Models\Asset;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The admin panel's tab icon: the site favicon with a small gear badge, so the admin
 * tab can be told apart from the public website. Generated once per favicon file and
 * stored next to the uploads; anything GD can't read (ICO, WebP) falls back to the
 * plain favicon.
 */
class AdminFavicon
{
    /** Bump to regenerate every stored icon after changing the drawing. */
    private const VERSION = 1;

    private const DIRECTORY = 'favicons';

    /** Output size in pixels. */
    private const SIZE = 64;

    /** Drawn at this multiple of SIZE, then scaled down for smooth edges. */
    private const SUPERSAMPLE = 4;

    /** Skip huge images rather than risk running out of memory (about 4096×4096). */
    private const MAX_PIXELS = 16_777_216;

    public static function url(?Asset $favicon): ?string
    {
        if (! $favicon?->file_path) {
            return null;
        }

        $disk = Storage::disk($favicon->disk ?? config('assets.disk'));
        $path = sprintf('%s/admin-%d-%s-v%d.png', self::DIRECTORY, $favicon->id, substr(md5($favicon->file_path), 0, 12), self::VERSION);

        if ($disk->exists($path)) {
            return $disk->url($path);
        }

        try {
            $png = static::render((string) $disk->get($favicon->file_path));
        } catch (Throwable $e) {
            report($e);
            $png = null;
        }

        if ($png === null) {
            return $favicon->url;
        }

        // Drop icons made from earlier favicon files.
        foreach ($disk->files(self::DIRECTORY) as $old) {
            if (str_starts_with(basename($old), 'admin-')) {
                $disk->delete($old);
            }
        }

        $disk->put($path, $png, 'public');

        return $disk->url($path);
    }

    /**
     * PNG bytes of the badged icon, or null when GD can't use the image.
     */
    public static function render(string $contents): ?string
    {
        $info = @getimagesizefromstring($contents);

        if (! $info || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        // Decoding a large upload needs more than the default limit, briefly.
        $memoryLimit = ini_get('memory_limit');
        ini_set('memory_limit', '256M');

        try {
            $source = @imagecreatefromstring($contents);

            if (! $source instanceof GdImage) {
                return null;
            }

            $big = self::SIZE * self::SUPERSAMPLE;
            $canvas = static::transparentCanvas($big);

            // Fit the favicon inside the square, keeping its proportions.
            [$width, $height] = [imagesx($source), imagesy($source)];
            $scale = $big / max($width, $height);
            $fitW = (int) round($width * $scale);
            $fitH = (int) round($height * $scale);
            imagecopyresampled($canvas, $source, intdiv($big - $fitW, 2), intdiv($big - $fitH, 2), 0, 0, $fitW, $fitH, $width, $height);
            unset($source);

            static::drawBadge($canvas, $big);

            $icon = static::transparentCanvas(self::SIZE);
            imagecopyresampled($icon, $canvas, 0, 0, 0, 0, self::SIZE, self::SIZE, $big, $big);

            ob_start();
            imagepng($icon, null, 9);

            return (string) ob_get_clean();
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
    }

    private static function transparentCanvas(int $size): GdImage
    {
        $image = imagecreatetruecolor($size, $size);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesavealpha($image, true);
        imagealphablending($image, true);

        return $image;
    }

    /**
     * Amber disc with a white rim and a dark gear, in the bottom-right corner.
     */
    private static function drawBadge(GdImage $image, int $size): void
    {
        $diameter = (int) round($size * 0.58);
        $centre = $size - intdiv($diameter, 2) - 1;

        $white = imagecolorallocate($image, 255, 255, 255);
        $amber = imagecolorallocate($image, 245, 158, 11);   // Filament's amber-500, the admin theme colour
        $dark = imagecolorallocate($image, 28, 25, 23);

        imagefilledellipse($image, $centre, $centre, $diameter, $diameter, $white);
        $inner = (int) round($diameter * 0.84);
        imagefilledellipse($image, $centre, $centre, $inner, $inner, $amber);

        // Gear: eight square-ish teeth around a ring, with a hole in the middle.
        $outer = $inner * 0.40;
        $root = $inner * 0.29;
        $teeth = 8;
        $step = 2 * M_PI / $teeth;
        $points = [];

        for ($i = 0; $i < $teeth; $i++) {
            $a = $i * $step;
            foreach ([[$root, -0.30], [$outer, -0.19], [$outer, 0.19], [$root, 0.30]] as [$radius, $offset]) {
                $points[] = (int) round($centre + $radius * cos($a + $offset * $step));
                $points[] = (int) round($centre + $radius * sin($a + $offset * $step));
            }
        }

        imagefilledpolygon($image, $points, $dark);
        $body = (int) round($root * 2);
        imagefilledellipse($image, $centre, $centre, $body, $body, $dark);
        $hole = (int) round($inner * 0.24);
        imagefilledellipse($image, $centre, $centre, $hole, $hole, $amber);
    }
}
