<?php

declare(strict_types=1);

namespace WorkspaceTests\Smoke;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * `.env.example` est le point de départ de tout nouveau poste, et il est public :
 * aucune de ses valeurs ne doit pouvoir servir de vrai secret. Chaque secret y est
 * vide ou visiblement factice, refusé par la règle de la bibliothèque
 * ({@see KeyMaterial::isStrong()}, S-A04-07) : hors production, il cède la place à
 * un secret de repli ; en production, il refuse le démarrage.
 */
final class EnvExampleTest extends TestCase
{
    /**
     * La clé API de démonstration est vide : le schéma X-Api-Key reste éteint tant
     * que le développeur n'en génère pas une. Une valeur d'exemple que la règle
     * accepte ouvrirait le compte `svc-demo` à quiconque lit ce fichier ; une valeur
     * qu'elle refuse ferait échouer le démarrage (ApiKeyAuthenticator).
     */
    public function testTheExampleDemoApiKeyIsEmpty(): void
    {
        static::assertSame('', self::exampleValue('WAFFLE_DEMO_API_KEY'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secretVariables(): iterable
    {
        yield 'APP_SECRET' => ['APP_SECRET'];
        yield 'WAFFLE_CSRF_SECRET' => ['WAFFLE_CSRF_SECRET'];
        yield 'WAFFLE_AUTH_SECRET' => ['WAFFLE_AUTH_SECRET'];
        yield 'WAFFLE_AUTH_ASSERTION_SECRET' => ['WAFFLE_AUTH_ASSERTION_SECRET'];
        yield 'WAFFLE_AUTH_JWT_SECRET' => ['WAFFLE_AUTH_JWT_SECRET'];
        yield 'WAFFLE_AUTH_OAUTH_SECRET' => ['WAFFLE_AUTH_OAUTH_SECRET'];
        yield 'WAFFLE_DEMO_API_KEY' => ['WAFFLE_DEMO_API_KEY'];
        yield 'METRICS_TOKEN' => ['METRICS_TOKEN'];
    }

    #[DataProvider('secretVariables')]
    public function testNoExampleSecretPassesTheKeyRule(string $name): void
    {
        static::assertFalse(KeyMaterial::isStrong(self::exampleValue($name)), $name);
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
