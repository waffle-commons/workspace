<?php

declare(strict_types=1);

namespace Workspace\Factory;

use Waffle\Commons\Contracts\Config\ConfigInterface;

/**
 * L'espace de clés Redis de l'application : `waffle.redis.namespace` (env
 * WAFFLE_REDIS_NAMESPACE) précède chaque préfixe des seaux du limiteur, des
 * disjoncteurs et du cache. Absent ou vide, les préfixes restent ceux de la
 * production. Le bootstrap des tests en impose un neuf (`waffle:test:<aléa>:`) :
 * un boot de test n'écrit jamais sous les préfixes de l'application.
 */
final class RedisKeyNamespace
{
    public const string CONFIG_KEY = 'waffle.redis.namespace';

    /** `$prefix`, précédé de l'espace de clés configuré s'il y en a un. */
    public static function apply(ConfigInterface $config, string $prefix): string
    {
        $namespace = $config->getString(self::CONFIG_KEY) ?? '';

        return $namespace . $prefix;
    }
}
