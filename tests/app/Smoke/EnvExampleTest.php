<?php

declare(strict_types=1);

namespace WorkspaceTests\Smoke;

use PHPUnit\Framework\TestCase;
use Waffle\Commons\Auth\Authenticator\ApiKeyAuthenticator;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Contracts\Auth\Constant;

/**
 * `.env.example` est le point de départ de tout nouveau poste : la clé API de
 * démonstration qu'il fournit doit franchir le plancher de 32 octets du pont
 * d'authentification, sinon le kernel refuse de démarrer
 * (MissingAuthSecretException) dès le premier `cp .env.example .env`.
 */
final class EnvExampleTest extends TestCase
{
    public function testTheExampleDemoApiKeyMeetsTheAuthFloor(): void
    {
        $key = self::exampleValue('WAFFLE_DEMO_API_KEY');

        static::assertGreaterThanOrEqual(Constant::MIN_SECRET_BYTES, strlen($key));

        $authenticator = new ApiKeyAuthenticator([
            $key => new UserIdentity(subject: 'svc-demo', email: 'svc-demo@waffle.dev', roles: ['ROLE_SERVICE']),
        ]);

        static::assertInstanceOf(ApiKeyAuthenticator::class, $authenticator);
    }

    private static function exampleValue(string $name): string
    {
        $lines = file(dirname(__DIR__, 3) . '/.env.example', FILE_IGNORE_NEW_LINES);
        static::assertIsArray($lines, '.env.example illisible.');

        $prefix = $name . '=';
        foreach ($lines as $line) {
            if (str_starts_with($line, $prefix)) {
                return substr($line, strlen($prefix));
            }
        }

        static::fail(sprintf('%s absent de .env.example.', $name));
    }
}
