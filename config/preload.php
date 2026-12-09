<?php

/**
 * Script de préchargement du workspace (opcache.preload), pour l'image de production (docker/prod/Dockerfile).
 *
 * Exécuté une seule fois au démarrage du serveur : les classes du framework sont chargées en mémoire partagée
 * (OPcache) pour toute la durée de vie des workers. Elles passent par l'autoloader Composer (class_exists) :
 * une classe n'est préchargée que si ses parents et ses interfaces sont déjà liés, et seul l'autoloader les
 * charge dans le bon ordre. Une classe dont une dépendance optionnelle manque est ignorée.
 *
 * Seuls les paquets installés sous vendor/waffle-commons/ sont visés : le chemin de l'application elle-même
 * peut contenir « waffle-commons » (le conteneur de développement monte le monorepo sous /waffle-commons).
 */

declare(strict_types=1);

$autoload = __DIR__ . '/../vendor/autoload.php';

if (!is_file($autoload)) {
    return;
}

/** @var Composer\Autoload\ClassLoader $loader */
$loader = require $autoload;

(static function (Composer\Autoload\ClassLoader $loader): void {
    // La carte de classes est lue sur le chargeur, jamais en incluant vendor/composer/autoload_classmap.php :
    // un fichier inclus pendant le préchargement reste figé en mémoire pour tout le processus.
    foreach ($loader->getClassMap() as $class => $file) {
        if (
            !str_contains($file, '/vendor/waffle-commons/')
            || str_contains($file, '/tests/')
            || str_contains($file, '/bin/')
        ) {
            continue;
        }

        try {
            // Une interface ou un trait est chargé, mais class_exists() rend false : seul un symbole que son
            // fichier ne déclare pas est signalé.
            if (!class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false)) {
                error_log(sprintf('Préchargement ignoré pour %s : %s ne le déclare pas', $class, $file));
            }
        } catch (Throwable $t) {
            error_log(sprintf('Préchargement ignoré pour %s : %s', $class, $t->getMessage()));
        }
    }
})($loader);
