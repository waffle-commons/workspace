<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnAssertionExceptionInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\PlainWriteCredentialRepository;
use Workspace\WebAuthn\SharedCredentialRepository;
use Workspace\WebAuthn\SharedStoreInterface;
use Workspace\WebAuthn\SignCountRegressionException;

/**
 * Le dépôt de passkeys de référence (S-W1-03, S-WA-03) : dans le stockage partagé,
 * il survit au reset de fin de requête et à un changement de worker, n'enregistre un
 * identifiant qu'une fois et avance le compteur par comparaison et remplacement.
 */
final class SharedCredentialRepositoryTest extends TestCase
{
    public function testUnePasskeyEnregistreeParUnWorkerEstTrouveeParUnAutre(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        // Clé binaire (COSE) : elle doit revenir à l'octet près.
        $key = random_bytes(77);

        new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', $key, 'user-a', 3, ['internal']));
        $other = new SharedCredentialRepository($store);
        $found = $other->findByCredentialId('id-1');

        static::assertNotNull($found);
        static::assertSame($key, $found->publicKey());
        static::assertSame('user-a', $found->userHandle());
        static::assertSame(3, $found->signCount());
        static::assertSame(['internal'], $found->transports());
        static::assertNotInstanceOf(ResettableInterface::class, $other);
    }

    public function testLesPasskeysDUnUtilisateurSontListees(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));
        $repository->save(new RegisteredCredential('id-2', 'k2', 'user-a', 0));
        $repository->save(new RegisteredCredential('id-3', 'k3', 'user-b', 0));

        $ids = array_map(
            static fn(RegisteredCredentialInterface $c): string => $c->credentialId(),
            $repository->findByUserHandle('user-a'),
        );

        static::assertSame(['id-1', 'id-2'], $ids);
        static::assertSame([], $repository->findByUserHandle('inconnu'));
    }

    public function testUnIdentifiantNEstEnregistreQuUneFois(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        $this->expectException(InvalidWebAuthnRegistrationException::class);
        $this->expectExceptionMessage('Cet identifiant WebAuthn est déjà enregistré.');

        $repository->save(new RegisteredCredential('id-1', 'k2', 'user-b', 0));
    }

    public function testLeCompteurNAvanceQueDepuisLaValeurAttendue(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        static::assertInstanceOf(SignCountCompareAndSetInterface::class, $repository);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));

        static::assertTrue($repository->compareAndSetSignCount('id-1', 5, 6));
        // Une seconde assertion qui a lu 5 en même temps perd la course.
        static::assertFalse($repository->compareAndSetSignCount('id-1', 5, 6));
        static::assertFalse($repository->compareAndSetSignCount('inconnu', 0, 1));
        static::assertSame(6, $repository->findByCredentialId('id-1')?->signCount());

        $repository->updateSignCount('id-1', 9);
        $repository->updateSignCount('inconnu', 9);
        static::assertSame(9, $repository->findByCredentialId('id-1')?->signCount());
        static::assertNull($repository->findByCredentialId('inconnu'));
    }

    /**
     * S-WA-03 : le compteur ne recule jamais et ne reste jamais sur place, sauf 0 sur
     * un 0 stocké (authentificateur sans compteur) ; 0 sur une valeur non nulle n'est
     * jamais valide.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function compteursQuiNAvancentPas(): iterable
    {
        yield 'valeur inférieure' => [6, 5];
        yield 'valeur égale' => [6, 6];
        yield '0 sur une valeur non nulle' => [6, 0];
        yield 'valeur négative sur 0' => [0, -1];
    }

    #[DataProvider('compteursQuiNAvancentPas')]
    public function testUpdateSignCountRefuseUnCompteurQuiNAvancePas(int $stored, int $next): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', $stored));

        try {
            $repository->updateSignCount('id-1', $next);
            static::fail('Un compteur qui n\'avance pas doit être refusé.');
        } catch (SignCountRegressionException $exception) {
            static::assertInstanceOf(InvalidWebAuthnAssertionExceptionInterface::class, $exception);
            static::assertSame(401, $exception->getCode());
            static::assertStringContainsString('compteur de signatures', $exception->getMessage());
        }

        static::assertSame($stored, $repository->findByCredentialId('id-1')?->signCount());
    }

    #[DataProvider('compteursQuiNAvancentPas')]
    public function testLaComparaisonRefuseUnCompteurQuiNAvancePas(int $stored, int $next): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', $stored));

        static::assertFalse($repository->compareAndSetSignCount('id-1', $stored, $next));
        static::assertSame($stored, $repository->findByCredentialId('id-1')?->signCount());
    }

    public function testUnAuthentificateurSansCompteurGardeSonZero(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        $repository->updateSignCount('id-1', 0);
        static::assertTrue($repository->compareAndSetSignCount('id-1', 0, 0));
        static::assertSame(0, $repository->findByCredentialId('id-1')?->signCount());

        $repository->updateSignCount('id-1', 1);
        static::assertSame(1, $repository->findByCredentialId('id-1')?->signCount());
    }

    /** Une écriture concurrente entre la lecture et l'écriture est relue, puis jugée à nouveau. */
    public function testUpdateSignCountRejugeApresUneEcritureConcurrente(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        $repository = new SharedCredentialRepository($store);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));
        $racing = new SharedCredentialRepository($store);

        $flaky = static::createStub(SharedStoreInterface::class);
        $flaky->method('get')->willReturnCallback($store->get(...));
        $flaky
            ->method('compareAndSwap')
            ->willReturnCallback(static function (string $key, string $expected, string $value) use (
                $store,
                $racing,
            ): bool {
                // Une assertion concurrente avance le compteur à 7 juste avant l'écriture.
                if ($racing->findByCredentialId('id-1')?->signCount() === 5) {
                    $racing->updateSignCount('id-1', 7);
                }

                return $store->compareAndSwap($key, $expected, $value);
            });

        try {
            new SharedCredentialRepository($flaky)->updateSignCount('id-1', 6);
            static::fail('Le compteur 6 ne doit pas remplacer le 7 écrit entre-temps.');
        } catch (SignCountRegressionException) {
            static::assertSame(7, $repository->findByCredentialId('id-1')?->signCount());
        }
    }

    /** Une écriture concurrente qui change sans cesse le compteur fait échouer la mise à jour. */
    public function testUnCompteurQuiChangeSansCesseRefuseLaMiseAJour(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));

        $flaky = static::createStub(SharedStoreInterface::class);
        $flaky->method('get')->willReturnCallback($store->get(...));
        $flaky->method('compareAndSwap')->willReturn(false);

        $this->expectException(SignCountRegressionException::class);
        $this->expectExceptionMessageMatches('/a changé sans cesse/');

        new SharedCredentialRepository($flaky)->updateSignCount('id-1', 6);
    }

    /** Une entrée abîmée n'est jamais crue. */
    public function testUneEntreeAbimeeNEstPasUnePasskey(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        $repository = new SharedCredentialRepository($store);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        foreach ([
            'pas du json',
            '{"id":"id-1"}',
            '{"id":"id-1","key":"%%%","user":"u","count":0,"transports":[]}',
        ] as $raw) {
            self::overwriteAll($store, $raw);
            static::assertNull($repository->findByCredentialId('id-1'));
            static::assertSame([], $repository->findByUserHandle('user-a'));
            static::assertFalse($repository->compareAndSetSignCount('id-1', 0, 1));
        }
    }

    /** Une écriture concurrente qui change sans cesse l'index fait échouer l'enregistrement. */
    public function testUnIndexQuiChangeSansCesseRefuseLEnregistrement(): void
    {
        $store = static::createStub(SharedStoreInterface::class);
        $store
            ->method('putIfAbsent')
            ->willReturnCallback(static fn(string $key): bool => str_starts_with($key, 'cred_'));
        $store->method('get')->willReturn('[]');
        $store->method('compareAndSwap')->willReturn(false);

        $this->expectException(InvalidWebAuthnRegistrationException::class);
        $this->expectExceptionMessageMatches('/a changé sans cesse/');

        new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));
    }

    /**
     * S-WA-03 : sur un stockage sans comparaison atomique, le dépôt ne s'en dit pas
     * capable, mais reste complet et refuse lui-même un compteur qui recule.
     */
    public function testLeDepotSansComparaisonAtomiqueDelegueEtRefuseLeRecul(): void
    {
        $repository = new PlainWriteCredentialRepository(new SharedCredentialRepository(new CacheSharedStore(
            new ArrayCache(),
        )));
        static::assertNotInstanceOf(SignCountCompareAndSetInterface::class, $repository);

        $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 4));
        $repository->updateSignCount('id-1', 5);
        static::assertSame(5, $repository->findByCredentialId('id-1')?->signCount());
        static::assertCount(1, $repository->findByUserHandle('user-a'));

        $this->expectException(SignCountRegressionException::class);
        $repository->updateSignCount('id-1', 5);
    }

    private static function overwriteAll(CacheSharedStore $store, string $raw): void
    {
        $store->put('cred_' . substr(hash('sha256', 'id-1'), 0, 40), $raw);
        $store->put('user_' . substr(hash('sha256', 'user-a'), 0, 40), $raw === 'pas du json' ? $raw : '["id-1"]');
    }
}
