<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;
use Waffle\Commons\Security\Middleware\AnonymousSessionMiddleware;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Telemetry\Middleware\TracingMiddleware;
use Workspace\Factory\AppKernelFactory;
use Workspace\Kernel;
use Workspace\Middleware\OnlyOnPathsMiddleware;

/**
 * L'ordre de la pile telle que l'AppKernelFactory l'assemble (config/app.yaml, en
 * dev) : les pools Redis des limiteurs sont paresseux, le boot n'ouvre aucune
 * connexion.
 */
final class KernelWiringTest extends TestCase
{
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

    /** S-A06-01 : le limiteur pré-authentification compte avant que le pont ne lève. */
    public function testLeLimiteurPreAuthentificationPrecedeLAuthentification(): void
    {
        $stack = self::stack();
        $session = self::indexOf($stack, AnonymousSessionMiddleware::class);
        $authentication = self::indexOf($stack, AuthenticationMiddleware::class);
        $limiters = self::indexesOf($stack, RateLimitMiddleware::class);

        static::assertCount(2, $limiters);
        static::assertGreaterThan($session, $limiters[0]);
        static::assertLessThan($authentication, $limiters[0]);
        static::assertGreaterThan($authentication, $limiters[1]);
    }

    /** S-A02-09 : le seau de /readyz est juste devant les sondes. */
    public function testLeSeauDeReadyzEstJusteDevantLesSondes(): void
    {
        $stack = self::stack();

        static::assertSame(
            self::indexOf($stack, OnlyOnPathsMiddleware::class) + 1,
            self::indexOf($stack, ProbeMiddleware::class),
        );
    }

    /** Les réponses d'erreur (400 d'hôte, 401, 404, 429, 500…) portent aussi les en-têtes de sécurité. */
    public function testLesEnTetesDeSecuriteEnveloppentLeGestionnaireDErreurs(): void
    {
        $stack = self::stack();

        static::assertSame(0, self::indexOf($stack, SecureHeadersMiddleware::class));
        static::assertSame(1, self::indexOf($stack, ErrorHandlerMiddleware::class));
        static::assertCount(1, self::indexesOf($stack, SecureHeadersMiddleware::class));
    }

    /**
     * Le traçage compte le statut que reçoit le client : le même gestionnaire d'erreurs le suit immédiatement,
     * sans quoi une exception rendue en 4xx serait comptée 500 dans waffle_http_requests_total.
     */
    public function testLeGestionnaireDErreursSuitImmediatementLeTracage(): void
    {
        $stack = self::stack();
        $outer = self::indexOf($stack, ErrorHandlerMiddleware::class);
        $inner = self::indexOf($stack, TracingMiddleware::class) + 1;

        static::assertSame([$outer, $inner], self::indexesOf($stack, ErrorHandlerMiddleware::class));
        static::assertSame($stack[$outer], $stack[$inner]);
    }

    /** S-A02-08 : `waffle.security.cookie.secure` force l'attribut Secure du cookie de session. */
    public function testLeCookieDeSessionEstForceSecureParLaConfiguration(): void
    {
        $stack = self::stack();
        $session = $stack[self::indexOf($stack, AnonymousSessionMiddleware::class)];

        static::assertTrue(new \ReflectionProperty(AnonymousSessionMiddleware::class, 'forceSecureCookie')->getValue(
            $session,
        ));
    }

    /** S-A02-03 : hors dev et test, une liste d'hôtes de confiance vide refuse le démarrage. */
    public function testHorsDeveloppementUneListeDHotesVideRefuseLeDemarrage(): void
    {
        $this->expectException(InvalidTrustedHostsException::class);

        AppKernelFactory::trustedHostMiddleware([], 'staging');
    }

    public function testEnDeveloppementUneListeDHotesVideEstAdmise(): void
    {
        static::assertInstanceOf(TrustedHostMiddleware::class, AppKernelFactory::trustedHostMiddleware(
            [],
            Constant::ENV_DEV,
        ));
        static::assertInstanceOf(TrustedHostMiddleware::class, AppKernelFactory::trustedHostMiddleware(
            ['localhost'],
            Constant::ENV_PROD,
        ));
    }

    /** @return list<MiddlewareInterface> */
    private static function stack(string $env = 'dev'): array
    {
        $kernel = AppKernelFactory::create(env: $env, debug: false);
        static::assertInstanceOf(Kernel::class, $kernel);

        return array_values($kernel->middlewareStack->getMiddlewares());
    }

    /**
     * @param list<MiddlewareInterface> $stack
     * @param class-string $class
     */
    private static function indexOf(array $stack, string $class): int
    {
        $indexes = self::indexesOf($stack, $class);
        if ($indexes === []) {
            throw new RuntimeException($class . ' manque dans la pile.');
        }

        return $indexes[0];
    }

    /**
     * @param list<MiddlewareInterface> $stack
     * @param class-string $class
     *
     * @return list<int>
     */
    private static function indexesOf(array $stack, string $class): array
    {
        return array_keys(array_filter(
            $stack,
            static fn(MiddlewareInterface $middleware): bool => $middleware instanceof $class,
        ));
    }
}
