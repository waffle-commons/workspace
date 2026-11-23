<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use Workspace\Factory\RedisPoolFactory;
use Workspace\WebAuthn\RedisSharedStore;
use Workspace\WebAuthn\SharedStoreInterface;
use WorkspaceTests\Fixture\TestRedis;

/**
 * Le stockage partagé sur Redis (GETDEL, SET NX, script de comparaison), sous un
 * espace de clés `waffle:test:<aléa>:` propre au test et purgé ensuite : jamais les
 * clés de l'application.
 */
final class RedisSharedStoreTest extends SharedStoreContractTestCase
{
    private ?string $namespace = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->namespace !== null) {
            TestRedis::purge($this->namespace);
            $this->namespace = null;
        }

        parent::tearDown();
    }

    #[\Override]
    protected function store(): SharedStoreInterface
    {
        $dsn = TestRedis::liveDsnOrSkip();
        $this->namespace ??= TestRedis::freshNamespace();

        return new RedisSharedStore(RedisPoolFactory::create($dsn), $this->namespace);
    }

    public function testChaqueCleVitSousLePrefixe(): void
    {
        $store = $this->store();
        $namespace = $this->namespace;
        static::assertIsString($namespace);

        $store->put('defi', 'x', 60);
        $store->putIfAbsent('passkey', 'y');

        $keys = TestRedis::keys($namespace);
        sort($keys);
        static::assertSame([$namespace . 'defi', $namespace . 'passkey'], $keys);
    }

    /** Deux workers sur un même Redis : la valeur n'est consommée qu'une fois. */
    public function testDeuxMagasinsSurUnMemeRedisNeConsommentUneValeurQuUneFois(): void
    {
        $first = $this->store();
        $second = $this->store();
        $first->put('defi', 'valeur', 60);

        static::assertSame('valeur', $second->take('defi'));
        static::assertNull($first->take('defi'));
    }
}
