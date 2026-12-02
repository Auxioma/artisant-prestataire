<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** app:config:check : états seulement (journal public du diagnostic), jamais une clé ; captcha de test signalé. */
final class CheckConfigurationCommandTest extends KernelTestCase
{
    public function testReportsStatesWithoutPrintingAnySecret(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:config:check'));
        $tester->execute([]);
        $output = $tester->getDisplay();

        self::assertMatchesRegularExpression('/Captcha \(TURNSTILE_\*\)\s+À CORRIGER — .*clé de test Cloudflare/', $output, 'clés de test : le captcha laisse tout passer');
        self::assertMatchesRegularExpression('/Stockage fichiers, quarantaine\s+OK/', $output);
        self::assertMatchesRegularExpression('/Environnement \(APP_ENV\)\s+À CORRIGER/', $output, 'hors prod : signalé');
        self::assertMatchesRegularExpression('/Adresse du site \(DEFAULT_URI\)\s+À CORRIGER/', $output, 'http://localhost : liens d’e-mails faux');
        foreach (['TURNSTILE_SECRET_KEY', 'STORAGE_KEKS', 'MAILER_DSN'] as $secret) {
            $value = $_SERVER[$secret] ?? $_ENV[$secret] ?? '';
            if (\is_string($value) && \strlen($value) > 8) {
                self::assertStringNotContainsString($value, $output, $secret.' jamais affichée');
            }
        }
    }
}
