<?php

declare(strict_types=1);

namespace WorkspaceTests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\Auth\AuthenticationBridgeInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Workspace\Controller\AuthDemoController;
use Workspace\Factory\AppKernelFactory;
use Workspace\Factory\AuthKeys;
use WorkspaceTests\Fixture\ArrayConfig;

use function define;
use function defined;
use function dirname;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * L'émetteur de jetons de démonstration (`POST /auth/demo-token`) signe avec la clé
 * JWT que vérifie le kernel : joignable hors développement, il serait une fabrique de
 * jetons anonyme. Hors `dev` et `test`, il répond donc comme une route inconnue
 * (RouteNotFoundException, 404), jamais 403 : rien ne révèle qu'un émetteur est déployé.
 */
final class AuthDemoControllerTest extends TestCase
{
    /** Les secrets du pont que le test vide, pour que la clé soit tirée au hasard au démarrage. */
    private const array AUTH_SECRETS = [
        'WAFFLE_AUTH_SECRET',
        'WAFFLE_AUTH_ASSERTION_SECRET',
        'WAFFLE_AUTH_JWT_SECRET',
        'WAFFLE_AUTH_OAUTH_SECRET',
    ];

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

    #[\Override]
    protected function tearDown(): void
    {
        foreach (self::AUTH_SECRETS as $variable) {
            putenv($variable);
        }

        parent::tearDown();
    }

    private function controller(): AuthDemoController
    {
        $controller = new AuthDemoController();
        $controller->setResponseFactory(new ResponseFactory());

        return $controller;
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function nonDevelopmentEnvironments(): iterable
    {
        yield 'prod' => [Constant::ENV_PROD];
        yield 'staging' => ['staging'];
        yield 'une autre casse' => ['DEV'];
        yield 'environnement absent' => [null];
    }

    #[Test]
    #[DataProvider('nonDevelopmentEnvironments')]
    public function outside_development_the_demo_token_endpoint_answers_as_an_unknown_route(?string $env): void
    {
        $values = ['waffle.auth.secret' => bin2hex(random_bytes(32))];
        if ($env !== null) {
            $values['waffle.env'] = $env;
        }

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('No route found for "POST /auth/demo-token".');

        $this->controller()->demoToken(new ArrayConfig($values), self::keys(bin2hex(random_bytes(32))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function developmentEnvironments(): iterable
    {
        yield 'dev' => [Constant::ENV_DEV];
        yield 'test' => [Constant::ENV_TEST];
    }

    #[Test]
    #[DataProvider('developmentEnvironments')]
    public function in_development_the_demo_token_is_still_minted(string $env): void
    {
        $response = $this->controller()->demoToken(new ArrayConfig([
            'waffle.env' => $env,
            'waffle.auth.secret' => bin2hex(random_bytes(32)),
        ]), self::keys(bin2hex(random_bytes(32))));

        self::assertSame(200, $response->getStatusCode());

        /** @var array{token: string, type: string, expires_in: int} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Bearer', $payload['type']);
        self::assertSame(300, $payload['expires_in']);
        self::assertSame(2, substr_count($payload['token'], '.'));
    }

    /**
     * S-A04-03 : en dev sans WAFFLE_AUTH_SECRET, la racine du pont est tirée au hasard
     * une fois, au démarrage du kernel. Le contrôleur reçoit ces clés-là par injection :
     * deux requêtes signent avec la même clé, et chaque jeton passe le pont du kernel.
     * Avant, chaque requête tirait sa propre racine : le jeton n'était jamais valable.
     */
    #[Test]
    public function in_dev_without_a_secret_the_demo_token_validates_against_the_kernel(): void
    {
        // Vide l'emporte sur le `.env` (l'environnement du processus gagne) et vaut absent.
        foreach (self::AUTH_SECRETS as $variable) {
            putenv($variable . '=');
        }
        $kernel = AppKernelFactory::create(env: Constant::ENV_DEV, debug: true);

        $keys = $kernel->container->get(AuthKeys::class);
        self::assertInstanceOf(AuthKeys::class, $keys);
        $resolver = $kernel->container->get(ArgumentResolverInterface::class);
        self::assertInstanceOf(ArgumentResolverInterface::class, $resolver);
        $request = new ServerRequestFactory()->createServerRequest('POST', 'https://localhost/auth/demo-token');
        self::assertContains($keys, $resolver->resolve($this->controller(), 'demoToken', $request, []));

        $kernelConfig = $kernel->container->get(ConfigInterface::class);
        self::assertInstanceOf(ConfigInterface::class, $kernelConfig);
        $bridge = $kernel->container->get(AuthenticationBridgeInterface::class);
        self::assertInstanceOf(AuthenticationBridgeInterface::class, $bridge);
        $config = new ArrayConfig([
            'waffle.env' => Constant::ENV_DEV,
            'waffle.auth.jwt.issuer' =>
                $kernelConfig->getString('waffle.auth.jwt.issuer') ?? 'https://waffle-dev.local',
            'waffle.auth.jwt.audience' => $kernelConfig->getString('waffle.auth.jwt.audience') ?? 'waffle-workspace',
        ]);

        $signatures = [];
        foreach ([1, 2] as $round) {
            $token = self::token($this->controller()->demoToken($config, $keys));
            $identity = $bridge->authenticate(
                new ServerRequestFactory()
                    ->createServerRequest('GET', 'https://localhost/api/me')
                    ->withHeader('Authorization', 'Bearer ' . $token),
            );

            self::assertSame('demo-user', $identity?->subject, 'requête ' . $round);
            $signatures[] = self::signatureKeyMatches($token, $keys->jwt);
        }
        self::assertSame([true, true], $signatures);
    }

    private static function token(ResponseInterface $response): string
    {
        /** @var array{token: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);

        return $payload['token'];
    }

    /** Le jeton est-il signé (HS256) avec `$key` ? */
    private static function signatureKeyMatches(
        #[\SensitiveParameter]
        string $token,
        #[\SensitiveParameter]
        string $key,
    ): bool {
        $lastDot = (int) strrpos($token, '.');
        $expected = rtrim(
            strtr(base64_encode(hash_hmac('sha256', substr($token, 0, $lastDot), $key, binary: true)), '+/', '-_'),
            '=',
        );

        return hash_equals($expected, substr($token, $lastDot + 1));
    }

    /**
     * Les clés du pont que SecretFactory dérive de `$root`.
     */
    private static function keys(#[\SensitiveParameter] string $root): AuthKeys
    {
        return new AuthKeys(
            assertion: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/assertion/v1'),
            jwt: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/jwt-hs256/v1'),
            oauthTransaction: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/oauth-transaction/v1'),
        );
    }
}
