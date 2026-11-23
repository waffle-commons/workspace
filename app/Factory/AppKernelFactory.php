<?php

declare(strict_types=1);

namespace Workspace\Factory;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Async\DeferredTaskRunner;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Authenticator\ApiKeyAuthenticator;
use Waffle\Commons\Auth\Authenticator\AssertionAuthenticator;
use Waffle\Commons\Auth\Authenticator\JwtAuthenticator;
use Waffle\Commons\Auth\Client\AuthenticatedSettlingClient;
use Waffle\Commons\Auth\Credential\AssertionCredentialsProvider;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Auth\Uab\AuthBridgeSigner;
use Waffle\Commons\Auth\Uab\AuthBridgeVerifier;
use Waffle\Commons\Cache\Factory\CacheFactory;
use Waffle\Commons\Config\Config;
use Waffle\Commons\Config\DotEnv;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Async\TaskRunnerInterface;
use Waffle\Commons\Contracts\Auth\AuthenticationBridgeInterface;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant as CacheConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Migration\MigrationRunnerInterface;
use Waffle\Commons\Contracts\Enum\Failsafe;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Reactive\BroadcastBufferInterface;
use Waffle\Commons\Contracts\Security\Csrf\CsrfTokenManagerInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Commons\Contracts\Service\ReflectionServiceInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\NullTextMapPropagator;
use Waffle\Commons\Contracts\Telemetry\NullTracer;
use Waffle\Commons\Contracts\Telemetry\TracerInterface;
use Waffle\Commons\Contracts\Validation\ValidatorInterface;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Data\Middleware\TransactionIsolationMiddleware;
use Waffle\Commons\Data\Migration\MigrationRunner;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;
use Waffle\Commons\EventDispatcher\Dispatcher\EventDispatcher;
use Waffle\Commons\EventDispatcher\Provider\ListenerProvider;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\HttpClient\Client;
use Waffle\Commons\HttpClient\Resilience\CircuitObservers;
use Waffle\Commons\HttpClient\Security\SsrfGuard;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Pipeline\CoreRoutingMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;
use Waffle\Commons\Pipeline\MiddlewareStack;
use Waffle\Commons\Routing\Router;
use Waffle\Commons\Runtime\Trace\ConnectionTracker;
use Waffle\Commons\Security\Container\SecureContainer;
use Waffle\Commons\Security\Cors\CorsPolicy;
use Waffle\Commons\Security\Csrf\CsrfTokenManager;
use Waffle\Commons\Security\Middleware\AnonymousSessionMiddleware;
use Waffle\Commons\Security\Middleware\CorsMiddleware;
use Waffle\Commons\Security\Middleware\CsrfMiddleware;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;
use Waffle\Commons\Security\Security;
use Waffle\Commons\Serializer\Normalizer\CompiledNormalizerLoader;
use Waffle\Commons\Serializer\Serializer;
use Waffle\Commons\Telemetry\Cache\MeteredCache;
use Waffle\Commons\Telemetry\Middleware\TracingMiddleware;
use Waffle\Commons\TelemetryOtel\Factory\OtelTracerFactory;
use Waffle\Commons\TelemetryOtel\Propagation\W3CTraceContextPropagator;
use Waffle\Commons\Utils\Validation\AssertValidator;
use Waffle\Event\Listener\BroadcastFlushListener;
use Waffle\Event\Listener\DeferredTaskFlushListener;
use Waffle\Event\Listener\OrphanedConnectionListener;
use Waffle\Event\TerminateEvent;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\ControllerDispatcher;
use Waffle\Reactive\RequestBroadcastBuffer;
use Waffle\Reactive\Sse\SseBroadcastTransport;
use Waffle\Service\ReflectionService;
use Workspace\Discovery\EventListenerDiscovery;
use Workspace\Kernel;
use Workspace\Security\DemoSubjectResolver;

/**
 * Code d'assemblage : monte les composants de l'application.
 */
final class AppKernelFactory
{
    /**
     * Cibles auxquelles le pont d'authentification attache l'assertion signée
     * (RFC-021 §4.7) : le monolithe hérité que relaie le ProxyService.
     *
     * Le pont lit un hôte nu comme https sur 443 : le ProxyService appelant
     * `http://legacy-backend:80` (service interne du docker-compose, sans TLS),
     * l'entrée porte l'opt-in explicite au HTTP clair, schéma et port compris.
     *
     * @var list<string>
     */
    public const array LEGACY_BACKEND_CREDENTIAL_HOSTS = ['http://legacy-backend:80'];

    /**
     * Construit le Kernel entièrement assemblé.
     */
    public static function create(string $env = Constant::ENV_PROD, bool $debug = false): KernelInterface
    {
        // Fail-closed : `APP_DEBUG=true` en production exposerait des traces
        // (JsonErrorRenderer verbeux) et désactiverait potentiellement des
        // durcissements dev-only ⇒ on refuse de démarrer plutôt que de servir
        // du trafic prod avec le mode debug actif (audit sécurité Beta6 AXE2
        // [FIX-01] #11 ; même garde que le secret CSRF / le secret du pont
        // d'authentification ci-dessous). Est « production » tout environnement
        // autre que `dev` et `test` (S-A02-02, SecretFactory::isProduction()).
        if ($debug && SecretFactory::isProduction($env)) {
            throw new RuntimeException(
                'Configuration invalide : APP_DEBUG=true n\'est admis qu\'avec APP_ENV=dev ou test '
                . '(fail-closed). Désactivez le mode debug en production.',
            );
        }

        /** @var string $root */
        $root = APP_ROOT;
        $rootConfig = $root . DIRECTORY_SEPARATOR . APP_CONFIG;

        $isDev = $env === Constant::ENV_DEV;

        // DIAG-03 (dev) : registre des connexions ouvertes à portée requête. Injecté
        // dans les propriétaires de connexions (pool PDO, Redis, flux) et inspecté
        // par OrphanedConnectionListener en fin de requête. Null en prod ⇒ aucun coût.
        $connectionTracker = $isDev ? new ConnectionTracker() : null;

        // 1. Instanciation du Container concret (paquet waffle-commons/container).
        // DIAG-02 (dev) : lock() refuse de démarrer si un service partagé garde un
        // état mutable sans implémenter ResettableInterface (scan worker-safety).
        $container = new Container(strictComplianceScan: $isDev);
        // Tracer enregistré comme service partagé ⇒ vidé à chaque boucle worker par
        // Container::reset() (ResettableInterface), jamais propagé entre requêtes.
        if ($connectionTracker !== null) {
            $container->set(ConnectionTrackerInterface::class, $connectionTracker);
        }

        // Enregistrement de la factory PSR-17 (requise par les contrôleurs ET l'ErrorHandler).
        $responseFactory = new ResponseFactory();
        if (class_exists(ResponseFactory::class)) {
            $container->set(ResponseFactoryInterface::class, $responseFactory);
        }

        // Enregistrement de la factory PSR-17 (requise par le client HTTP).
        $streamFactory = new StreamFactory($connectionTracker);
        $container->set(StreamFactoryInterface::class, $streamFactory);

        // Enregistrement de la factory PSR-17 des requêtes serveur (CARRY-04) : le pont
        // de test waffle-commons/testing construit ses requêtes avec elle et la factory
        // de flux ci-dessus, sans importer le composant http.
        $container->set(ServerRequestFactoryInterface::class, new ServerRequestFactory());

        // Traçage distribué (AXE 5 / OBS-01). Par défaut : NullTracer + propagateur no-op
        // ⇒ surcoût ~0 et aucun en-tête de trace émis. Avec `WAFFLE_TRACING=otel`, on monte
        // le pont OpenTelemetry (paquet telemetry-otel) qui exporte chaque span en JSON sur
        // la sortie standard (la sortie du conteneur sert de collecteur : `docker logs`), et
        // le propagateur W3C qui injecte/extrait `traceparent`. `WAFFLE_SERVICE_NAME` nomme
        // le service dans la trace. Le traceur est enregistré comme service partagé pour être
        // injecté dans les contrôleurs ET réutilisé par le client HTTP + le TracingMiddleware,
        // garantissant une seule et même trace de bout en bout (amont → aval).
        $tracer = new NullTracer();
        $tracePropagator = new NullTextMapPropagator();
        if (getenv('WAFFLE_TRACING') === 'otel') {
            $otelService = getenv('WAFFLE_SERVICE_NAME');
            $tracer = OtelTracerFactory::console(
                is_string($otelService) && $otelService !== '' ? $otelService : 'waffle',
            );
            $tracePropagator = new W3CTraceContextPropagator();
        }
        $container->set(TracerInterface::class, $tracer);

        // 2. Construction du registre d'environnement à partir des fichiers .env
        //    et de l'environnement processus (durcissement Beta-1 : DotEnv ne mute
        //    plus l'environnement PHP global ; on le fusionne ici avec l'env vivant
        //    du processus. L'env processus l'emporte en cas de conflit, ce qui
        //    permet aux valeurs Docker/K8s d'écraser les défauts du .env).
        $processEnv = getenv();
        $envRegistry = array_merge(new DotEnv($root)->load(), $processEnv);

        // 3. Instanciation de la Config concrète (paquet waffle-commons/config) :
        //    repli Failsafe en dev et en test, refus du démarrage ailleurs (loadConfig()).
        $config = self::loadConfig($env, $rootConfig, $envRegistry);
        // Exposée dans le conteneur pour l'injection dans les contrôleurs
        // (ex. AuthDemoController) via le résolveur d'arguments PSR-11.
        $container->set(ConfigInterface::class, $config);
        // STAB-01 (Beta-1) : plus de GlobalsFactory statique — WaffleRuntime construit
        // sa propre instance par processus. L'enforcement des hôtes de confiance vit
        // dans TrustedHostMiddleware (RFC-003 §3.2).
        // FIX-01 (audit Beta6) : le `?? []` manquait ici (présent côté skeleton) —
        // sous Failsafe::ENABLED, `trusted_hosts` est absent de l'arbre de config
        // minimal, TrustedHostMiddleware recevait alors `null` au lieu d'un array
        // et le boot échouait quand même plus loin (TypeError), avec la même
        // gravité que l'exception non rattrapée que ce correctif visait à éviter.
        /** @var list<string> $trustedHosts */
        $trustedHosts = $config->getArray(key: 'waffle.trusted_hosts') ?? [];

        // SEC-01 (Beta-1, option C) : gestionnaire CSRF sans état, basé sur un HMAC
        // lié à un SID anonyme par navigateur. La clé est WAFFLE_CSRF_SECRET, ou à
        // défaut dérive d'APP_SECRET (SecretFactory::csrf()) ; sans l'un ni l'autre,
        // la production refuse de démarrer. Hors production, un secret que la règle
        // KeyMaterial refuse est ignoré, annoncé sur le canal SECURITY (S-A04-07).
        $secretLogger = new StreamLogger(channel: LogChannel::SECURITY);
        $csrfTokenManager = new CsrfTokenManager(secret: SecretFactory::csrf($config, $env, $secretLogger));
        $container->set(CsrfTokenManagerInterface::class, $csrfTokenManager);

        // Client HTTP PSR-18 brut (paquet waffle-commons/http-client). Il n'est
        // PAS enregistré tel quel sous ClientInterface : il sert de transport
        // interne au décorateur AuthenticatedSettlingClient du pont d'authentification,
        // qui est enregistré comme ClientInterface plus bas (RFC-021 §4.7) —
        // ainsi tout consommateur (ex. ProxyService) hérite de la propagation
        // d'assertion sortante. Durci SEC-02 : un SsrfGuard résout et épingle
        // chaque hôte sortant (CURLOPT_RESOLVE anti-rebinding) et refuse toute
        // adresse privée / loopback / réservée. `waffle.security.ssrf.allowed_hosts`
        // exempte les backends internes de confiance — ici `legacy-backend`, la
        // cible du ProxyService (noms exacts ou CIDR ; vide ⇒ posture stricte).
        /** @var list<string> $ssrfAllowedHosts */
        $ssrfAllowedHosts = $config->getArray(key: 'waffle.security.ssrf.allowed_hosts') ?? [];
        // Le traceur + le propagateur W3C sont passés au client : chaque requête sortante
        // porte alors le `traceparent` de la trace active (SEC-02 SSRF reste en amont).
        // Les délais de transfert (NET-02) viennent de `waffle.http_client.resilience.*` :
        // jamais infinis, bornés par le contrat TimeoutPolicy.
        $httpClient = new Client(
            $responseFactory,
            $streamFactory,
            new SsrfGuard(allowedHosts: $ssrfAllowedHosts),
            $tracer,
            $tracePropagator,
        )->withTimeouts(HttpClientFactory::timeouts($config));
        // AXE 2 (ASYNC-02) : le client PSR-18 brut implémente aussi
        // ConcurrentClientInterface (sendRequests/promise). Il est exposé sous CE
        // contrat — distinct du ClientInterface décoré par le pont d'auth plus
        // bas — pour les contrôleurs de fan-out concurrent, enveloppé des
        // décorateurs de résilience à l'étape 5b-bis. Stateless (readonly), donc
        // aucun reset requis.

        // 3-bis. Pont d'Authentification Universel (RFC-021, paquet waffle-commons/auth).
        // Secret partagé fail-closed : absent ou < 32 octets ⇒ avortement du boot
        // en production (MissingAuthSecretException dans les constructeurs). Il ne signe
        // rien lui-même : chaque usage reçoit sa clé dérivée, celle que dérive aussi le
        // skeleton de la même racine (S-A04-03, SecretFactory::authKeys()).
        $authKeys = SecretFactory::authKeys($config, $env, $secretLogger);
        // Le même jeu de clés sert au contrôleur de démonstration, par injection : résolu
        // une fois au démarrage, jamais tiré à nouveau à chaque requête (S-A04-03).
        $container->set(AuthKeys::class, $authKeys);

        // Porteur d'identité à portée requête — SEUL service mutable du pont.
        // Enregistré dans le conteneur : ResettableInterface ⇒ vidé à chaque
        // boucle worker par AbstractKernel::reset() → Container::reset().
        $securityContext = new SecurityContext();
        $container->set(SecurityContextInterface::class, $securityContext);

        // Signataire / vérificateur d'assertions (HMAC-SHA256, X-Wfl-Assert-User).
        $assertionSigner = new AuthBridgeSigner($authKeys->assertion);
        $assertionVerifier = new AuthBridgeVerifier($authKeys->assertion);

        // Validateur JWT HS256 de la démo (allow-list stricte, iss/aud épinglés).
        $jwtValidator = new JwtValidator(
            config: new JwtConfig(
                algorithms: ['HS256'],
                issuer: $config->getString('waffle.auth.jwt.issuer') ?? 'https://waffle-dev.local',
                audience: $config->getString('waffle.auth.jwt.audience') ?? 'waffle-workspace',
            ),
            keys: new StaticKeyResolver(['HS256' => $authKeys->jwt]),
        );

        // Schémas entrants, par ordre de priorité : assertion de passerelle,
        // Bearer JWT, puis clé API de démonstration (si configurée).
        $authenticators = [new AssertionAuthenticator($assertionVerifier), new JwtAuthenticator($jwtValidator)];
        $demoApiKey = $config->getString('waffle.auth.demo_api_key');
        if (is_string($demoApiKey) && $demoApiKey !== '') {
            $authenticators[] = new ApiKeyAuthenticator([
                $demoApiKey => new UserIdentity(
                    subject: 'svc-demo',
                    email: 'svc-demo@waffle.dev',
                    roles: ['ROLE_SERVICE'],
                ),
            ]);
        }

        // 3-ter. Cache PSR-16 (RFC-013), pool de connexions + migration runner (RFC-022).
        //     Construits dès ici : le stockage partagé de WebAuthn (ci-dessous) et les
        //     sondes de disponibilité (5w) en ont besoin.
        $connectionPool = self::buildConnectionPool($config, $connectionTracker);
        $rawCache = self::registerDataServices($container, $root, $config, $connectionPool, $connectionTracker);

        // AXE 6 (AUTH-01) : schéma WebAuthn / passkeys (WebAuthnFactory). Les défis et
        // les passkeys vivent dans un stockage partagé par les workers, jamais en
        // mémoire : une cérémonie survit au reset de fin de requête (S-W1-03). Redis
        // quand le cache l'est ; hors dev et test, un autre cache refuse le démarrage.
        // Le journal reçoit l'avertissement de l'authenticator quand le dépôt n'offre
        // pas la comparaison atomique du compteur (S-WA-03).
        $authenticators[] = WebAuthnFactory::register(
            $container,
            $config,
            $rawCache,
            new StreamLogger(channel: LogChannel::SECURITY),
            $env,
        );

        $authBridge = new AuthenticationBridge($securityContext, $authenticators);
        $container->set(AuthenticationBridgeInterface::class, $authBridge);

        // Propagation sortante (RFC-021 §4.7) : le client PSR-18 est décoré —
        // toute requête vers le monolithe hérité (hôte sur liste blanche) porte
        // automatiquement l'assertion signée quand une identité est active.
        // Le ProxyService reçoit CE client via le conteneur, enveloppé des
        // décorateurs de résilience à l'étape 5b-bis. La variante « settling »
        // garde un lot concurrent sous les décorateurs (RFC-024 §3.3) : chaque
        // requête du lot reçoit ses identifiants, le lot part d'un bloc.
        $authenticatedClient = new AuthenticatedSettlingClient($httpClient, [
            new AssertionCredentialsProvider(
                signer: $assertionSigner,
                context: $securityContext,
                allowedHosts: self::LEGACY_BACKEND_CREDENTIAL_HOSTS,
                tenant: $config->getString('waffle.auth.tenant'),
            ),
        ]);

        // 3. Instanciation de Security (paquet waffle-commons/security).
        $security = new Security($config);

        // 4. Décoration du container par le SecureContainer. Le SecurityContext
        // (alimenté par le pont d'authentification ci-dessus) est injecté pour que
        // les voters #[Voter] reçoivent l'identité authentifiée (AUTHZ-01).
        // SEC-05 : le résolveur de sujet de la démo est injecté ICI (et non dans
        // la SecurityMiddleware) — la résolution est paresseuse et conditionnée
        // aux voters : elle ne s'exécute que lorsque l'action dispatchée porte au
        // moins un #[Voter]. Les routes #[PublicAccess] sans voter n'invoquent
        // jamais le résolveur (aucun coût d'hydratation, aucun faux 403 sur un
        // identifiant introuvable). Un échec du résolveur sur une route votée ⇒
        // requête refusée (fail-closed, 403 journalisé), jamais un repli
        // silencieux sur null.
        $secureContainer = new SecureContainer(
            $container,
            $security,
            $securityContext,
            subjectResolver: new DemoSubjectResolver(),
        );

        // 5. Instanciation des middlewares du pipeline.
        $stack = new MiddlewareStack();

        // On crée le renderer et le middleware d'erreur.
        // Il doit être PREPEND-é pour capter les erreurs de tous les middlewares
        // suivants (Routing, Security, Dispatcher).
        $errorRenderer = new JsonErrorRenderer($responseFactory, $debug);
        $errorLogger = new StreamLogger();
        $errorHandler = new ErrorHandlerMiddleware(renderer: $errorRenderer, logger: $errorLogger);

        $stack->prepend(middleware: $errorHandler);
        // En-têtes sécurisés, le plus à l'extérieur : les réponses que bâtit le
        // gestionnaire d'erreurs (400 d'hôte, 401, 404, 429, 500…) les portent aussi.
        $stack->prepend(middleware: new SecureHeadersMiddleware());

        // 5t. Télémétrie (AXE 5 OBS-02) — endpoint /waffle-metrics + métriques de requête.
        //     Compteurs en mémoire partagée APCu (jamais sur le tas worker) ; repli no-op
        //     sans APCu. Placé tôt : /waffle-metrics court-circuite avant le pipeline applicatif
        //     et applique sa propre sécurité fail-closed, réglée par `waffle.telemetry.metrics.*`
        //     (S-A01-08) : le jeton porteur ou une adresse de la liste, rien par défaut.
        $metricStore = MetricsFactory::store();
        $metricsRegistry = MetricsFactory::registry($metricStore);
        // Le jeton METRICS_TOKEN suit la règle des clés (S-A04-07) : refusé, il arrête le
        // démarrage en production ; hors production, il est ignoré, annoncé sur SECURITY.
        $metricsAccess = MetricsFactory::access($config, $env, $secretLogger);
        $container->set(MetricsRegistryInterface::class, $metricsRegistry);

        // 5v. AXE 5 / OBS-02 : décorateur cache-hit-ratio (`waffle_cache_hits_total` /
        //     `_misses_total`). Réenregistré dans le conteneur : Router et tout
        //     consommateur reçoivent la version mesurée.
        $cache = new MeteredCache($rawCache, $metricsRegistry);
        $container->set(CacheInterface::class, $cache);

        // Le magasin APCu est exporté comme collecteur : `waffle_metrics_series_dropped_total`.
        $stack->add(middleware: MetricsFactory::middleware(
            $metricsAccess,
            $metricsRegistry,
            $metricStore,
            $responseFactory,
            $streamFactory,
        ));

        // Journal du canal SECURITY, partagé par les limiteurs, AuthenticationMiddleware,
        // CsrfMiddleware et SecurityMiddleware — les échecs d'autorisation convergent
        // vers la même piste d'audit (IP + raison), au lieu de finir en CRITICAL non
        // différencié sur le canal générique app.
        $secureLogger = new StreamLogger(channel: LogChannel::SECURITY);

        // 5w-bis. Seau de /readyz (S-A02-09) : chaque sonde interroge la base, et
        //     RFC-023 interdit d'en cacher le résultat ; compté par IP, juste devant les
        //     sondes. Une panne de Redis le laisse toujours passer.
        $probeRateLimit = RateLimitFactory::probes(
            $config,
            $securityContext,
            $responseFactory,
            $secureLogger,
            $metricsRegistry,
        );
        if ($probeRateLimit !== null) {
            $stack->add(middleware: $probeRateLimit);
        }

        // 5w. Sondes d'orchestrateur (OPS-01, RFC-023) — /healthz et /readyz, avant le
        //     traçage (pas de span ni de métrique de requête) et avant TrustedHost (la
        //     sonde kubelet porte l'IP du pod en Host). Le rapport détaillé suit la règle
        //     d'accès de /waffle-metrics.
        $stack->add(middleware: MetricsFactory::probes(
            $metricsAccess,
            HealthFactory::readinessProbe($config, $connectionPool, $rawCache, $metricsRegistry),
            $responseFactory,
            $streamFactory,
        ));
        $stack->add(middleware: new TracingMiddleware($tracer, $metricsRegistry, $tracePropagator));

        // 5a. Allow-list des hôtes — première barrière exécutable du pipeline,
        // alimentée par `waffle.trusted_hosts` (app.yaml). L'ErrorHandler reste
        // « prepend »-é au-dessus, à dessein : il transforme un rejet d'hôte
        // malformé en réponse JSON 400 propre plutôt qu'en erreur fatale.
        // Ordre canonique : SecureHeaders → ErrorHandler → Metrics → RateLimit (sonde)
        // → Probe → Tracing → TrustedHost → Cors → AnonymousSession → RateLimit
        // (pré-auth) → Authentication → RateLimit → Routing → Csrf → Security →
        // Transaction → Dispatcher. Hors dev et test, une liste vide refuse le
        // démarrage (S-A02-03).
        $stack->add(middleware: self::trustedHostMiddleware($trustedHosts, $env));

        // 5a-cors. CORS fail-closed (SEC-04) — doit précéder le routage pour
        // répondre au pré-vol OPTIONS avant le court-circuit OPTIONS du routeur.
        // Liste blanche d'origines vide par défaut ⇒ toute requête cross-origin
        // est refusée. Renseignez `waffle.security.cors.allowed_origins` (app.yaml).
        /** @var list<string> $corsOrigins */
        $corsOrigins = $config->getArray(key: 'waffle.security.cors.allowed_origins') ?? [];
        $stack->add(middleware: new CorsMiddleware(new CorsPolicy(allowedOrigins: $corsOrigins), $responseFactory));

        // 5a-bis. SID anonyme par navigateur. Doit s'exécuter avant Csrf pour que
        // l'attribut SID soit déjà alimenté lors du binding HMAC (SEC-01). Le
        // SecurityContext est injecté pour la ROTATION du SID à l'authentification
        // (SEC-01 fixation de session) : un SID présenté avant login est régénéré.
        // S-A02-08 : `waffle.security.cookie.secure` force l'attribut Secure du cookie,
        // même derrière un proxy qui termine TLS (la requête y arrive en http).
        $stack->add(
            middleware: new AnonymousSessionMiddleware(
                $securityContext,
                $config->getBool('waffle.security.cookie.secure') ?? false,
            ),
        );

        // 5a-preauth. Limitation de débit pré-authentification (S-A06-01) : un
        // identifiant refusé lève avant le limiteur post-authentification
        // (5a-ratelimit), ce seau-ci compte donc chaque tentative par IP cliente,
        // devinettes comprises.
        $preAuthRateLimit = RateLimitFactory::preAuthentication(
            $config,
            $securityContext,
            $responseFactory,
            $secureLogger,
            $metricsRegistry,
        );
        if ($preAuthRateLimit !== null) {
            $stack->add(middleware: $preAuthRateLimit);
        }

        // 5a-ter. Pont d'Authentification Universel (RFC-021 §3.2) : authentifie
        // la requête entrante (assertion de passerelle / Bearer JWT / clé API),
        // alimente le SecurityContext et publie l'identité vérifiée en attribut
        // `_auth_identity`. Identifiants invalides ⇒ 401/403 fail-closed (rendus
        // par l'ErrorHandler) ; identifiants absents ⇒ requête anonyme (l'ABAC
        // du composant security garde la décision d'accès). Ordre canonique : voir 5a.
        $stack->add(middleware: new AuthenticationMiddleware($authBridge, $secureLogger));

        // 5a-ratelimit. Limitation de débit (NET-01) : après l'authentification, pour
        // compter par sujet quand il est connu, par IP cliente sinon. Désactivable.
        // Une panne de Redis compte dans waffle_ratelimit_storage_errors_total (/waffle-metrics).
        $rateLimit = RateLimitFactory::middleware(
            $config,
            $securityContext,
            $responseFactory,
            $secureLogger,
            $metricsRegistry,
        );
        if ($rateLimit !== null) {
            $stack->add(middleware: $rateLimit);
        }

        // 5b. Mise en place du dispatcher d'événements.
        $listenerProvider = new ListenerProvider();
        $eventDispatcher = new EventDispatcher($listenerProvider);

        // Auto-découverte des listeners dans le dossier EventListener, résolu sous la
        // racine de l'application comme controllers et services : un chemin relatif
        // laissé tel quel dépendrait du répertoire courant du worker.
        $eventListenersPath = $config->getString('waffle.paths.event_listeners');
        if (is_string($eventListenersPath)) {
            EventListenerDiscovery::discover($listenerProvider, $root . DIRECTORY_SEPARATOR . $eventListenersPath);
        }

        // 6. Logger du kernel. Le kernel lui-même est construit plus bas (étape 9),
        //    une fois tous ses collaborateurs prêts — injection par constructeur (ARCH-03).
        $kernelLogger = new StreamLogger(channel: LogChannel::CORE);

        // 5b-bis. Résilience sortante (NET-02/03, RFC-024 §3.3) : les clients sortants
        //     enregistrés sont RetryingClient(CircuitBreakerClient(…)) — reprises bornées
        //     des méthodes idempotentes, disjoncteur par origine dont l'état vit dans
        //     Redis. Ses transitions partent en événements PSR-14 (CircuitStateChanged)
        //     et en métriques (/waffle-metrics) : il lui faut le dispatcher et le
        //     registre, d'où sa place ici. Les identifiants restent sous les reprises,
        //     réappliqués à chaque tentative.
        HttpClientFactory::register(
            $container,
            $config,
            $httpClient,
            $authenticatedClient,
            new CircuitObservers($eventDispatcher, $metricsRegistry, $kernelLogger),
        );

        // 5c. AXE 3 (REACTIVE-01) : tampon de diffusion à portée requête + transport
        //     SSE. Les write-hooks `#[Broadcast]` y enregistrent les mutations SANS
        //     I/O ; le BroadcastFlushListener draine et pousse en fin de requête. Le
        //     tampon est enregistré sous son contrat (resettable ⇒ vidé par
        //     Container::reset() à chaque boucle worker) pour que les contrôleurs et
        //     les DTO mutables l'injectent. Le sink SSE écrit sur stderr — la sortie
        //     conteneur sert de collecteur de démo (`docker logs`).
        $broadcastBuffer = new RequestBroadcastBuffer();
        $container->set(BroadcastBufferInterface::class, $broadcastBuffer);
        $broadcastLogger = new StreamLogger(channel: LogChannel::APP);
        $broadcastTransport = new SseBroadcastTransport(sink: static function (string $frame) use (
            $broadcastLogger,
        ): void {
            $broadcastLogger->info('Trame SSE diffusée : {frame}', ['frame' => $frame]);
        });
        $listenerProvider->addListener(
            TerminateEvent::class,
            new BroadcastFlushListener($broadcastBuffer, $broadcastTransport, $broadcastLogger),
        );

        // 5d. AXE 2 (ASYNC-01) : runner de tâches différées (finish-request). Les
        //     contrôleurs y diffèrent du travail court post-réponse sous un budget
        //     borné ; le DeferredTaskFlushListener les draine sur TerminateEvent —
        //     APRÈS le flush de diffusion (le temps réel est plus sensible à la
        //     latence). Le runner porte l'unique état à portée requête (sa file) et
        //     implémente ResettableInterface : il est enregistré sous son contrat et
        //     vidé à chaque boucle worker.
        $taskRunner = new DeferredTaskRunner(
            budget: DeferredTaskRunner::DEFAULT_BUDGET,
            logger: new StreamLogger(channel: LogChannel::APP),
        );
        $container->set(TaskRunnerInterface::class, $taskRunner);
        $listenerProvider->addListener(
            TerminateEvent::class,
            new DeferredTaskFlushListener($taskRunner, $kernelLogger),
        );

        // DIAG-03 (dev) : alerte de fin de requête sur les connexions non libérées.
        // Sur TerminateEvent (après émission de la réponse), le listener inspecte le
        // tracer : un handle PDO encore emprunté ⇒ warning (fuite probable en worker) ;
        // une connexion Redis persistante ou un flux ouvert ⇒ info (visibilité).
        if ($connectionTracker !== null) {
            $listenerProvider->addListener(
                TerminateEvent::class,
                new OrphanedConnectionListener($connectionTracker, $kernelLogger),
            );
        }

        // 6a. Câblage découplé du trio terminal (Beta 2 — Phase 4).
        // La factory ne construit plus les services à la main : elle déclare des
        // définitions dans le Container, et AbstractKernel::handle() les résout
        // à la volée via le standard PSR-11 (Container::build() invoque chaque
        // Closure avec lui-même en argument, cf. container/src/Container.php).
        // Le dispatcher d'événements est capturé dans la closure pour rester
        // injecté sans dépendre d'un slot supplémentaire dans le conteneur.
        self::registerTerminalHandlers($container, $eventDispatcher, $root, $kernelLogger, $env);

        // 8. Instanciation et démarrage du Router.
        $controllersPath = $config->getString(key: 'waffle.paths.controllers');
        if (is_string($controllersPath)) {
            // Router instancié avec le cache PSR-16 partagé.
            $router = new Router($root . DIRECTORY_SEPARATOR . $controllersPath, $cache);
            $router->boot(container: $secureContainer);

            // Création du middleware de pont et ajout dans le stack.
            // Il relie le Router au pipeline.
            $routingMiddleware = new CoreRoutingMiddleware($router, $responseFactory);
            // Il relie le SecureMiddleware au pipeline. SEC-05 : la résolution du
            // sujet ({name} de GET /hello/{name} → ressource métier) vit
            // désormais DANS le SecureContainer (injectée à sa construction,
            // paresseuse et conditionnée aux voters) — la middleware se contente
            // de déclencher l'analyse et de journaliser les refus, y compris un
            // échec fail-closed du résolveur.
            $secureMiddleware = new SecurityMiddleware(secureContainer: $secureContainer, logger: $secureLogger);
            // [API-01] Documentation de développement (/_docs), en debug seulement, juste avant le routage.
            ApiDocsFactory::register($stack, $router, $responseFactory, $streamFactory, $debug);
            $stack->add(middleware: $routingMiddleware);
            // Le CsrfMiddleware doit s'exécuter après Routing (il lit `_classname`
            // et `_method` pour repérer #[RequiresCsrfToken]) et avant Security.
            $stack->add(middleware: new CsrfMiddleware($csrfTokenManager, $secureLogger));
            $stack->add(middleware: $secureMiddleware);

            // 8b. AXE 4 (DBAL-02) : transaction failsafe par requête d'écriture.
            //     Placé APRÈS la sécurité et JUSTE avant le dispatcher terminal :
            //     il ouvre une transaction sur une connexion épinglée
            //     (beginRequestScope) pour chaque verbe non-sûr, *commit* au retour
            //     2xx et *rollback* sur toute exception — un write à moitié
            //     appliqué ne fuit jamais d'une itération worker à l'autre. Le pool
            //     relationnel est déjà lié au conteneur par registerDataServices().
            /** @var RelationalConnectionPoolInterface $relationalPool */
            $relationalPool = $container->get(RelationalConnectionPoolInterface::class);
            $stack->add(middleware: new TransactionIsolationMiddleware($relationalPool));
        }

        // 9. Construction du Kernel par injection de constructeur (ARCH-03) : tous les
        //    collaborateurs requis sont prêts (config, conteneur sécurisé, sécurité,
        //    pile de middlewares, dispatcher) — plus de setters ni d'objet à moitié construit.
        $kernel = new Kernel(
            config: $config,
            container: $secureContainer,
            security: $security,
            middlewareStack: $stack,
            logger: $kernelLogger,
        );
        // L'event dispatcher est le SEUL collaborateur optionnel (les hooks de cycle
        // de vie sont inertes sans lui) — câblé via le setter dédié au boot (ARCH-03).
        $kernel->setEventDispatcher($eventDispatcher);

        return $kernel;
    }

    /**
     * Charge la configuration de `$configDir` pour `$env`.
     *
     * FIX-01 (audit Beta6) : une config malformée ne traverse pas le boot sans être
     * rattrapée (l'ErrorHandlerMiddleware n'existe pas encore à ce stade). Le problème
     * est journalisé, puis :
     * - en dev et en test, on retente avec Failsafe::ENABLED : l'application démarre
     *   et dit ce qui ne va pas, plutôt qu'un worker mort ;
     * - ailleurs, le démarrage est refusé (fail-closed). Failsafe::ENABLED écarte TOUTE
     *   la configuration : hôtes de confiance, liste blanche CORS, niveau du
     *   SecureContainer, secrets. Un worker de production servirait alors une
     *   application dégradée sans que rien ne le signale à l'orchestrateur.
     *
     * @param array<array-key, string> $envRegistry
     *
     * @throws RuntimeException Hors dev et test, une configuration illisible.
     */
    public static function loadConfig(string $env, string $configDir, array $envRegistry): Config
    {
        try {
            return new Config(configDir: $configDir, environment: $env, env: $envRegistry);
        } catch (InvalidConfigurationException $e) {
            new StreamLogger(channel: LogChannel::CORE)->critical('Configuration failed to load.', [
                'exception' => $e->getMessage(),
                'env' => $env,
            ]);

            if (SecretFactory::isProduction($env)) {
                throw new RuntimeException(
                    'Configuration invalide en production : le démarrage est refusé (fail-closed). Corrigez '
                    . 'config/app.yaml : un repli sur les défauts désactiverait les hôtes de confiance, la liste '
                    . 'blanche CORS et le niveau de sécurité du SecureContainer.',
                    previous: $e,
                );
            }

            return new Config(configDir: $configDir, environment: $env, failsafe: Failsafe::ENABLED, env: $envRegistry);
        }
    }

    /**
     * Le contrôle d'hôte (RFC-003 §3.2) : hors dev et test, une liste vide refuse le
     * démarrage au lieu d'accepter tous les hôtes (S-A02-03).
     *
     * @param list<string> $trustedHosts
     *
     * @throws \Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException Une liste vide hors développement.
     */
    public static function trustedHostMiddleware(array $trustedHosts, string $env): TrustedHostMiddleware
    {
        return new TrustedHostMiddleware($trustedHosts, allowEmpty: !SecretFactory::isProduction($env));
    }

    /**
     * Enregistre le trio terminal (ReflectionService + ArgumentResolver +
     * RequestHandler) sous forme de définitions paresseuses résolues à la volée
     * par le Container (PSR-11) ; le dispatcher d'événements est capturé dans la
     * closure du handler.
     */
    private static function registerTerminalHandlers(
        ContainerInterface $container,
        EventDispatcher $eventDispatcher,
        string $root,
        LoggerInterface $logger,
        string $env,
    ): void {
        $container->set(ReflectionServiceInterface::class, new ReflectionService());
        // Sérialiseur des DTO (API-02) : il hydrate les paramètres #[Dto] (PUT et PATCH
        // compris) et écrit en JSON les DTO renvoyés par les contrôleurs. Avec
        // WAFFLE_AOT=1, il sert les normaliseurs compilés par
        // `bin/waffle serializer:compile --source=app` ; sinon il lit les DTO par réflexion.
        $serializer = self::buildSerializer($root, $logger, $env);
        $container->set(DtoSerializerInterface::class, $serializer);
        // Validateur injectable et mockable (DX-05) : enveloppe la façade statique Assert.
        $container->set(ValidatorInterface::class, new AssertValidator());
        $container->set(ArgumentResolverInterface::class, static function (ContainerInterface $c) use (
            $serializer,
        ): ArgumentResolverInterface {
            /** @var ReflectionServiceInterface $reflection */
            $reflection = $c->get(ReflectionServiceInterface::class);

            return new ControllerArgumentResolver($c, $reflection, $serializer);
        });
        $container->set(RequestHandlerInterface::class, static function (ContainerInterface $c) use (
            $eventDispatcher,
            $serializer,
        ): RequestHandlerInterface {
            /** @var ArgumentResolverInterface $resolver */
            $resolver = $c->get(ArgumentResolverInterface::class);

            return new ControllerDispatcher(
                container: $c,
                dispatcher: $eventDispatcher,
                argumentResolver: $resolver,
                serializer: $serializer,
            );
        });
    }

    /**
     * Enregistre le cache PSR-16, le pool de connexions et le migration runner ;
     * retourne le cache (réutilisé par le routeur).
     */
    private static function registerDataServices(
        ContainerInterface $container,
        string $root,
        Config $config,
        PDOConnectionPool $connectionPool,
        ?ConnectionTrackerInterface $tracker = null,
    ): CacheInterface {
        $cache = self::buildCache($root, $config, $tracker);
        $container->set(CacheInterface::class, $cache);

        $container->set(ConnectionPoolInterface::class, $connectionPool);
        // Contrat relationnel typé : les dépôts SQL s'injectent dessus pour un accès PDO typé.
        $container->set(RelationalConnectionPoolInterface::class, $connectionPool);
        $container->set(PDOConnectionPool::class, $connectionPool);

        $migrationRunner = new MigrationRunner(pool: $connectionPool, config: $config);
        $container->set(MigrationRunnerInterface::class, $migrationRunner);
        $container->set(MigrationRunner::class, $migrationRunner);

        return $cache;
    }

    /**
     * Construit l'adaptateur de cache PSR-16 choisi par `waffle.cache.adapter`.
     *
     * Retombe sur le ArrayCache en mémoire si aucun adaptateur n'est configuré.
     */
    public static function buildCache(
        string $root,
        Config $config,
        ?ConnectionTrackerInterface $tracker = null,
    ): CacheInterface {
        $adapter = $config->getString('waffle.cache.adapter') ?? CacheConstant::BACKEND_ARRAY;
        $directory = $config->getString('waffle.cache.directory') ?? 'var/cache/psr16';
        $options = [
            'directory' => $root . DIRECTORY_SEPARATOR . $directory,
            'dsn' => $config->getString('waffle.cache.redis_dsn'),
            'default_ttl' => $config->getInt('waffle.cache.default_ttl'),
            // Précédé de `waffle.redis.namespace` (vide en production, aléatoire en test).
            'prefix' => RedisKeyNamespace::apply($config, $config->getString('waffle.cache.prefix') ?? 'waffle:cache:'),
        ];

        return new CacheFactory($tracker)->create($adapter, $options);
    }

    /**
     * Construit le sérialiseur des DTO (API-02) : les normaliseurs compilés par
     * `bin/waffle serializer:compile --source=app` avec WAFFLE_AOT=1, la lecture des
     * DTO par réflexion sinon. Le kernel HTTP et le worker de la file le partagent.
     */
    public static function buildSerializer(
        string $root,
        LoggerInterface $logger,
        string $env = Constant::ENV_PROD,
    ): Serializer {
        return new Serializer(self::serializerLoader($root, $logger, $env)->load());
    }

    /**
     * Le chargeur des normaliseurs compilés. Hors dev et test, un build que le worker
     * peut écrire (ou partagé en écriture) est refusé et la lecture par réflexion sert
     * à sa place : une écriture de fichier dans le worker ne devient jamais une
     * exécution de code au boot suivant. Compilez alors le build à la construction de
     * l'image, dans un dossier que le worker ne peut pas écrire.
     */
    public static function serializerLoader(
        string $root,
        LoggerInterface $logger,
        string $env,
    ): CompiledNormalizerLoader {
        return new CompiledNormalizerLoader(
            directory: $root . '/' . CompiledNormalizerLoader::DEFAULT_DIRECTORY,
            logger: $logger,
            requireWriteProtected: SecretFactory::isProduction($env),
        );
    }

    /**
     * Construit le pool de connexions PDO (RFC-022) à partir de `waffle.database.*`,
     * fenêtre de fraîcheur du ping comprise ([CARRY-01]) : voir ConnectionPoolFactory.
     * Le kernel HTTP et `bin/waffle` le partagent.
     */
    public static function buildConnectionPool(
        Config $config,
        ?ConnectionTrackerInterface $tracker = null,
    ): PDOConnectionPool {
        return ConnectionPoolFactory::create($config, $tracker);
    }
}
