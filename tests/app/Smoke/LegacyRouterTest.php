<?php

declare(strict_types=1);

namespace WorkspaceTests\Smoke;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;

/**
 * S-A04-07 : le monolithe hérité de la démo (docker/legacy/public/router.php) vérifie
 * les assertions du pont sans la bibliothèque. Il ne peut pas appliquer
 * KeyMaterial::isStrong() : il tourne sur une image PHP nue qui ne monte que son
 * dossier, sans autoloader. Il garde donc un plancher de 32 octets, et le dit. Ce test
 * fige ce constat : si un jour le script charge l'autoloader, la règle complète doit
 * remplacer le plancher.
 */
final class LegacyRouterTest extends TestCase
{
    private static function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($contents, $relative);

        return $contents;
    }

    #[Test]
    public function the_legacy_router_is_standalone(): void
    {
        $router = self::read('docker/legacy/public/router.php');

        self::assertDoesNotMatchRegularExpression('/\b(require|include)(_once)?\b/', $router);
        self::assertStringNotContainsString('autoload.php', $router);

        // Le service ne monte que le dossier du script, en lecture seule, sur l'image PHP nue.
        $compose = self::read('docker-compose.yml');
        self::assertStringContainsString('- ./docker/legacy/public:/app:ro', $compose);
        self::assertStringContainsString('command: ["php", "-S", "0.0.0.0:80", "/app/router.php"]', $compose);
    }

    #[Test]
    public function the_legacy_router_keeps_its_floor_and_states_why(): void
    {
        $router = self::read('docker/legacy/public/router.php');

        self::assertStringContainsString('if (strlen($racine) < 32) {', $router);
        self::assertStringContainsString('KeyMaterial::isStrong()', $router);
        self::assertStringContainsString('sans vendor/ ni', $router);
        self::assertStringContainsString('autoloader Composer', $router);
    }
}
