<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * RG-045 — échecs de connexion comptés pour le couple compte + IP (fenêtre glissante, seuils administrables
 * `auth.login_max_attempts` / `auth.login_window_min`) : au double du seuil, connexion refusée jusqu'à la fin de la
 * fenêtre (palier de délai, P-44). Limité au couple, le blocage évite qu'un tiers puisse verrouiller le compte de
 * quelqu'un d'autre depuis une autre IP. Aucun captcha : rien ne ralentit une connexion normale.
 */
final readonly class LoginAttemptGuard
{
    private CacheStorage $storage;

    public function __construct(
        private SettingsProvider $settings,
        #[Autowire(service: 'cache.rate_limiter')]
        CacheItemPoolInterface $pool,
    ) {
        $this->storage = new CacheStorage($pool);
    }

    /** @return \DateTimeImmutable|null fin du blocage, null si la tentative est permise */
    public function blockedUntil(?string $email, ?string $ip): ?\DateTimeImmutable
    {
        $limit = $this->pair($email, $ip)->consume(0);

        return 0 === $limit->getRemainingTokens() ? $limit->getRetryAfter() : null;
    }

    public function recordFailure(?string $email, ?string $ip): void
    {
        $this->pair($email, $ip)->consume();
    }

    /** Connexion réussie : compteur remis à zéro. */
    public function recordSuccess(?string $email, ?string $ip): void
    {
        $this->pair($email, $ip)->reset();
    }

    private function pair(?string $email, ?string $ip): LimiterInterface
    {
        $factory = new RateLimiterFactory([
            'id' => 'login_pair',
            'policy' => 'sliding_window',
            'limit' => 2 * $this->max(),
            'interval' => \sprintf('%d minutes', $this->settings->int(SettingKey::AuthLoginWindowMin)),
        ], $this->storage);

        return $factory->create(self::accountKey($email).'|'.self::ipKey($ip));
    }

    private function max(): int
    {
        return $this->settings->int(SettingKey::AuthLoginMaxAttempts);
    }

    /** Empreinte de l'adresse : aucune adresse en clair dans le cache. */
    private static function accountKey(?string $email): string
    {
        return hash('sha256', mb_strtolower(trim((string) $email)));
    }

    private static function ipKey(?string $ip): string
    {
        return $ip ?? 'unknown';
    }
}
