<?php

declare(strict_types=1);

namespace Workspace\Factory;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Telemetry\Collector\GcCollector;
use Waffle\Commons\Telemetry\Collector\MemoryCollector;
use Waffle\Commons\Telemetry\Collector\PoolUtilizationCollector;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * Télémétrie de l'application (AXE 5 / OBS-02), sortie de l'AppKernelFactory pour
 * tenir sa complexité sous le seuil de 50.
 *
 * Compteurs en mémoire partagée APCu (jamais sur le tas worker), repli no-op sans
 * APCu. L'accès à `/waffle-metrics` et au rapport détaillé de `/readyz` suit une
 * seule règle, lue dans `waffle.telemetry.metrics.*` (S-A01-08) : le jeton porteur
 * `token` (METRICS_TOKEN, qui suit la règle des clés de la bibliothèque, voir
 * {@see self::token()}) ou une adresse TCP de
 * `allowed_ips`. Rien par défaut : sans l'un ni l'autre, personne, boucle locale
 * comprise. Derrière un proxy qui n'ajoute aucun en-tête de transfert, chaque client
 * paraît venir du proxy : configurez alors le jeton et laissez la liste vide.
 */
final class MetricsFactory
{
    private const string KEY = 'waffle.telemetry.metrics.';

    /** La variable d'environnement de `token`, la seule que nomment les messages. */
    private const string TOKEN_ENV_KEY = 'METRICS_TOKEN';

    /** Le magasin APCu, ou null sans APCu. */
    public static function store(): ?ApcuMetricStore
    {
        return ApcuMetricStore::isAvailable() ? new ApcuMetricStore() : null;
    }

    /** Le registre des métriques : sur le magasin APCu, ou no-op sans lui. */
    public static function registry(?ApcuMetricStore $store): MetricsRegistryInterface
    {
        return $store !== null ? new MetricsRegistry($store) : new NullMetricsRegistry();
    }

    /**
     * Les collecteurs exportés : mémoire, GC, pools, le registre, et le magasin APCu
     * lui-même, qui exporte `waffle_metrics_series_dropped_total`.
     *
     * @return list<MetricsCollectorInterface>
     */
    public static function collectors(MetricsRegistryInterface $registry, ?ApcuMetricStore $store): array
    {
        $collectors = [new MemoryCollector(), new GcCollector(), new PoolUtilizationCollector()];
        if ($registry instanceof MetricsCollectorInterface) {
            $collectors[] = $registry;
        }

        if ($store !== null) {
            $collectors[] = $store;
        }

        return $collectors;
    }

    /**
     * Le jeton porteur de `token` ; vide vaut absent, et n'ouvre aucun accès par jeton.
     *
     * Un jeton renseigné suit la règle de la bibliothèque (S-A04-07,
     * {@see KeyMaterial::isStrong()}), celle des autres secrets de l'application. En
     * production (tout environnement autre que `dev` et `test`), un jeton refusé arrête
     * le démarrage, par un message qui nomme METRICS_TOKEN, jamais la valeur. Hors
     * production, il est ignoré avec un avertissement : aucun accès par jeton.
     *
     * @param LoggerInterface|null $logger Reçoit l'avertissement hors production
     *                                     (canal SECURITY par défaut).
     *
     * @throws RuntimeException En production, un jeton que la règle refuse.
     */
    public static function token(
        ConfigInterface $config,
        string $env = Constant::ENV_PROD,
        ?LoggerInterface $logger = null,
    ): ?string {
        $token = $config->getString(self::KEY . 'token') ?? '';
        if ($token === '') {
            return null;
        }

        if (KeyMaterial::isStrong($token)) {
            return $token;
        }

        if (SecretFactory::isProduction($env)) {
            throw new RuntimeException(sprintf(
                '%s est trop faible pour la production : il faut %s. Générez-le au hasard : openssl rand -hex 32.',
                self::TOKEN_ENV_KEY,
                SecretFactory::rule(),
            ));
        }

        ($logger ?? new StreamLogger(channel: LogChannel::SECURITY))->warning(sprintf(
            '%s est ignoré hors production : il faut %s. Il n\'ouvre donc aucun accès par jeton ; '
            . 'générez-le au hasard : openssl rand -hex 32.',
            self::TOKEN_ENV_KEY,
            SecretFactory::rule(),
        ));

        return null;
    }

    /**
     * Les adresses `REMOTE_ADDR` exactes de `allowed_ips` (une entrée qui n'est pas
     * une chaîne est ignorée) ; vide par défaut.
     *
     * @return list<string>
     */
    public static function allowedIps(ConfigInterface $config): array
    {
        $addresses = [];
        foreach ($config->getArray(key: self::KEY . 'allowed_ips') ?? [] as $address) {
            if (!is_string($address)) {
                continue;
            }

            $addresses[] = $address;
        }

        return $addresses;
    }

    /**
     * La règle d'accès, résolue une seule fois au démarrage : `/waffle-metrics` et
     * `/readyz` la partagent, et l'avertissement d'un jeton ignoré ne paraît qu'une fois.
     *
     * @param LoggerInterface|null $logger Reçoit l'avertissement hors production
     *                                     (canal SECURITY par défaut).
     *
     * @throws RuntimeException En production, un jeton que la règle refuse.
     */
    public static function access(
        ConfigInterface $config,
        string $env = Constant::ENV_PROD,
        ?LoggerInterface $logger = null,
    ): MetricsAccess {
        return new MetricsAccess(self::token($config, $env, $logger), self::allowedIps($config));
    }

    /** `/waffle-metrics`, fail-closed (404 hors de la règle d'accès). */
    public static function middleware(
        MetricsAccess $access,
        MetricsRegistryInterface $registry,
        ?ApcuMetricStore $store,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): MetricsMiddleware {
        return new MetricsMiddleware(
            new PrometheusExporter(self::collectors($registry, $store)),
            $responseFactory,
            $streamFactory,
            $access->token,
            $access->allowedIps,
        );
    }

    /** `/healthz` et `/readyz` ; le rapport détaillé suit la règle d'accès de `/waffle-metrics`. */
    public static function probes(
        MetricsAccess $access,
        ReadinessProbe $readiness,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ProbeMiddleware {
        return new ProbeMiddleware($readiness, $responseFactory, $streamFactory, $access->token, $access->allowedIps);
    }
}
