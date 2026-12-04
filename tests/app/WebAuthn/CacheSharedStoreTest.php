<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\SharedStoreInterface;

/**
 * Le stockage partagé sur le cache PSR-16 : une valeur dont l'effacement échoue
 * n'est jamais rendue (usage unique, S-W1-03).
 */
final class CacheSharedStoreTest extends SharedStoreContractTestCase
{
    #[\Override]
    protected function store(): SharedStoreInterface
    {
        return new CacheSharedStore(new ArrayCache());
    }

    public function testUneValeurDontLEffacementAEchoueEstRefusee(): void
    {
        $cache = static::createStub(CacheInterface::class);
        $cache->method('get')->willReturn('defi');
        $cache->method('delete')->willReturn(false);

        static::assertNull(new CacheSharedStore($cache)->take('cle'));
    }

    public function testUneEntreeQuiNEstPasUneChaineNEstPasUneValeur(): void
    {
        $cache = new ArrayCache();
        $cache->set(CacheSharedStore::KEY_PREFIX . 'cle', ['pas' => 'une chaîne']);

        static::assertNull(new CacheSharedStore($cache)->get('cle'));
        static::assertNull(new CacheSharedStore($cache)->take('cle'));
        static::assertFalse($cache->has(CacheSharedStore::KEY_PREFIX . 'cle'));
    }
}
