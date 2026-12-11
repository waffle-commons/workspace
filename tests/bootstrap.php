<?php

declare(strict_types=1);

use Workspace\Factory\LoggerFactory;
use WorkspaceTests\Fixture\TestRedis;

require __DIR__ . '/../vendor/autoload.php';

// Les journaux de l'application pendant les tests (phpunit.xml : WAFFLE_LOG_STREAM vaut
// var/log/test.log). Une destination sous var/ est créée si elle manque, var/ n'étant pas
// versionné, et repart vide à chaque lancement : elle ne garde que les journaux du dernier.
// Un flux (php://stderr) ou un chemin hors de var/, choisi avant le lancement, reste intact.
$testLog = LoggerFactory::stream();
if (str_starts_with($testLog, dirname(__DIR__) . '/var/')) {
    $testLogDir = dirname($testLog);
    if (!is_dir($testLogDir) && !mkdir($testLogDir, 0o775, true) && !is_dir($testLogDir)) {
        throw new RuntimeException(sprintf(
            'Le dossier des journaux de test « %s » ne peut pas être créé.',
            $testLogDir,
        ));
    }

    file_put_contents($testLog, '');
}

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
