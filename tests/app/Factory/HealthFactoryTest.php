<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Workspace\Factory\HealthFactory;
use WorkspaceTests\Fixture\ArrayConfig;

/**
 * La sonde de disponibilité (OPS-01, RFC-023) : bornée dans le temps (S-A10-07),
 * plus courte que le `timeoutSeconds: 3` de la sonde Kubernetes documentée.
 */
final class HealthFactoryTest extends TestCase
{
    public function testLaSondeRendSonVerdictDansSonDelai(): void
    {
        $probe = HealthFactory::readinessProbe(
            new ArrayConfig([]),
            new PDOConnectionPool(factory: static fn(): PDO => new PDO('sqlite::memory:')),
            new ArrayCache(),
            new NullMetricsRegistry(),
        );

        static::assertSame(
            HealthFactory::READINESS_DEADLINE_SECONDS,
            new ReflectionProperty(ReadinessProbe::class, 'deadlineSeconds')->getValue($probe),
        );
        static::assertLessThan(3.0, HealthFactory::READINESS_DEADLINE_SECONDS);
    }
}
