<?php

declare(strict_types=1);

namespace WorkspaceTests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Workspace\Controller\AuthDemoController;
use WorkspaceTests\Fixture\ArrayConfig;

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
    #[\Override]
    protected function tearDown(): void
    {
        putenv('WAFFLE_AUTH_SECRET');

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

        $this->controller()->demoToken(new ArrayConfig($values));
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
        ]));

        self::assertSame(200, $response->getStatusCode());

        /** @var array{token: string, type: string, expires_in: int} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Bearer', $payload['type']);
        self::assertSame(300, $payload['expires_in']);
        self::assertSame(2, substr_count($payload['token'], '.'));
    }
}
