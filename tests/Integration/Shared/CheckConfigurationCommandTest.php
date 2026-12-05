<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** app:config:check : états seulement (journal public du diagnostic), jamais une clé. */
final class CheckConfigurationCommandTest extends KernelTestCase
{
    public function testReportsStatesWithoutPrintingAnySecret(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:config:check'));
        $tester->execute([]);
        $output = $tester->getDisplay();

        self::assertMatchesRegularExpression('/Stockage fichiers, documents\s+OK/', $output);
        self::assertStringNotContainsString('Captcha', $output);
        self::assertStringNotContainsString('Antivirus', $output);
        self::assertMatchesRegularExpression('/Environnement \(APP_ENV\)\s+À CORRIGER/', $output, 'hors prod : signalé');
        self::assertMatchesRegularExpression('/Adresse du site \(DEFAULT_URI\)\s+À CORRIGER/', $output, 'http://localhost : liens d’e-mails faux');
        foreach (['STORAGE_KEKS', 'MAILER_DSN'] as $secret) {
            $value = $_SERVER[$secret] ?? $_ENV[$secret] ?? '';
            if (\is_string($value) && \strlen($value) > 8) {
                self::assertStringNotContainsString($value, $output, $secret.' jamais affichée');
            }
        }
    }
}
