<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Workspace\Factory\WebAuthnFactory;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\RedisSharedStore;
use Workspace\WebAuthn\SharedChallengeStore;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Queue\JournalEspion;

/**
 * Câblage WebAuthn du playground (AXE 6 / AUTH-01) : les défis et les passkeys vivent
 * dans le stockage partagé et survivent au reset du conteneur de fin de requête
 * (S-W1-03) ; le dépôt ne promet la comparaison atomique du compteur que sur Redis
 * (S-WA-03) ; hors dev et test, un stockage non atomique refuse le démarrage.
 */
final class WebAuthnFactoryTest extends TestCase
{
    public function testLeMagasinDeDefisSurvitAuResetDeFinDeRequete(): void
    {
        $container = new Container();
        WebAuthnFactory::register(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new JournalEspion(),
            Constant::ENV_TEST,
        );

        $store = $container->get(SharedChallengeStore::class);
        static::assertInstanceOf(SharedChallengeStore::class, $store);
        $ceremony = $container->get(WebAuthnCeremony::class);
        static::assertInstanceOf(WebAuthnCeremony::class, $ceremony);

        $ceremonyId = str_repeat('ab', 16);
        $store->remember($ceremonyId, $ceremony->startAuthentication(userHandle: ''));
        $container->reset();

        $after = $container->get(SharedChallengeStore::class);
        static::assertInstanceOf(SharedChallengeStore::class, $after);
        static::assertNotNull($after->take($ceremonyId));
    }

    /** S-W1-03 : une passkey enregistrée à une requête sert à la suivante, après le reset. */
    public function testUnePasskeyEnregistreeSurvitAuResetDeFinDeRequete(): void
    {
        $container = new Container();
        WebAuthnFactory::register(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new JournalEspion(),
            Constant::ENV_DEV,
        );
        $repository = $container->get(CredentialRepositoryInterface::class);
        static::assertInstanceOf(CredentialRepositoryInterface::class, $repository);

        $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 0));
        $container->reset();

        $after = $container->get(CredentialRepositoryInterface::class);
        static::assertInstanceOf(CredentialRepositoryInterface::class, $after);
        static::assertNotNull($after->findByCredentialId('id-1'));
    }

    /**
     * S-WA-03 : sur Redis, le dépôt offre la comparaison atomique du compteur (script
     * Lua) : l'authenticator s'en sert et ne s'en plaint pas, en production comprise.
     */
    public function testLeDepotSurRedisOffreLaComparaisonAtomique(): void
    {
        $journal = new JournalEspion();
        $container = new Container();

        // Aucune commande n'est envoyée : le pool ne se connecte qu'au premier emprunt.
        WebAuthnFactory::register(
            $container,
            new ArrayConfig(['waffle.cache.adapter' => 'redis']),
            new ArrayCache(),
            $journal,
            Constant::ENV_PROD,
        );

        static::assertInstanceOf(
            SignCountCompareAndSetInterface::class,
            $container->get(CredentialRepositoryInterface::class),
        );
        static::assertSame([], $journal->entries);
    }

    /**
     * S-WA-03 : en dev et en test, le cache PSR-16 reste admis, sans comparaison
     * atomique : le dépôt ne s'en dit pas capable et l'authenticator l'écrit dans le
     * journal.
     */
    public function testLeDepotSurLeCacheNeSeDitPasAtomiqueEtLAuthenticatorLeSignale(): void
    {
        $journal = new JournalEspion();
        $container = new Container();

        WebAuthnFactory::register(
            $container,
            new ArrayConfig(['waffle.cache.adapter' => 'file']),
            new ArrayCache(),
            $journal,
            Constant::ENV_DEV,
        );

        static::assertNotInstanceOf(
            SignCountCompareAndSetInterface::class,
            $container->get(CredentialRepositoryInterface::class),
        );
        static::assertCount(1, $journal->entries);
        static::assertSame('warning', $journal->entries[0][0]);
    }

    /** @return iterable<string, array{string}> */
    public static function environnementsDeProduction(): iterable
    {
        yield 'prod' => [Constant::ENV_PROD];
        yield 'un environnement inconnu' => ['staging'];
    }

    /** Hors dev et test, un stockage sans opérations atomiques refuse le démarrage. */
    #[DataProvider('environnementsDeProduction')]
    public function testHorsDevEtTestUnCacheQuiNEstPasRedisRefuseLeDemarrage(string $env): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('WebAuthn exige en production un stockage atomique');

        WebAuthnFactory::store(new ArrayConfig(['waffle.cache.adapter' => 'file']), new ArrayCache(), $env);
    }

    public function testLeStockageEstRedisQuandLeCacheLEst(): void
    {
        static::assertInstanceOf(RedisSharedStore::class, WebAuthnFactory::store(
            new ArrayConfig(['waffle.cache.adapter' => 'redis']),
            new ArrayCache(),
            Constant::ENV_PROD,
        ));
        static::assertInstanceOf(RedisSharedStore::class, WebAuthnFactory::store(
            new ArrayConfig([
                'waffle.cache.adapter' => 'redis',
                'waffle.auth.webauthn.redis_prefix' => 'app:webauthn:',
            ]),
            new ArrayCache(),
            Constant::ENV_PROD,
        ));
        static::assertInstanceOf(CacheSharedStore::class, WebAuthnFactory::store(
            new ArrayConfig(['waffle.cache.adapter' => 'array']),
            new ArrayCache(),
            Constant::ENV_TEST,
        ));
    }
}
