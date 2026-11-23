<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnAssertionExceptionInterface;
use Workspace\WebAuthn\InMemoryCredentialRepository;

/**
 * Le dépôt de passkeys de démonstration (AUTH-01) : le compteur de signatures
 * n'avance que vers le haut (contrat de CredentialRepositoryInterface::updateSignCount()),
 * sauf 0 sur un 0 stocké (authentificateur sans compteur).
 */
final class InMemoryCredentialRepositoryTest extends TestCase
{
    public function testLeCompteurAvance(): void
    {
        $repository = self::repositoryWith(5);

        $repository->updateSignCount('cred-1', 6);

        static::assertSame(6, $repository->findByCredentialId('cred-1')?->signCount());
    }

    public function testZeroSurUnZeroStockeEstAdmis(): void
    {
        $repository = self::repositoryWith(0);

        $repository->updateSignCount('cred-1', 0);

        static::assertSame(0, $repository->findByCredentialId('cred-1')?->signCount());
    }

    /** @return iterable<string, array{int, int}> */
    public static function regressions(): iterable
    {
        yield 'la même valeur' => [5, 5];
        yield 'une valeur plus basse' => [5, 4];
        yield 'zéro sur une valeur non nulle' => [5, 0];
    }

    #[DataProvider('regressions')]
    public function testUnCompteurQuiNAvancePasEstRefuseSansToucherLaValeurStockee(int $stored, int $next): void
    {
        $repository = self::repositoryWith($stored);

        try {
            $repository->updateSignCount('cred-1', $next);
            static::fail('Un compteur qui n\'avance pas a été écrit.');
        } catch (InvalidWebAuthnAssertionExceptionInterface $e) {
            static::assertStringContainsString('compteur de signatures', $e->getMessage());
            static::assertSame(401, $e->getCode());
        }

        static::assertSame($stored, $repository->findByCredentialId('cred-1')?->signCount());
    }

    public function testUnIdentifiantInconnuEstSansEffet(): void
    {
        $repository = new InMemoryCredentialRepository();

        $repository->updateSignCount('inconnu', 1);

        static::assertNull($repository->findByCredentialId('inconnu'));
    }

    /**
     * Le dépôt ne se dit pas atomique : propre à un processus, il ne voit pas les
     * assertions d'un clone servies par un autre worker. L'authenticator l'écrit donc
     * en clair et le signale dans son journal.
     */
    public function testLeDepotNePretendPasALaComparaisonAtomique(): void
    {
        static::assertNotInstanceOf(SignCountCompareAndSetInterface::class, new InMemoryCredentialRepository());
    }

    private static function repositoryWith(int $signCount): InMemoryCredentialRepository
    {
        $repository = new InMemoryCredentialRepository();
        $repository->save(new RegisteredCredential(
            credentialId: 'cred-1',
            publicKey: 'cle-publique',
            userHandle: 'utilisateur-1',
            signCount: $signCount,
        ));

        return $repository;
    }
}
