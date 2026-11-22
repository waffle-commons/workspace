<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Waffle\Abstract\AbstractKernel;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Authenticator\JwtAuthenticator;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationExceptionInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Testing\Clock\FrozenClock;
use Waffle\Commons\Testing\RateLimit\InMemoryLimiterStateStorage;
use Workspace\Factory\AppKernelFactory;
use Workspace\Factory\RateLimitFactory;
use WorkspaceTests\Fixture\ArrayConfig;

/**
 * Le limiteur pré-authentification (S-A06-01) : monté devant le pont
 * d'authentification, il compte chaque tentative par IP cliente, y compris celles
 * dont l'identifiant est refusé (le pont lève avant le limiteur post-authentification).
 *
 * Aucun seau n'est écrit dans le Redis partagé : les seaux de ces tests vivent en
 * mémoire, et le seul limiteur adossé à Redis vise un port où rien n'écoute.
 */
final class PreAuthenticationRateLimitTest extends TestCase
{
    private const string KEY = 'waffle.security.rate_limit.';

    public static function setUpBeforeClass(): void
    {
        // Constantes de boot normalement définies par public/index.php.
        if (!defined('APP_ROOT')) {
            define('APP_ROOT', dirname(__DIR__, 3));
        }
        if (!defined('APP_CONFIG')) {
            define('APP_CONFIG', 'config');
        }
    }

    public function testRienNEstConstruitQuandLeLimiteurOuSonSeauPreAuthEstCoupe(): void
    {
        static::assertNull(RateLimitFactory::preAuthentication(
            new ArrayConfig([self::KEY . 'enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
        static::assertNull(RateLimitFactory::preAuthenticationOn(
            new InMemoryLimiterStateStorage(new FrozenClock('2026-11-22T12:00:00+00:00')),
            new ArrayConfig([self::KEY . 'enabled' => true, self::KEY . 'pre_auth.enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
    }

    public function testDesIdentifiantsRefusesRepetesAtteignent429AvantLAuthentification(): void
    {
        $context = new SecurityContext();
        $limiter = RateLimitFactory::preAuthenticationOn(
            new InMemoryLimiterStateStorage(new FrozenClock('2026-11-22T12:00:00+00:00')),
            new ArrayConfig([self::KEY . 'enabled' => true, self::KEY . 'pre_auth.capacity' => 2]),
            $context,
            new ResponseFactory(),
            new NullLogger(),
        );
        static::assertInstanceOf(RateLimitMiddleware::class, $limiter);

        $authentication = new class(self::authentication($context)) implements RequestHandlerInterface {
            public int $calls = 0;

            public function __construct(
                private readonly AuthenticationMiddleware $middleware,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return $this->middleware->process($request, new class implements RequestHandlerInterface {
                    #[\Override]
                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return new ResponseFactory()->createResponse(200);
                    }
                });
            }
        };
        $request = new ServerRequestFactory()
            ->createServerRequest('GET', 'https://localhost/', ['REMOTE_ADDR' => '2001:db8::1'])
            ->withHeader('Authorization', 'Bearer pas.un.jeton');

        $refus = 0;
        for ($tentative = 0; $tentative < 2; $tentative++) {
            try {
                $limiter->process($request, $authentication);
            } catch (AuthenticationExceptionInterface) {
                $refus++;
            }
        }

        static::assertSame(2, $refus);
        static::assertSame(429, $limiter->process($request, $authentication)->getStatusCode());
        // La troisième tentative n'atteint jamais le pont d'authentification.
        static::assertSame(2, $authentication->calls);
    }

    public function testLeSeauPreAuthReprendLaCapaciteDuSeauPrincipalEtSonRedis(): void
    {
        // Redis injoignable (port 1) : le mode open laisse passer, sans rien écrire.
        $limiter = RateLimitFactory::preAuthentication(
            new ArrayConfig([
                self::KEY . 'enabled' => true,
                self::KEY . 'redis_dsn' => 'redis://127.0.0.1:1',
                self::KEY . 'capacity' => 7,
            ]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        );
        static::assertInstanceOf(RateLimitMiddleware::class, $limiter);

        $reponse = $limiter->process(
            new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/', [
                'REMOTE_ADDR' => '2001:db8::2',
            ]),
            new class implements RequestHandlerInterface {
                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new ResponseFactory()->createResponse(200);
                }
            },
        );

        static::assertSame(200, $reponse->getStatusCode());
    }

    public function testLePipelineMonteLeLimiteurPreAuthDevantLAuthentification(): void
    {
        $kernel = AppKernelFactory::create(env: 'dev');
        static::assertInstanceOf(AbstractKernel::class, $kernel);

        $ordre = array_map(
            static fn(object $middleware): string => $middleware::class,
            $kernel->middlewareStack->getMiddlewares(),
        );
        $authentification = array_search(AuthenticationMiddleware::class, $ordre, true);
        $limiteurs = array_keys($ordre, RateLimitMiddleware::class, true);

        static::assertIsInt($authentification);
        static::assertCount(2, $limiteurs);
        static::assertLessThan($authentification, $limiteurs[0]);
        static::assertGreaterThan($authentification, $limiteurs[1]);
    }

    private static function authentication(SecurityContext $context): AuthenticationMiddleware
    {
        return new AuthenticationMiddleware(new AuthenticationBridge($context, [
            new JwtAuthenticator(new JwtValidator(
                config: new JwtConfig(algorithms: ['HS256'], issuer: 'https://test.local', audience: 'test'),
                keys: new StaticKeyResolver(['HS256' => bin2hex(random_bytes(32))]),
            )),
        ]), new NullLogger());
    }
}
