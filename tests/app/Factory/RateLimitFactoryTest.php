<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Security\RateLimit\RateLimiter;
use Workspace\Factory\RateLimitFactory;
use Workspace\Factory\RedisKeyNamespace;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Fixture\TestRedis;
use WorkspaceTests\Queue\JournalEspion;

/**
 * La limitation de débit du workspace (NET-01) : aucun middleware quand elle est
 * coupée ; construite, elle compte dans un seau partagé sur le Redis de sa propre clé
 * `redis_dsn` (REDIS_DSN, sinon le `.env`), et une panne de ce Redis est comptée dans
 * le registre de métriques.
 *
 * Les seaux vivent sous un espace de clés de test neuf (`waffle:test:<aléa>:`), purgé
 * après chaque test : jamais sous le préfixe `waffle:ratelimit:` de l'application.
 */
final class RateLimitFactoryTest extends TestCase
{
    private const string KEY = 'waffle.security.rate_limit.';

    private ?string $namespace = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->namespace !== null) {
            TestRedis::purge($this->namespace);
        }
    }

    public function testRienNEstConstruitQuandLeLimiteurEstCoupe(): void
    {
        static::assertNull(RateLimitFactory::middleware(
            new ArrayConfig([self::KEY . 'enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
    }

    public function testLeSeauPartageSeVideSurLeRedisDeSaCleEtRepond429(): void
    {
        // Sans sa clé `redis_dsn`, le limiteur viserait 127.0.0.1:6379, où rien
        // n'écoute dans le conteneur : il laisserait tout passer (mode open).
        $dsn = TestRedis::liveDsnOrSkip();
        $this->namespace = TestRedis::freshNamespace();
        $limiter = self::limiter(new ArrayConfig([
            self::KEY . 'enabled' => true,
            self::KEY . 'redis_dsn' => $dsn,
            self::KEY . 'capacity' => 2,
            RedisKeyNamespace::CONFIG_KEY => $this->namespace,
        ]));
        $client = self::documentationIp();

        $premier = $limiter->process(self::request($client), self::handler());
        $second = $limiter->process(self::request($client), self::handler());
        $refus = $limiter->process(self::request($client), self::handler());

        static::assertSame(200, $premier->getStatusCode());
        static::assertSame('2', $premier->getHeaderLine('RateLimit-Limit'));
        static::assertSame('0', $second->getHeaderLine('RateLimit-Remaining'));
        static::assertSame(429, $refus->getStatusCode());
        static::assertGreaterThanOrEqual(1, (int) $refus->getHeaderLine('Retry-After'));
        // Le seau est écrit sous l'espace de test, préfixe de l'application compris après lui.
        foreach (TestRedis::keys($this->namespace) as $cle) {
            static::assertStringStartsWith($this->namespace . 'waffle:ratelimit:', $cle);
        }
        static::assertNotSame([], TestRedis::keys($this->namespace));
    }

    public function testUnePanneDuStockageEstCompteeDansLeRegistreDeMetriques(): void
    {
        $metrics = $this->createMock(MetricsRegistryInterface::class);
        $metrics->expects($this->once())->method('increment')->with(RateLimiter::STORAGE_ERRORS_METRIC, 1.0, [
            'mode' => 'open',
        ]);
        $limiter = RateLimitFactory::middleware(
            new ArrayConfig([self::KEY . 'enabled' => true, self::KEY . 'redis_dsn' => 'redis://127.0.0.1:1']),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
            $metrics,
        );
        static::assertInstanceOf(RateLimitMiddleware::class, $limiter);

        static::assertSame(
            200,
            $limiter->process(self::request(self::documentationIp()), self::handler())->getStatusCode(),
        );
    }

    /** S-A06-02 : la longueur du préfixe IPv6 compté vient de `ipv6_prefix_length`. */
    public function testLaLongueurDuPrefixeIpv6VientDeLaConfiguration(): void
    {
        $network = self::documentationNetwork();
        $parAdresse = self::limiter($this->liveConfig([
            self::KEY . 'capacity' => 1,
            self::KEY . 'ipv6_prefix_length' => 128,
        ]));

        static::assertSame(
            200,
            $parAdresse->process(self::request($network . '::1'), self::handler())->getStatusCode(),
        );
        static::assertSame(
            200,
            $parAdresse->process(self::request($network . '::2'), self::handler())->getStatusCode(),
        );
    }

    public function testParDefautUnReseauIpv6De64PartageUnSeul(): void
    {
        $network = self::documentationNetwork();
        $limiter = self::limiter($this->liveConfig([self::KEY . 'capacity' => 1]));

        static::assertSame(200, $limiter->process(self::request($network . '::1'), self::handler())->getStatusCode());
        static::assertSame(429, $limiter->process(self::request($network . '::2'), self::handler())->getStatusCode());
    }

    /** Un refus laisse une trace : journalisé et compté (S-A09-03 est opt-in). */
    public function testUnRefusEstJournaliseEtCompte(): void
    {
        $journal = new JournalEspion();
        $metrics = $this->createMock(MetricsRegistryInterface::class);
        $metrics->expects($this->once())->method('increment')->with(RateLimitMiddleware::DENIALS_METRIC, 1.0, [
            'mode' => RateLimitMiddleware::DENIAL_MODE_LIMIT,
        ]);
        $limiter = RateLimitFactory::middleware(
            $this->liveConfig([self::KEY . 'capacity' => 1]),
            new SecurityContext(),
            new ResponseFactory(),
            $journal,
            $metrics,
        );
        static::assertInstanceOf(RateLimitMiddleware::class, $limiter);
        $client = self::documentationIp();

        $limiter->process(self::request($client), self::handler());
        static::assertSame(429, $limiter->process(self::request($client), self::handler())->getStatusCode());
        static::assertSame(['warning'], array_column($journal->entries, 0));
    }

    /**
     * S-A02-09 : un seau propre à /readyz, compté par IP, monté devant les sondes
     * (RFC-023 interdit d'en cacher le résultat). Les autres chemins n'y comptent pas.
     */
    public function testLeSeauDeLaSondeNeLimiteQueReadyz(): void
    {
        $limiter = RateLimitFactory::probes(
            $this->liveConfig([self::KEY . 'probes.capacity' => 1]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        );
        static::assertNotNull($limiter);
        $client = self::documentationIp();
        $readyz = static fn(): ServerRequestInterface => new ServerRequestFactory()->createServerRequest(
            'GET',
            'https://localhost/readyz',
            ['REMOTE_ADDR' => $client],
        );

        static::assertSame(200, $limiter->process($readyz(), self::handler())->getStatusCode());
        static::assertSame(429, $limiter->process($readyz(), self::handler())->getStatusCode());
        static::assertSame(200, $limiter->process(self::request($client), self::handler())->getStatusCode());
        $namespace = $this->namespace;
        static::assertIsString($namespace);
        $cles = TestRedis::keys($namespace);
        static::assertNotSame([], $cles);
        foreach ($cles as $cle) {
            static::assertStringStartsWith($namespace . RateLimitFactory::PROBE_PREFIX, $cle);
        }
    }

    /** Une panne de Redis ne fait jamais tomber les sondes, même en mode « closed ». */
    public function testLeSeauDeLaSondeLaisseToujoursPasserSurUnePanne(): void
    {
        $limiter = RateLimitFactory::probes(
            new ArrayConfig([
                self::KEY . 'enabled' => true,
                self::KEY . 'redis_dsn' => 'redis://127.0.0.1:1',
                self::KEY . 'on_storage_failure' => 'closed',
            ]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        );
        static::assertNotNull($limiter);

        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/readyz', [
            'REMOTE_ADDR' => self::documentationIp(),
        ]);
        static::assertSame(200, $limiter->process($request, self::handler())->getStatusCode());
    }

    public function testAucunSeauDeSondeQuandLeLimiteurOuCeSeauEstCoupe(): void
    {
        static::assertNull(RateLimitFactory::probes(
            new ArrayConfig([self::KEY . 'enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
        static::assertNull(RateLimitFactory::probes(
            new ArrayConfig([self::KEY . 'enabled' => true, self::KEY . 'probes.enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
    }

    /**
     * Le limiteur actif sur le Redis vivant, sous un espace de clés de test neuf.
     *
     * @param array<string, int|string|bool|list<int|string>> $values
     */
    private function liveConfig(array $values): ArrayConfig
    {
        $dsn = TestRedis::liveDsnOrSkip();
        $this->namespace = TestRedis::freshNamespace();

        return new ArrayConfig([
            self::KEY . 'enabled' => true,
            self::KEY . 'redis_dsn' => $dsn,
            RedisKeyNamespace::CONFIG_KEY => $this->namespace,
            ...$values,
        ]);
    }

    /** Un réseau /64 de documentation (RFC 3849) neuf. */
    private static function documentationNetwork(): string
    {
        return sprintf('2001:db8:%x:%x', random_int(0, 0xffff), random_int(0, 0xffff));
    }

    private static function limiter(ArrayConfig $config): RateLimitMiddleware
    {
        $limiter = RateLimitFactory::middleware(
            $config,
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        );
        static::assertInstanceOf(RateLimitMiddleware::class, $limiter);

        return $limiter;
    }

    /**
     * Une IPv6 de documentation (RFC 3849) neuve, dans son propre /64 : le limiteur
     * compte une IPv6 par son préfixe, son seau n'a donc pas d'histoire.
     */
    private static function documentationIp(): string
    {
        return self::documentationNetwork() . '::1';
    }

    private static function request(string $remoteAddress): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/', [
            'REMOTE_ADDR' => $remoteAddress,
        ]);
    }

    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(200);
            }
        };
    }
}
