<?php

declare(strict_types=1);

namespace App\Tests\Unit\Quote;

use App\Quote\Application\Editor\QuoteForm;
use App\Quote\Domain\Mention\IssuerFacts;
use App\Quote\Domain\Mention\MandatoryMention;
use App\Quote\Domain\Mention\MandatoryMentionsChecker;
use App\Quote\Domain\Quote\LineType;
use App\Quote\Domain\Quote\QuoteRuleViolation;
use PHPUnit\Framework\TestCase;

/** PR04 — saisie au format français ; RG-120 — mentions obligatoires. */
final class QuoteFormAndMentionsTest extends TestCase
{
    public function testFrenchInputIsParsed(): void
    {
        self::assertSame(115050, QuoteForm::decimal('1 150,50', 2, 'x'));
        self::assertSame(2500, QuoteForm::decimal('2,5', 3, 'x'));
        $content = QuoteForm::content([
            'subject' => 'Salle de bain',
            'validity_days' => '45',
            'global_discount' => '5',
            'deposit_type' => 'percent',
            'deposit_value' => '30',
            'lines' => [
                ['type' => 'section', 'label' => 'Dépose'],
                ['type' => 'labour', 'label' => 'Pose', 'quantity' => '8', 'unit' => 'h', 'unit_price' => '55,00', 'vat' => '1000'],
                ['type' => 'supply', 'label' => 'Receveur', 'quantity' => '1', 'unit_price' => '890', 'discount' => '5 %', 'vat' => '1000'],
                ['type' => 'service', 'label' => '', 'quantity' => '', 'unit_price' => ''],
            ],
        ], false, 30);
        self::assertCount(3, $content->lines, 'ligne vide ignorée');
        self::assertSame(LineType::Section, $content->lines[0]->type);
        self::assertSame([8000, 5500, 1000], [$content->lines[1]->quantityMilli, $content->lines[1]->unitPriceHt, $content->lines[1]->vatRate->value]);
        self::assertSame(500, $content->lines[2]->discountBp);
        self::assertSame([45, 500], [$content->conditions->validityDays, $content->globalDiscountBp]);
        self::assertNotNull($content->deposit);

        $this->expectExceptionMessage('Prix unitaire invalide.');
        QuoteForm::content(['subject' => 'X', 'lines' => [['type' => 'labour', 'label' => 'Pose', 'unit_price' => '12,345']]], false, 30);
    }

    public function testVatRateOutsideTheOfferedListIsRefusedAndMissingOneTakesTheDefault(): void
    {
        $content = QuoteForm::content(['subject' => 'X', 'lines' => [['type' => 'labour', 'label' => 'Pose', 'unit_price' => '10']]], false, 30, [2000, 850], 850);
        self::assertSame(850, $content->lines[0]->vatRate->value, 'taux par défaut administré');
        self::assertSame('8,5 %', $content->lines[0]->vatRate->label());

        $this->expectException(QuoteRuleViolation::class);
        QuoteForm::content(['subject' => 'X', 'lines' => [['type' => 'labour', 'label' => 'Pose', 'unit_price' => '10', 'vat' => '1000']]], false, 30, [2000, 850], 850);
    }

    public function testMentionsAreCheckedAndMissingOnesListed(): void
    {
        $checker = new MandatoryMentionsChecker();
        $content = QuoteForm::content(['subject' => 'Salle de bain', 'lines' => [['type' => 'labour', 'label' => 'Pose', 'quantity' => '1', 'unit_price' => '100']]], false, 30);
        $issuer = new IssuerFacts('Atelier Fictif', '73282932000074', '1 rue Fictive 76600 Le Havre', true, true, true, false);
        $checks = $checker->check($content, $issuer, MandatoryMention::cases());
        $failed = array_values(array_map(static fn ($c): string => $c->mention->value, array_filter($checks, static fn ($c): bool => !$c->ok)));
        self::assertSame(['insurance', 'travel_costs'], $failed);
        try {
            $checker->assertComplete($checks);
            self::fail('envoi bloqué attendu');
        } catch (QuoteRuleViolation $e) {
            self::assertSame('Il manque des informations obligatoires : assurance décennale, frais de déplacement (ligne « Déplacement », même gratuite, ou mention dans les conditions).', $e->getMessage());
        }

        $complete = QuoteForm::content(['subject' => 'Salle de bain', 'special_conditions' => 'Déplacement offert.', 'lines' => [['type' => 'labour', 'label' => 'Pose', 'quantity' => '1', 'unit_price' => '100']]], false, 30);
        $checks = $checker->check($complete, new IssuerFacts('Atelier Fictif', '73282932000074', '1 rue Fictive', true, true, true, true), MandatoryMention::cases());
        $checker->assertComplete($checks);
        self::assertSame([], $checker->check($complete, $issuer, []), 'liste administrable : aucune mention contrôlée');
    }

    public function testAttachedQuoteKeepsOnlyTheAmountsPerRateAndItsOwnDetail(): void
    {
        $input = ['mode' => 'document', 'subject' => 'Salle de bain', 'global_discount' => '10', 'deposit_type' => 'percent', 'deposit_value' => '30',
            'lines' => [['type' => 'labour', 'label' => 'Pose', 'unit_price' => '999']],
            'amounts' => ['2000' => '1 000,00', '1000' => '250,5', '550' => ' ']];
        $content = QuoteForm::content($input, false, 30, [2000, 1000, 550], 2000, ['f1']);
        self::assertTrue($content->documentMode);
        self::assertSame(['f1'], $content->documentFiles);
        self::assertSame(['Prestations selon le devis joint (TVA 20 %)', 'Prestations selon le devis joint (TVA 10 %)'], array_map(static fn ($l): string => $l->label, $content->lines), 'lignes du formulaire ignorées, montant vide ignoré');
        self::assertSame([0, null], [$content->globalDiscountBp, $content->deposit], 'remise et acompte : dans le document');
        self::assertSame([125050, 147555], [$content->totals->ht->amount, $content->totals->ttc->amount]);

        $exempt = QuoteForm::content(['mode' => 'document', 'subject' => 'X', 'amounts' => ['0' => '80']], true, 30, [], 0);
        self::assertSame('Prestations selon le devis joint', $exempt->lines[0]->label);

        $checker = new MandatoryMentionsChecker();
        $checks = $checker->check($content, new IssuerFacts('Atelier Fictif', '73282932000074', '1 rue Fictive', true, true, true, true), MandatoryMention::cases());
        $checker->assertComplete($checks); // décompte détaillé et déplacement : dans le devis joint
        $content->assertSendable();

        try {
            $content->withDocumentFiles([])->assertSendable();
            self::fail('devis joint sans fichier : envoi refusé');
        } catch (QuoteRuleViolation $e) {
            self::assertSame('Joignez votre devis (PDF ou photos) avant l’envoi.', $e->getMessage());
        }

        $this->expectExceptionMessage('Montant HT invalide.');
        QuoteForm::content(['mode' => 'document', 'subject' => 'X', 'amounts' => ['2000' => 'mille']], false, 30, [2000], 2000);
    }
}
