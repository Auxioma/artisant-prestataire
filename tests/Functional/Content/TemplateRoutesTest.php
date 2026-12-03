<?php

declare(strict_types=1);

namespace App\Tests\Functional\Content;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * tm_path() rend « # » pour une route inconnue (planches de démonstration) : un nom de route erroné dans un gabarit
 * donnait un lien mort sans erreur (icône Recherche de l'en-tête mobile). Toute route citée doit exister.
 */
final class TemplateRoutesTest extends KernelTestCase
{
    public function testEveryRouteNamedInTemplatesExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        \assert($router instanceof RouterInterface);
        $routes = $router->getRouteCollection();
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('twig' !== $file->getExtension()) {
                continue;
            }
            preg_match_all("~tm_path\\('([a-z0-9_]+)'~", (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $name) {
                if (null === $routes->get($name)) {
                    $missing[] = $name.' ('.$file->getFilename().')';
                }
            }
        }
        self::assertSame([], $missing);
    }
}
