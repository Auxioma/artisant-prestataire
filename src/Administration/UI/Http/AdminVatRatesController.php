<?php

declare(strict_types=1);

namespace App\Administration\UI\Http;

use App\Administration\Application\Command\ChangeSetting;
use App\Administration\Application\Port\SettingStore;
use App\Administration\Application\Settings\SettingRubric;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Security\CurrentAdministrator;
use App\Shared\Application\Settings\InvalidSettingValue;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\UI\Http\RequestValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * BO13 « TVA des devis » : taux proposés aux artisans dans l'éditeur de devis (ajout, modification, suppression) et taux
 * par défaut d'une nouvelle ligne. Paramètres `vat.quote_rates` et `vat.quote_default_rate`, enregistrés comme les
 * autres réglages (ChangeSetting : motif, journal avant / après). Un devis garde le taux choisi même s'il est retiré.
 */
#[Route('/admin/tva-devis')]
final class AdminVatRatesController extends AbstractController
{
    private const int BASIS_POINTS_PER_PERCENT = 100;
    private const int MAX_BP = 10_000;
    private const int MAX_RATES = 12;

    public function __construct(private readonly SettingStore $store, private readonly CommandBus $commands, private readonly CurrentAdministrator $admin)
    {
    }

    #[Route('', name: 'admin_quote_vat', methods: ['GET'])]
    #[IsGranted('admin.settings.view')]
    public function index(): Response
    {
        return $this->render('admin/settings/vat.html.twig', [
            'rubrics' => array_map(static fn (array $r): string => $r[0], SettingRubric::RUBRICS),
            'rates' => $this->rates(),
            'default' => $this->defaultRate(),
            'max' => self::MAX_RATES,
        ]);
    }

    #[Route('', name: 'admin_quote_vat_save', methods: ['POST'])]
    #[IsGranted('admin.settings.edit')]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_quote_vat', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
        $adminId = $this->admin->id() ?? throw new AccessDeniedHttpException();
        $rates = $this->rates();
        $default = $this->defaultRate();
        $original = RequestValue::int($request->request, 'original', -1);
        try {
            [$rates, $default, $message] = match ($request->request->getString('action')) {
                'add' => $this->add($rates, $default, $this->percent($request->request->getString('rate'))),
                'update' => $this->update($rates, $default, $original, $this->percent($request->request->getString('rate'))),
                'delete' => $this->delete($rates, $default, $original),
                'default' => $this->makeDefault($rates, $original),
                default => throw new AccessDeniedHttpException(),
            };
            $reason = 'TVA des devis : '.$message;
            $this->commands->dispatch(new ChangeSetting(SettingKey::QuoteVatRates->value, $rates, $adminId, $reason, $request->getClientIp()));
            $this->commands->dispatch(new ChangeSetting(SettingKey::QuoteVatDefaultRate->value, $default, $adminId, $reason, $request->getClientIp()));
            $this->addFlash('success', $message.' Les artisans voient la liste à jour sous quelques minutes ; les devis déjà établis gardent leur taux.');
        } catch (\DomainException|InvalidSettingValue $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_quote_vat', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param list<int> $rates
     *
     * @return array{list<int>, int, string}
     */
    private function add(array $rates, int $default, int $rate): array
    {
        if (\in_array($rate, $rates, true)) {
            throw new \DomainException(\sprintf('Le taux %s est déjà proposé.', self::label($rate)));
        }
        if (\count($rates) >= self::MAX_RATES) {
            throw new \DomainException(\sprintf('%d taux au plus.', self::MAX_RATES));
        }

        return [[...$rates, $rate], $default, \sprintf('Taux %s ajouté.', self::label($rate))];
    }

    /**
     * @param list<int> $rates
     *
     * @return array{list<int>, int, string}
     */
    private function update(array $rates, int $default, int $original, int $rate): array
    {
        $this->assertKnown($rates, $original);
        if ($rate !== $original && \in_array($rate, $rates, true)) {
            throw new \DomainException(\sprintf('Le taux %s est déjà proposé.', self::label($rate)));
        }
        $rates = array_map(static fn (int $r): int => $r === $original ? $rate : $r, $rates);

        return [$rates, $default === $original ? $rate : $default, \sprintf('Taux %s remplacé par %s.', self::label($original), self::label($rate))];
    }

    /**
     * @param list<int> $rates
     *
     * @return array{list<int>, int, string}
     */
    private function delete(array $rates, int $default, int $original): array
    {
        $this->assertKnown($rates, $original);
        $rates = array_values(array_filter($rates, static fn (int $r): bool => $r !== $original));
        if ([] === $rates) {
            throw new \DomainException('Gardez au moins un taux : l’éditeur de devis en a besoin.');
        }

        return [$rates, $default === $original ? max($rates) : $default, \sprintf('Taux %s retiré.', self::label($original))];
    }

    /**
     * @param list<int> $rates
     *
     * @return array{list<int>, int, string}
     */
    private function makeDefault(array $rates, int $original): array
    {
        $this->assertKnown($rates, $original);

        return [$rates, $original, \sprintf('Taux %s proposé par défaut sur une nouvelle ligne.', self::label($original))];
    }

    /** @param list<int> $rates */
    private function assertKnown(array $rates, int $rate): void
    {
        if (!\in_array($rate, $rates, true)) {
            throw new \DomainException('Ce taux n’est plus dans la liste : rechargez la page.');
        }
    }

    /** « 5,5 » ou « 5,5 % » → 550 points de base (0 à 100 %, deux décimales au plus). */
    private function percent(string $value): int
    {
        $normalized = str_replace([' ', "\u{a0}", "\u{202f}", '%', ','], ['', '', '', '', '.'], trim($value));
        if (1 !== preg_match('/^\d{1,3}(\.\d{1,2})?$/', $normalized)) {
            throw new \DomainException('Taux invalide : saisissez un pourcentage, par exemple 20 ou 5,5.');
        }
        [$int, $frac] = array_pad(explode('.', $normalized), 2, '');
        $bp = (int) $int * self::BASIS_POINTS_PER_PERCENT + (int) str_pad($frac, 2, '0');
        if ($bp > self::MAX_BP) {
            throw new \DomainException('Taux invalide : 100 % au plus.');
        }

        return $bp;
    }

    /** @return list<int> du plus élevé au plus bas, valeur enregistrée (fraîche, sans le cache des paramètres) */
    private function rates(): array
    {
        $stored = $this->store->find(SettingKey::QuoteVatRates) ?? SettingKey::QuoteVatRates->definition()->default;
        $rates = array_values(array_unique(array_filter(\is_array($stored) ? $stored : [], 'is_int')));
        rsort($rates);

        return $rates;
    }

    private function defaultRate(): int
    {
        $stored = $this->store->find(SettingKey::QuoteVatDefaultRate) ?? SettingKey::QuoteVatDefaultRate->definition()->default;

        return \is_int($stored) ? $stored : 2000;
    }

    private static function label(int $bp): string
    {
        $text = number_format($bp / self::BASIS_POINTS_PER_PERCENT, 2, ',', '');

        return rtrim(rtrim($text, '0'), ',').' %';
    }
}
