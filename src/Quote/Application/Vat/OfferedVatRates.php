<?php

declare(strict_types=1);

namespace App\Quote\Application\Vat;

use App\Quote\Domain\Quote\QuoteContent;
use App\Quote\Domain\Quote\VatRate;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;

/**
 * Taux de TVA proposés dans l'éditeur de devis (back-office, « TVA des devis ») : liste décroissante et taux par défaut
 * d'une nouvelle ligne. Un taux retiré de la liste reste accepté sur un devis qui l'utilise déjà.
 */
final readonly class OfferedVatRates
{
    public function __construct(private SettingsProvider $settings)
    {
    }

    /** @return list<VatRate> du plus élevé au plus bas */
    public function all(): array
    {
        $values = array_values(array_unique(array_filter($this->settings->intList(SettingKey::QuoteVatRates), static fn (int $v): bool => $v >= 0 && $v <= VatRate::MAX)));
        rsort($values);

        return array_map(VatRate::of(...), [] === $values ? [VatRate::STANDARD] : $values);
    }

    public function default(): VatRate
    {
        $default = $this->settings->int(SettingKey::QuoteVatDefaultRate);
        foreach ($this->all() as $rate) {
            if ($rate->value === $default) {
                return $rate;
            }
        }

        return $this->all()[0];
    }

    /**
     * Taux acceptés à l'enregistrement : ceux proposés, plus ceux déjà présents sur le devis.
     *
     * @return list<int>
     */
    public function acceptedFor(?QuoteContent $existing): array
    {
        $values = array_map(static fn (VatRate $r): int => $r->value, $this->all());
        foreach ($existing->lines ?? [] as $line) {
            $values[] = $line->vatRate->value;
        }

        return array_values(array_unique($values));
    }

    /**
     * Options de l'éditeur : taux proposés, plus ceux du devis en cours s'ils ont été retirés depuis.
     *
     * @return list<VatRate>
     */
    public function optionsFor(?QuoteContent $existing): array
    {
        $values = $this->acceptedFor($existing);
        rsort($values);

        return array_map(VatRate::of(...), $values);
    }
}
