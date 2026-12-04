<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Waffle\Commons\Utils\Security\KeyMaterial;
use Workspace\Factory\MetricsFactory;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Queue\JournalEspion;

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
        $token = bin2hex(random_bytes(32));
        $config = new ArrayConfig([self::KEY . 'token' => $token, self::KEY . 'allowed_ips' => ['10.0.0.5', 42]]);

        static::assertSame(['10.0.0.5'], MetricsFactory::allowedIps($config));
        static::assertSame(200, self::scrape($config, '10.0.0.5')->getStatusCode());
        static::assertSame(200, self::scrape($config, '203.0.113.9', 'Bearer ' . $token)->getStatusCode());
        static::assertSame(404, self::scrape($config, '203.0.113.9')->getStatusCode());
    }

    /**
     * Des jetons que la règle de la bibliothèque refuse (S-A04-07, {@see KeyMaterial::isStrong()}) :
     * trop courts, ou longs mais sans assez de matière de clé.
     *
     * @return iterable<string, array{string}>
     */
    public static function weakTokens(): iterable
    {
        yield 'trop court' => ['trop-court'];
        yield '32 caractères hexadécimaux (16 octets)' => [bin2hex(random_bytes(16))];
        yield 'un seul octet répété' => [str_repeat('m', 64)];
        yield 'le marqueur ChangeMe' => [bin2hex(
            substr(hash('sha256', 'bruit', true), 0, 12) . 'ChangeMe' . substr(hash('sha256', 'bruit', true), 12, 12),
        )];
    }

    /** En production, un jeton refusé par la règle arrête le démarrage : le message le nomme, sans la valeur. */
    #[DataProvider('weakTokens')]
    public function testEnProductionUnJetonFaibleRefuseLeDemarrage(string $weak): void
    {
        try {
            MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => $weak]), Constant::ENV_PROD);
            static::fail('Un jeton faible aurait dû refuser le démarrage.');
        } catch (RuntimeException $exception) {
            static::assertStringContainsString(
                'METRICS_TOKEN est trop faible pour la production',
                $exception->getMessage(),
            );
            static::assertStringContainsString('octets de matière de clé', $exception->getMessage());
            static::assertStringNotContainsString($weak, $exception->getMessage());
        }
    }

    /** Le kernel construit /waffle-metrics et /readyz en production : tous deux refusent le jeton faible. */
    #[DataProvider('weakTokens')]
    public function testEnProductionLesDeuxEndpointsRefusentUnJetonFaible(string $weak): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^METRICS_TOKEN est trop faible/');

        self::scrape(new ArrayConfig([self::KEY . 'token' => $weak]), '127.0.0.1');
    }

    /** La règle d'accès partagée par /waffle-metrics et /readyz : le jeton jugé, les adresses gardées. */
    public function testLaRegleDAccesPorteLeJetonEtLesAdresses(): void
    {
        $strong = bin2hex(random_bytes(32));

        $access = MetricsFactory::access(new ArrayConfig([
            self::KEY . 'token' => $strong,
            self::KEY . 'allowed_ips' => ['10.0.0.5'],
        ]));

        static::assertSame($strong, $access->token);
        static::assertSame(['10.0.0.5'], $access->allowedIps);
        static::assertStringNotContainsString($strong, print_r($access, return: true));
        static::assertSame(
            ['jetonRenseigne' => false, 'allowedIps' => []],
            MetricsFactory::access(new ArrayConfig([]))->__debugInfo(),
        );
    }

    /**
     * En dev et en test, un jeton faible est ignoré avec un avertissement en français :
     * il n'ouvre rien, l'endpoint reste fermé à qui le présente.
     */
    #[DataProvider('weakTokens')]
    public function testHorsProductionUnJetonFaibleEstIgnoreEtAnnonce(string $weak): void
    {
        foreach ([Constant::ENV_DEV, Constant::ENV_TEST] as $env) {
            $journal = new JournalEspion();
            $config = new ArrayConfig([self::KEY . 'token' => $weak]);

            static::assertNull(MetricsFactory::token($config, $env, $journal), $env);
            static::assertCount(1, $journal->entries, $env);
            $entry = $journal->entries[0] ?? null;
            static::assertNotNull($entry);
            static::assertSame('warning', $entry[0]);
            static::assertStringContainsString('METRICS_TOKEN est ignoré hors production', $entry[1]);
            static::assertStringContainsString('aucun accès par jeton', $entry[1]);
            static::assertStringNotContainsString($weak, $entry[1]);

            $response = self::scrape($config, '203.0.113.9', 'Bearer ' . $weak, $env, new JournalEspion());
            static::assertSame(404, $response->getStatusCode(), $env);
        }
    }

    /** Un jeton qui suit la règle est gardé tel quel, en production comme ailleurs, sans avertissement. */
    public function testUnJetonFortEstGardePartout(): void
    {
        $strong = bin2hex(random_bytes(32));
        $journal = new JournalEspion();
        $config = new ArrayConfig([self::KEY . 'token' => $strong]);

        static::assertSame($strong, MetricsFactory::token($config, Constant::ENV_PROD, $journal));
        static::assertSame($strong, MetricsFactory::token($config, Constant::ENV_DEV, $journal));
        static::assertSame([], $journal->entries);
    }

    /** Un jeton absent garde son sens : aucun accès par jeton, ni refus ni avertissement. */
    public function testUnJetonAbsentNeRefusePasLaProduction(): void
    {
        $journal = new JournalEspion();

        static::assertNull(MetricsFactory::token(new ArrayConfig([]), Constant::ENV_PROD, $journal));
        static::assertNull(MetricsFactory::token(
            new ArrayConfig([self::KEY . 'token' => '']),
            Constant::ENV_DEV,
            $journal,
        ));
        static::assertSame([], $journal->entries);
    }

    /** Le rapport détaillé de /readyz suit la même règle : rien par défaut. */
    public function testLeRapportDeReadyzSuitLaMemeRegle(): void
    {
        $probes = MetricsFactory::probes(
            MetricsFactory::access(new ArrayConfig([])),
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
        string $env = Constant::ENV_PROD,
        ?LoggerInterface $logger = null,
    ): ResponseInterface {
        $middleware = MetricsFactory::middleware(
            MetricsFactory::access($config, $env, $logger),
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
