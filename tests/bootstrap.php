<?php

declare(strict_types=1);

use WorkspaceTests\Fixture\TestRedis;

require __DIR__ . '/../vendor/autoload.php';

// Un espace de clés Redis neuf pour toute l'exécution (`waffle.redis.namespace`) :
// les kernels démarrés par les tests lisent l'environnement du processus, qui
// l'emporte sur le `.env`. Aucun boot de test n'écrit donc sous les préfixes de
// l'application (waffle:ratelimit:, waffle:circuit:, waffle:cache:) ; les clés de
// cet espace sont purgées à la fin de l'exécution.
$namespace = TestRedis::freshNamespace();
putenv(TestRedis::NAMESPACE_ENV . '=' . $namespace);
register_shutdown_function(static function () use ($namespace): void {
    TestRedis::purge($namespace);
});
