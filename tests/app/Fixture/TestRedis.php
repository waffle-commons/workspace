<?php

declare(strict_types=1);

namespace WorkspaceTests\Fixture;

use LogicException;
use PHPUnit\Framework\Assert;
use Redis;
use RedisException;
use Waffle\Commons\Config\DotEnv;

/**
 * Le Redis des tests : jamais un hôte écrit en dur, jamais les préfixes de l'application.
 *
 * Chaque écriture d'un test vit sous un espace de clés neuf `waffle:test:<aléa>:`
 * ({@see self::freshNamespace()}), purgé à la fin ({@see self::purge()}). Le DSN vient
 * de REDIS_DSN (processus), sinon du `.env` du workspace, comme pour le kernel.
 */
final class TestRedis
{
    /** La variable d'environnement lue par `waffle.redis.namespace` (app.yaml). */
    public const string NAMESPACE_ENV = 'WAFFLE_REDIS_NAMESPACE';

    /** La racine de tout espace de clés de test : la purge refuse toute autre clé. */
    public const string NAMESPACE_ROOT = 'waffle:test:';

    /** Un espace de clés neuf : `waffle:test:<aléa>:`. */
    public static function freshNamespace(): string
    {
        return self::NAMESPACE_ROOT . bin2hex(random_bytes(6)) . ':';
    }

    /** Le DSN Redis du processus (REDIS_DSN), sinon celui du `.env` du workspace, ou null. */
    public static function dsn(): ?string
    {
        $fromProcess = getenv('REDIS_DSN');
        if (is_string($fromProcess) && $fromProcess !== '') {
            return $fromProcess;
        }

        $fromFile = new DotEnv(dirname(__DIR__, 3))->load()['REDIS_DSN'] ?? '';

        return $fromFile !== '' ? $fromFile : null;
    }

    /** Le DSN d'un Redis joignable, sinon le test est ignoré avec un message clair. */
    public static function liveDsnOrSkip(): string
    {
        $dsn = self::dsn();
        if ($dsn === null || self::connect($dsn) === null) {
            Assert::markTestSkipped(
                'Aucun Redis joignable par REDIS_DSN (ni par le .env du workspace) : ce test a besoin d\'un Redis vivant.',
            );
        }

        return $dsn;
    }

    /**
     * Les clés de `$namespace`.
     *
     * @return list<string>
     */
    public static function keys(string $namespace): array
    {
        $redis = self::guardedConnection($namespace);
        if ($redis === null) {
            return [];
        }

        $keys = [];
        $cursor = null;
        while (($batch = $redis->scan($cursor, $namespace . '*', 500)) !== false) {
            foreach ($batch as $key) {
                if (!is_string($key)) {
                    continue;
                }

                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** Supprime toutes les clés de `$namespace` ; rien à faire sans Redis joignable. */
    public static function purge(string $namespace): void
    {
        $keys = self::keys($namespace);
        $redis = self::guardedConnection($namespace);
        if ($keys === [] || $redis === null) {
            return;
        }

        $redis->del($keys);
    }

    /** Une connexion au Redis des tests, pour un espace de clés de test seulement. */
    private static function guardedConnection(string $namespace): ?Redis
    {
        if (!str_starts_with($namespace, self::NAMESPACE_ROOT) || !str_ends_with($namespace, ':')) {
            throw new LogicException('Seul un espace de clés « waffle:test:<aléa>: » peut être lu ou purgé.');
        }

        $dsn = self::dsn();

        return $dsn === null ? null : self::connect($dsn);
    }

    private static function connect(string $dsn): ?Redis
    {
        $parts = parse_url($dsn);
        $host = is_array($parts) ? $parts['host'] ?? null : null;
        if ($host === null) {
            return null;
        }

        try {
            $redis = new Redis();
            $redis->connect($host, $parts['port'] ?? 6379, 1.0);
            $password = $parts['pass'] ?? '';
            if ($password !== '') {
                $redis->auth(rawurldecode($password));
            }

            return $redis->ping() !== false ? $redis : null;
        } catch (RedisException) {
            return null;
        }
    }
}
