<?php

declare(strict_types=1);

namespace Workspace\Factory;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Auth\WebAuthn\WebAuthnLibAdapter;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnVerifierInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant as CacheConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\PlainWriteCredentialRepository;
use Workspace\WebAuthn\RedisSharedStore;
use Workspace\WebAuthn\SharedChallengeStore;
use Workspace\WebAuthn\SharedCredentialRepository;
use Workspace\WebAuthn\SharedRegistrationStore;
use Workspace\WebAuthn\SharedStoreInterface;

/**
 * WebAuthn / passkeys du playground (AXE 6 / AUTH-01), hors de l'AppKernelFactory.
 *
 * Le cœur cryptographique (WebAuthnLibAdapter, sans état) enveloppe
 * `web-auth/webauthn-lib`. Les parties avec état sont fournies par l'application et
 * vivent dans un stockage partagé par tous les workers, jamais en mémoire (S-W1-03) :
 * les défis d'enrôlement et de connexion (usage unique) et le dépôt de passkeys de
 * référence. Avec `waffle.cache.adapter: redis`, ce stockage est Redis (commandes
 * atomiques, sous `waffle.auth.webauthn.redis_prefix`, précédé de
 * `waffle.redis.namespace`) ; sinon le cache PSR-16, en dev et en test seulement.
 */
final class WebAuthnFactory
{
    private const string KEY = 'waffle.auth.webauthn.';

    /**
     * Le vérificateur, réglé par `waffle.auth.webauthn.*` : `relying_party_id`,
     * `relying_party_name` et `allowed_origins`.
     */
    public static function verifier(ConfigInterface $config): WebAuthnLibAdapter
    {
        /** @var list<string> $origins */
        $origins = $config->getArray(key: self::KEY . 'allowed_origins') ?? ['https://localhost:8443'];

        return new WebAuthnLibAdapter(
            $config->getString(self::KEY . 'relying_party_id') ?? 'localhost',
            $config->getString(self::KEY . 'relying_party_name') ?? 'Waffle Workspace',
            $origins,
        );
    }

    /**
     * Le stockage partagé : Redis quand le cache l'est, le cache PSR-16 sinon.
     *
     * Le cache PSR-16 n'a ni lecture-effacement ni comparaison atomiques : deux workers
     * pourraient y consommer le même défi, ou faire reculer un compteur de signatures.
     * Hors dev et test, ce repli refuse donc le démarrage ; dev et test le gardent,
     * avec l'avertissement de l'authenticator dans le journal.
     *
     * @throws RuntimeException Hors dev et test, un cache qui n'est pas Redis.
     */
    public static function store(ConfigInterface $config, CacheInterface $cache, string $env): SharedStoreInterface
    {
        if ($config->getString('waffle.cache.adapter') === CacheConstant::BACKEND_REDIS) {
            $prefix = $config->getString(self::KEY . 'redis_prefix') ?? '';

            return new RedisSharedStore(
                RedisPoolFactory::create($config->getString('waffle.cache.redis_dsn') ?? 'redis://127.0.0.1:6379'),
                RedisKeyNamespace::apply($config, $prefix !== '' ? $prefix : RedisSharedStore::DEFAULT_PREFIX),
            );
        }

        if (SecretFactory::isProduction($env)) {
            throw new RuntimeException(
                'Configuration invalide : WebAuthn exige en production un stockage atomique partagé par les '
                . 'workers (waffle.cache.adapter: redis). Le cache PSR-16 laisserait deux workers consommer '
                . 'le même défi ou faire reculer un compteur de signatures (fail-closed).',
            );
        }

        return new CacheSharedStore($cache);
    }

    /**
     * Enregistre le vérificateur, le dépôt de passkeys, les deux magasins de cérémonie
     * et la cérémonie (qui rejoue les options d'enrôlement côté serveur), puis rend
     * l'authenticator qui vérifie l'assertion entrante. `$logger` reçoit
     * l'avertissement de l'authenticator quand un dépôt n'offre pas la comparaison
     * atomique du compteur.
     *
     * @throws RuntimeException Hors dev et test, un cache qui n'est pas Redis.
     */
    public static function register(
        ContainerInterface $container,
        ConfigInterface $config,
        CacheInterface $cache,
        LoggerInterface $logger,
        string $env,
    ): WebAuthnAuthenticator {
        $verifier = self::verifier($config);
        $store = self::store($config, $cache, $env);
        $shared = new SharedCredentialRepository($store);
        $credentials = self::credentials($store, $shared);
        $challenges = new SharedChallengeStore($store);
        $registrations = new SharedRegistrationStore($store);
        $container->set(WebAuthnVerifierInterface::class, $verifier);
        $container->set(CredentialRepositoryInterface::class, $credentials);
        $container->set(SharedCredentialRepository::class, $shared);
        $container->set(SharedChallengeStore::class, $challenges);
        $container->set(SharedRegistrationStore::class, $registrations);
        $container->set(WebAuthnCeremony::class, new WebAuthnCeremony($verifier, $credentials, $registrations));

        return new WebAuthnAuthenticator($verifier, $challenges, $credentials, $logger);
    }

    /**
     * S-WA-03 : le dépôt ne promet la comparaison atomique du compteur que sur Redis
     * (script Lua). Sur le cache PSR-16, qui lit puis écrit, il ne la promet pas :
     * l'authenticator le signale dans le journal et écrit le compteur par
     * `updateSignCount()`, qui refuse tout recul.
     */
    private static function credentials(
        SharedStoreInterface $store,
        SharedCredentialRepository $shared,
    ): CredentialRepositoryInterface {
        return $store instanceof RedisSharedStore ? $shared : new PlainWriteCredentialRepository($shared);
    }
}
