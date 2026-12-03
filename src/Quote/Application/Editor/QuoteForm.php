<?php

declare(strict_types=1);

namespace App\Quote\Application\Editor;

use App\Quote\Domain\Quote\Deposit;
use App\Quote\Domain\Quote\LineType;
use App\Quote\Domain\Quote\QuoteConditions;
use App\Quote\Domain\Quote\QuoteContent;
use App\Quote\Domain\Quote\QuoteLine;
use App\Quote\Domain\Quote\QuoteRuleViolation;
use App\Quote\Domain\Quote\VatRate;

/**
 * PR04 — lecture de la saisie de l'éditeur (formats français : « 1 150,00 », « 2,5 », « 5 % ») en contenu de devis.
 * Les lignes entièrement vides sont ignorées.
 */
final class QuoteForm
{
    private const int MAX_DECIMALS_MONEY = 2;
    private const int MAX_DECIMALS_QUANTITY = 3;
    public const string DOCUMENT_MODE = 'document';
    public const string DOCUMENT_LINE = 'Prestations selon le devis joint';

    /**
     * @param array<string, mixed> $input
     * @param list<int>            $acceptedVatBp taux acceptés (points de base) ; vide : tout taux valide
     * @param list<string>         $documentFiles fichiers du devis joint (connus du serveur, jamais lus dans $input)
     */
    public static function content(array $input, bool $vatExempt, int $defaultValidityDays, array $acceptedVatBp = [], int $defaultVatBp = VatRate::STANDARD, array $documentFiles = []): QuoteContent
    {
        if (self::DOCUMENT_MODE === ($input['mode'] ?? null)) {
            return self::documentContent($input, $vatExempt, $defaultValidityDays, $acceptedVatBp, $defaultVatBp, $documentFiles);
        }
        $lines = [];
        foreach (\is_array($input['lines'] ?? null) ? $input['lines'] : [] as $raw) {
            if (!\is_array($raw)) {
                continue;
            }
            $label = self::text($raw, 'label') ?? '';
            $type = LineType::tryFrom(self::text($raw, 'type') ?? '') ?? LineType::Service;
            if ('' === $label && null === self::text($raw, 'quantity') && null === self::text($raw, 'unit_price')) {
                continue;
            }
            $lines[] = new QuoteLine(
                $type,
                $label,
                self::text($raw, 'description'),
                $type->isPriced() ? self::decimal(self::text($raw, 'quantity') ?? '1', self::MAX_DECIMALS_QUANTITY, 'Quantité invalide.') : 0,
                self::text($raw, 'unit'),
                $type->isPriced() ? self::decimal(self::text($raw, 'unit_price') ?? '0', self::MAX_DECIMALS_MONEY, 'Prix unitaire invalide.') : 0,
                $type->isPriced() ? self::percent(self::text($raw, 'discount')) : 0,
                $type->isPriced() ? self::vat(self::text($raw, 'vat'), $acceptedVatBp, $defaultVatBp) : VatRate::of($defaultVatBp),
            );
        }
        $depositValue = self::text($input, 'deposit_value');
        $deposit = match (self::text($input, 'deposit_type')) {
            'percent' => null === $depositValue ? null : Deposit::percent(self::percent($depositValue)),
            'amount' => null === $depositValue ? null : Deposit::amount(self::decimal($depositValue, self::MAX_DECIMALS_MONEY, 'Montant d’acompte invalide.')),
            default => null,
        };

        return new QuoteContent(
            self::text($input, 'subject') ?? '',
            $lines,
            self::conditions($input, $defaultValidityDays),
            self::percent(self::text($input, 'global_discount')),
            $deposit,
            $vatExempt,
            false,
            $documentFiles, // gardés si l'artisan revient au formulaire puis repasse au devis joint
        );
    }

    /**
     * Devis joint : le document de l'artisan fait foi ; seuls l'objet, les montants HT par taux (pour les totaux, la
     * comparaison des devis et les e-mails) et les conditions communes sont saisis. Une ligne par taux renseigné.
     *
     * @param array<string, mixed> $input
     * @param list<int>            $acceptedVatBp
     * @param list<string>         $documentFiles
     */
    private static function documentContent(array $input, bool $vatExempt, int $defaultValidityDays, array $acceptedVatBp, int $defaultVatBp, array $documentFiles): QuoteContent
    {
        $lines = [];
        foreach (\is_array($input['amounts'] ?? null) ? $input['amounts'] : [] as $rate => $amount) {
            $amount = \is_string($amount) ? trim($amount) : '';
            if ('' === $amount) {
                continue;
            }
            $vat = $vatExempt ? VatRate::of($defaultVatBp) : self::vat((string) $rate, $acceptedVatBp, $defaultVatBp);
            $lines[] = new QuoteLine(
                LineType::Service,
                $vatExempt ? self::DOCUMENT_LINE : \sprintf('%s (TVA %s %%)', self::DOCUMENT_LINE, rtrim(rtrim(number_format($vat->value / 100, 2, ',', ''), '0'), ',')),
                null,
                1000, // quantité 1
                null,
                self::decimal($amount, self::MAX_DECIMALS_MONEY, 'Montant HT invalide.'),
                0,
                $vat,
            );
        }

        return new QuoteContent(self::text($input, 'subject') ?? '', $lines, self::conditions($input, $defaultValidityDays), 0, null, $vatExempt, true, $documentFiles);
    }

    /** @param array<string, mixed> $input */
    private static function conditions(array $input, int $defaultValidityDays): QuoteConditions
    {
        $start = self::text($input, 'start_date');
        $startDate = null === $start ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $start) ?: throw new QuoteRuleViolation('Date de début invalide.'));
        $validity = self::text($input, 'validity_days');

        return new QuoteConditions(
            null === $validity ? $defaultValidityDays : (ctype_digit($validity) ? (int) $validity : throw new QuoteRuleViolation('Durée de validité invalide.')),
            self::text($input, 'execution_delay'),
            $startDate,
            self::text($input, 'payment_terms'),
            array_values(array_filter(\is_array($input['payment_methods'] ?? null) ? $input['payment_methods'] : [], static fn (mixed $m): bool => \is_string($m) && '' !== trim($m))),
            self::text($input, 'guarantees'),
            self::text($input, 'special_conditions'),
            self::text($input, 'client_note'),
        );
    }

    /** « 1 150,50 » → 115050 (2 décimales) ; « 2,5 » → 2500 (3 décimales). */
    public static function decimal(string $value, int $decimals, string $error): int
    {
        $normalized = str_replace([' ', "\u{a0}", "\u{202f}", ','], ['', '', '', '.'], trim($value));
        if (1 !== preg_match('/^\d{1,9}(\.\d{1,'.$decimals.'})?$/', $normalized)) {
            throw new QuoteRuleViolation($error);
        }
        [$int, $frac] = array_pad(explode('.', $normalized), 2, '');

        return (int) $int * 10 ** $decimals + (int) str_pad($frac, $decimals, '0');
    }

    /** @param list<int> $accepted */
    private static function vat(?string $value, array $accepted, int $default): VatRate
    {
        if (null === $value) {
            return VatRate::of($default);
        }
        if (!ctype_digit($value) || ([] !== $accepted && !\in_array((int) $value, $accepted, true))) {
            throw new QuoteRuleViolation('Taux de TVA non proposé : choisissez un taux de la liste.');
        }

        return VatRate::of((int) $value);
    }

    /** « 5 » ou « 5,5 % » → points de base (5 % = 500). */
    private static function percent(?string $value): int
    {
        if (null === $value) {
            return 0;
        }

        return self::decimal(rtrim(str_replace('%', '', $value)), self::MAX_DECIMALS_MONEY, 'Pourcentage invalide.');
    }

    /** @param array<array-key, mixed> $input */
    private static function text(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        if (\is_int($value) || \is_float($value)) {
            $value = (string) $value;
        }

        return \is_string($value) && '' !== trim($value) ? trim($value) : null;
    }
}
