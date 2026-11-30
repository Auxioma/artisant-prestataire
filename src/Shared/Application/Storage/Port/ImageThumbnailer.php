<?php

declare(strict_types=1);

namespace App\Shared\Application\Storage\Port;

/**
 * Vignette légère d'une image déjà analysée (aperçus : quelques dizaines de Ko au lieu de la photo d'origine de
 * plusieurs Mo). Calculée à la demande, jamais stockée : elle suit la suppression du fichier d'origine.
 */
interface ImageThumbnailer
{
    public const string MIME = 'image/webp';

    /**
     * @param resource $source image JPEG, PNG ou WebP
     *
     * @return string octets de la vignette (WebP), au plus $maxSide pixels de côté
     *
     * @throws \RuntimeException image illisible
     */
    public function thumbnail($source, int $maxSide): string;
}
