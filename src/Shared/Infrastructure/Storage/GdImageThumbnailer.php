<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use App\Shared\Application\Storage\Port\ImageThumbnailer;

/** GD : réduction proportionnelle (bicubique) puis WebP ; une image déjà plus petite n'est pas agrandie. */
final readonly class GdImageThumbnailer implements ImageThumbnailer
{
    private const int QUALITY = 78;

    public function thumbnail($source, int $maxSide): string
    {
        $bytes = stream_get_contents($source);
        $image = false === $bytes ? false : @imagecreatefromstring($bytes);
        unset($bytes);
        if (false === $image) {
            throw new \RuntimeException('Image illisible.');
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = min(1, $maxSide / max($width, $height));
        $scaled = $ratio < 1 ? imagescale($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)), \IMG_BICUBIC) : $image;
        if (false === $scaled) {
            throw new \RuntimeException('Redimensionnement impossible.');
        }
        imagepalettetotruecolor($scaled);
        ob_start();
        $ok = imagewebp($scaled, null, self::QUALITY);
        $out = (string) ob_get_clean();
        if (!$ok || '' === $out) {
            throw new \RuntimeException('Conversion WebP impossible.');
        }

        return $out;
    }
}
