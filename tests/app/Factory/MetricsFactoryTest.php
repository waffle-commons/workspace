<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Workspace\Factory\MetricsFactory;
use WorkspaceTests\Fixture\ArrayConfig;

/**
 * L'accès à /waffle-metrics et au rapport de /readyz (S-A01-08) : piloté par
 * `waffle.telemetry.metrics.*`, sans adresse par défaut. Sans jeton ni adresse
 * configurés, l'endpoint répond 404 à tous, boucle locale comprise.
 */
final class MetricsFactoryTest extends TestCase
{
    private const string KEY = 'waffle.telemetry.metrics.';

    public function testSansConfigurationPersonneNeLitLesMetriquesPasMemeLaBoucleLocale(): void
    {
        $config = new ArrayConfig([]);

        static::assertNull(MetricsFactory::token($config));
        static::assertSame([], MetricsFactory::allowedIps($config));
        static::assertSame(404, self::scrape($config, '127.0.0.1')->getStatusCode());
    }

    public function testUnJetonVideVautAbsent(): void
    {
        static::assertNull(MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => ''])));
    }

    public function testLeJetonEtLesAdressesConfiguresOuvrentLEndpoint(): void
    {
        $token = bin2hex(random_bytes(16));
        $config = new ArrayConfig([self::KEY . 'token' => $token, self::KEY . 'allowed_ips' => ['10.0.0.5', 42]]);

        static::assertSame(['10.0.0.5'], MetricsFactory::allowedIps($config));
        static::assertSame(200, self::scrape($config, '10.0.0.5')->getStatusCode());
        static::assertSame(200, self::scrape($config, '203.0.113.9', 'Bearer ' . $token)->getStatusCode());
        static::assertSame(404, self::scrape($config, '203.0.113.9')->getStatusCode());
    }

    public function testUnJetonDeMoinsDe32OctetsRefuseLeDemarrage(): void
    {
        $this->expectException(InvalidMetricsTokenException::class);

        self::scrape(new ArrayConfig([self::KEY . 'token' => 'trop-court']), '127.0.0.1');
    }

    /** Le rapport détaillé de /readyz suit la même règle : rien par défaut. */
    public function testLeRapportDeReadyzSuitLaMemeRegle(): void
    {
        $probes = MetricsFactory::probes(
            new ArrayConfig([]),
            new ReadinessProbe(),
            new ResponseFactory(),
            new StreamFactory(),
        );
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/readyz', [
            'REMOTE_ADDR' => '127.0.0.1',
        ]);

        $body = (string) $probes->process($request, self::handler())->getBody();

        static::assertStringNotContainsString('checks', $body);
    }

    /** Le magasin APCu est lui-même un collecteur : son compteur de séries perdues est exporté. */
    public function testLeMagasinApcuEstExporteCommeCollecteur(): void
    {
        $store = new ApcuMetricStore();
        $registry = new MetricsRegistry($store);

        $collectors = MetricsFactory::collectors($registry, $store);

        static::assertContains($store, $collectors);
        static::assertContains($registry, $collectors);
        foreach (MetricsFactory::collectors(new NullMetricsRegistry(), null) as $collector) {
            static::assertNotInstanceOf(ApcuMetricStore::class, $collector);
        }
    }

    public function testLeRegistreRetombeSurLeNoOpSansMagasin(): void
    {
        static::assertInstanceOf(NullMetricsRegistry::class, MetricsFactory::registry(null));
        static::assertInstanceOf(MetricsRegistry::class, MetricsFactory::registry(new ApcuMetricStore()));
    }

    private static function scrape(
        ArrayConfig $config,
        string $remoteAddress,
        ?string $authorization = null,
    ): ResponseInterface {
        $middleware = MetricsFactory::middleware(
            $config,
            new NullMetricsRegistry(),
            null,
            new ResponseFactory(),
            new StreamFactory(),
        );
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/waffle-metrics', [
            'REMOTE_ADDR' => $remoteAddress,
        ]);
        if ($authorization !== null) {
            $request = $request->withHeader('Authorization', $authorization);
        }

        return $middleware->process($request, self::handler());
    }

    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(418);
            }
        };
    }
}
