<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use PHPUnit\Framework\TestCase;
use Workspace\WebAuthn\SharedStoreInterface;

/**
 * Le contrat de {@see SharedStoreInterface}, joué sur chaque implémentation.
 */
abstract class SharedStoreContractTestCase extends TestCase
{
    abstract protected function store(): SharedStoreInterface;

    public function testUneValeurSeRelitJusquALaConsommationPuisUneSeuleFois(): void
    {
        $store = $this->store();
        $store->put('cle_a', 'valeur', 60);

        static::assertSame('valeur', $store->get('cle_a'));
        static::assertSame('valeur', $store->take('cle_a'));
        static::assertNull($store->take('cle_a'));
        static::assertNull($store->get('cle_a'));
    }

    public function testUneCleExistanteNEstJamaisEcraseeParPutIfAbsent(): void
    {
        $store = $this->store();

        static::assertTrue($store->putIfAbsent('cle_b', 'premier'));
        static::assertFalse($store->putIfAbsent('cle_b', 'second', 60));
        static::assertSame('premier', $store->get('cle_b'));
    }

    public function testLaComparaisonNeRemplaceQueLaValeurAttendue(): void
    {
        $store = $this->store();
        $store->put('cle_c', 'v1');

        static::assertFalse($store->compareAndSwap('cle_c', 'autre', 'v2'));
        static::assertTrue($store->compareAndSwap('cle_c', 'v1', 'v2'));
        static::assertFalse($store->compareAndSwap('cle_c', 'v1', 'v3'));
        static::assertFalse($store->compareAndSwap('cle_absente', 'v1', 'v2'));
        static::assertSame('v2', $store->get('cle_c'));
    }
}
