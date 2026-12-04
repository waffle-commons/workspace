<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use PHPUnit\Framework\TestCase;
use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Auth\WebAuthn\RegistrationOptions;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\PendingOptions;
use Workspace\WebAuthn\SharedChallengeStore;
use Workspace\WebAuthn\SharedRegistrationStore;

/**
 * Les magasins de cérémonie (S-W1-03, S-WA-02) : les options émises sont gardées
 * côté serveur, rendues une fois, et une entrée abîmée ou un identifiant d'une autre
 * forme ne rend rien.
 */
final class SharedCeremonyStoresTest extends TestCase
{
    private const string CEREMONY = '0123456789abcdef0123456789abcdef';

    public function testLesOptionsDAssertionSontRenduesUneFois(): void
    {
        $store = new SharedChallengeStore(new CacheSharedStore(new ArrayCache()));
        $store->remember(self::CEREMONY, new AssertionOptions('defi', '{"challenge":"defi"}'));

        $taken = $store->take(self::CEREMONY);

        static::assertNotNull($taken);
        static::assertSame('defi', $taken->challenge());
        static::assertSame('{"challenge":"defi"}', $taken->toJson());
        static::assertNull($store->take(self::CEREMONY));
    }

    public function testLesOptionsDEnrolementSontRenduesUneFois(): void
    {
        $store = new SharedRegistrationStore(new CacheSharedStore(new ArrayCache()));
        $store->remember(self::CEREMONY, new RegistrationOptions('defi', '{"challenge":"defi"}'));

        static::assertSame('defi', $store->take(self::CEREMONY)?->challenge());
        static::assertNull($store->take(self::CEREMONY));
    }

    /** Deux instances sur le même stockage (deux workers) : la seconde consomme ce que la première a gardé. */
    public function testUneCeremonieCommenceeSurUnWorkerSeTermineSurUnAutre(): void
    {
        $shared = new CacheSharedStore(new ArrayCache());
        new SharedChallengeStore($shared)->remember(self::CEREMONY, new AssertionOptions('defi', '{"c":"defi"}'));

        static::assertSame(
            'defi',
            new SharedChallengeStore($shared)
                ->take(self::CEREMONY)
                ?->challenge(),
        );
    }

    public function testUnIdentifiantDUneAutreFormeNEstJamaisCherche(): void
    {
        $challenges = new SharedChallengeStore(new CacheSharedStore(new ArrayCache()));
        $registrations = new SharedRegistrationStore(new CacheSharedStore(new ArrayCache()));

        foreach (['', 'ABC', str_repeat('g', 32), '../' . self::CEREMONY] as $invalid) {
            static::assertNull($challenges->take($invalid));
            static::assertNull($registrations->take($invalid));
        }
    }

    public function testUneEntreeAbimeeEstEcarteePlutotQueCrue(): void
    {
        $shared = new CacheSharedStore(new ArrayCache());
        $store = new SharedChallengeStore($shared);

        foreach (['pas du json', '{"challenge":42,"json":"x"}', '{"challenge":"","json":"x"}', '"chaine"'] as $raw) {
            $shared->put('challenge_' . self::CEREMONY, $raw);
            static::assertNull($store->take(self::CEREMONY));
            static::assertNull($shared->get('challenge_' . self::CEREMONY));
        }
    }

    /** Une cérémonie ne dure pas plus longtemps qu'un plafond raisonnable (cinq minutes). */
    public function testUneCeremonieVitCinqMinutesAuPlus(): void
    {
        static::assertLessThanOrEqual(300, PendingOptions::DEFAULT_TTL);
        static::assertNull(PendingOptions::decode(null));
    }
}
