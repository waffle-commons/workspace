<?php

declare(strict_types=1);

namespace Workspace\WebAuthn;

use Waffle\Commons\Contracts\Cache\CacheInterface;

/**
 * {@see SharedStoreInterface} sur le cache PSR-16 : pour les caches `array` et
 * `file`, en dev et en test seulement. PSR-16 n'a pas de commande atomique : la
 * lecture et l'effacement de {@see self::take()} sont deux commandes, et une valeur
 * dont l'effacement échoue n'est pas rendue. Deux workers qui lisent le même défi au
 * même instant pourraient encore le consommer tous les deux : hors dev et test,
 * WebAuthnFactory refuse donc de démarrer sur ce stockage et exige
 * `waffle.cache.adapter: redis` ({@see RedisSharedStore}).
 */
final readonly class CacheSharedStore implements SharedStoreInterface
{
    /** Préfixe des entrées dans le cache (avant le préfixe propre à l'adaptateur). */
    public const string KEY_PREFIX = 'webauthn_';

    public function __construct(
        private CacheInterface $cache,
    ) {}

    #[\Override]
    public function get(string $key): ?string
    {
        $value = $this->cache->get(self::KEY_PREFIX . $key);

        return is_string($value) ? $value : null;
    }

    #[\Override]
    public function put(string $key, string $value, ?int $ttl = null): void
    {
        $this->cache->set(self::KEY_PREFIX . $key, $value, $ttl);
    }

    #[\Override]
    public function putIfAbsent(string $key, string $value, ?int $ttl = null): bool
    {
        if ($this->cache->has(self::KEY_PREFIX . $key)) {
            return false;
        }

        return $this->cache->set(self::KEY_PREFIX . $key, $value, $ttl);
    }

    #[\Override]
    public function take(string $key): ?string
    {
        $value = $this->cache->get(self::KEY_PREFIX . $key);
        // Usage unique : la valeur n'est rendue que si l'effacement a eu lieu.
        if (!$this->cache->delete(self::KEY_PREFIX . $key)) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    #[\Override]
    public function compareAndSwap(string $key, string $expected, string $value): bool
    {
        if ($this->get($key) !== $expected) {
            return false;
        }

        return $this->cache->set(self::KEY_PREFIX . $key, $value);
    }
}
