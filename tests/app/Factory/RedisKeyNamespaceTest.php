<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\TestCase;
use Waffle\Commons\Data\CircuitBreaker\RedisCircuitStateStorage;
use Waffle\Commons\Data\RateLimit\RedisLimiterStateStorage;
use Workspace\Factory\RedisKeyNamespace;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Fixture\TestRedis;

/**
 * L'espace de clés Redis de l'application (`waffle.redis.namespace`) : absent, les
 * préfixes restent ceux de la production ; défini, il les précède tous. Le bootstrap
 * des tests en impose un neuf à chaque exécution, pour qu'aucun boot de test n'écrive
 * sous les préfixes de l'application dans le Redis du `.env`.
 */
final class RedisKeyNamespaceTest extends TestCase
{
    public function testSansEspaceLePrefixeEstInchange(): void
    {
        static::assertSame(RedisLimiterStateStorage::DEFAULT_PREFIX, RedisKeyNamespace::apply(
            new ArrayConfig([]),
            RedisLimiterStateStorage::DEFAULT_PREFIX,
        ));
        static::assertSame(RedisCircuitStateStorage::DEFAULT_PREFIX, RedisKeyNamespace::apply(new ArrayConfig([
            RedisKeyNamespace::CONFIG_KEY => '',
        ]), RedisCircuitStateStorage::DEFAULT_PREFIX));
    }

    public function testUnEspacePrecedeLePrefixe(): void
    {
        static::assertSame('waffle:test:abc:waffle:ratelimit:', RedisKeyNamespace::apply(new ArrayConfig([
            RedisKeyNamespace::CONFIG_KEY => 'waffle:test:abc:',
        ]), RedisLimiterStateStorage::DEFAULT_PREFIX));
    }

    public function testLeBootstrapDesTestsImposeUnEspaceDeTestNeuf(): void
    {
        $namespace = getenv(TestRedis::NAMESPACE_ENV);

        static::assertIsString($namespace);
        static::assertMatchesRegularExpression('/^waffle:test:[0-9a-f]{12}:$/', $namespace);
    }
}
