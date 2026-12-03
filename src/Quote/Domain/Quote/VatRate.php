<?php

declare(strict_types=1);

namespace App\Quote\Domain\Quote;

/**
 * PR04.2 — taux de TVA d'une ligne de devis, en points de base (2 000 = 20 %). Les taux proposés aux artisans sont
 * administrables (back-office, paramètre `vat.quote_rates`) ; une ligne garde le taux choisi même s'il est retiré
 * ensuite de la liste (devis envoyés inchangés).
 */
final readonly class VatRate
{
    public const int STANDARD = 2000;
    public const int MAX = 10_000;
    /** Taux réduits de la rénovation (10 % / 5,5 %) : attestation du client requise. */
    private const array CERTIFICATE_RATES = [1000, 550];

    private function __construct(public int $value)
    {
    }

    public static function of(int $basisPoints): self
    {
        if ($basisPoints < 0 || $basisPoints > self::MAX) {
            throw new QuoteRuleViolation('Taux de TVA invalide (de 0 à 100 %).');
        }

        return new self($basisPoints);
    }

    public static function standard(): self
    {
        return new self(self::STANDARD);
    }

    /** 2000 → « 20 % », 550 → « 5,5 % », 210 → « 2,1 % ». */
    public function label(): string
    {
        $text = rtrim(rtrim(number_format($this->value / 100, 2, ',', ''), '0'), ',');

        return $text.' %';
    }

    /** Taux réduits : attestation du client requise (rappel informatif, PR04.2). */
    public function needsClientCertificate(): bool
    {
        return \in_array($this->value, self::CERTIFICATE_RATES, true);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
