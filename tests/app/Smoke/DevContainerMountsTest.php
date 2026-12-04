<?php

declare(strict_types=1);

namespace WorkspaceTests\Smoke;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function sprintf;

/**
 * S-AG-02 : dans le conteneur de dev (waffle-dev), le dépôt git et la couche Claude Code sont montés en lecture
 * seule. Une commande lancée dans le conteneur ne peut ni poser un hook git, ni réécrire la configuration git, ni
 * modifier les règles qui encadrent l'agent. Ce test fige chaque montage, en syntaxe longue : si la source manque,
 * Docker refuse de démarrer au lieu de la créer.
 */
final class DevContainerMountsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyPaths(): iterable
    {
        yield 'le dépôt git' => ['.git'];
        yield 'la couche Claude Code' => ['.claude'];
        yield 'le git de auth' => ['auth/.git'];
        yield 'le git de async' => ['async/.git'];
        yield 'le git de telemetry' => ['telemetry/.git'];
        yield 'le git de telemetry-otel' => ['telemetry-otel/.git'];
    }

    #[Test]
    #[DataProvider('readOnlyPaths')]
    public function the_path_is_mounted_read_only(string $path): void
    {
        $compose = file_get_contents(dirname(__DIR__, 3) . '/docker-compose.yml');
        self::assertIsString($compose);

        self::assertStringContainsString(
            sprintf(
                "      - type: bind\n        source: ../%s\n        target: /waffle-commons/%s\n        read_only: true\n",
                $path,
                $path,
            ),
            $compose,
        );
    }
}
