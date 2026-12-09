<?php

declare(strict_types=1);

namespace Workspace\Factory;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Security\Csrf\Constant as CsrfConstant;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * Secrets de l'application, résolus une fois au démarrage du worker.
 *
 * APP_SECRET est le secret racine de l'application : la clé CSRF en dérive
 * (HKDF-SHA256) quand WAFFLE_CSRF_SECRET n'est pas renseigné. Chaque worker, et
 * chaque réplique qui reçoit le même APP_SECRET, signe donc avec la même clé. Le
 * secret du pont d'authentification reste explicite : il est partagé avec d'autres
 * services (la passerelle signe, les backends vérifient ; ici, le monolithe hérité
 * reçoit la même valeur), il ne peut donc pas dériver d'un secret propre à cette
 * application. Il est en revanche la racine des clés du pont, une par usage
 * ({@see self::authKeys()}, S-A04-03) : jamais il ne signe lui-même une assertion
 * ou un JWT.
 *
 * Chaque valeur vient de sa clé de configuration (interpolée depuis
 * l'environnement) ou, à défaut, de l'environnement du processus ; une valeur vide
 * vaut absente. Tout secret renseigné suit la règle de la bibliothèque
 * ({@see KeyMaterial::isStrong()}, S-A04-07), celle qu'appliquent aussi
 * CsrfTokenManager et le pont d'authentification. En production, un secret manquant
 * ou refusé par cette règle refuse le démarrage (fail-closed), par un message en
 * français qui nomme la variable, jamais la valeur. Hors production, un secret
 * refusé est ignoré, avec un avertissement : la clé CSRF dérive alors d'APP_SECRET,
 * ou à défaut, comme le secret du pont, est tirée au hasard pour le processus. Est
 * « production » tout environnement autre que `dev` et `test` ({@see self::isProduction()}).
 *
 * Extraite d'AppKernelFactory, dont la complexité est au plafond CPLX-04.
 */
final class SecretFactory
{
    /** Variable d'environnement du secret racine. */
    public const string APP_SECRET_ENV_KEY = 'APP_SECRET';

    /**
     * Contexte HKDF de la clé CSRF : une clé dérivée par usage, jamais APP_SECRET
     * lui-même. Changer la version renouvelle la clé et invalide les jetons en cours.
     */
    public const string CSRF_KEY_INFO = 'waffle-commons/csrf/v1';

    /**
     * S-A04-03 : contextes HKDF des clés du pont, dérivées de WAFFLE_AUTH_SECRET. Un
     * contexte par usage : la clé d'un usage ne sert jamais à un autre. Ce sont les
     * contextes que publie le contrat d'authentification, ceux du pont et du
     * skeleton : deux applications qui reçoivent la même racine dérivent les mêmes
     * clés.
     */
    public const string AUTH_ASSERTION_KEY_INFO = AuthConstant::ASSERTION_KEY_INFO;

    public const string AUTH_JWT_KEY_INFO = AuthConstant::JWT_KEY_INFO;

    public const string AUTH_OAUTH_TRANSACTION_KEY_INFO = AuthConstant::OAUTH_TRANSACTION_KEY_INFO;

    /**
     * S-A04-03 : les secrets explicites propres à un usage, qui l'emportent sur la
     * dérivation de cet usage seul : contexte => [clé de configuration, variable d'environnement].
     */
    private const array AUTH_PURPOSE_OVERRIDES = [
        self::AUTH_ASSERTION_KEY_INFO => ['waffle.auth.assertion_secret', self::AUTH_ASSERTION_SECRET_ENV_KEY],
        self::AUTH_JWT_KEY_INFO => ['waffle.auth.jwt.secret', self::AUTH_JWT_SECRET_ENV_KEY],
        self::AUTH_OAUTH_TRANSACTION_KEY_INFO => [
            'waffle.auth.oauth.transaction_secret',
            self::AUTH_OAUTH_SECRET_ENV_KEY,
        ],
    ];

    private const string AUTH_ASSERTION_SECRET_ENV_KEY = 'WAFFLE_AUTH_ASSERTION_SECRET';

    private const string AUTH_JWT_SECRET_ENV_KEY = 'WAFFLE_AUTH_JWT_SECRET';

    private const string AUTH_OAUTH_SECRET_ENV_KEY = 'WAFFLE_AUTH_OAUTH_SECRET';

    /**
     * Les seuls environnements de développement : tout autre nom (`prod`, `staging`,
     * une faute de frappe, une autre casse) reçoit les garde-fous de la production.
     */
    private const array DEVELOPMENT_ENVIRONMENTS = [Constant::ENV_DEV, Constant::ENV_TEST];

    private const string APP_SECRET_CONFIG_KEY = 'waffle.secret';

    private const string CSRF_SECRET_CONFIG_KEY = 'waffle.security.csrf.secret';

    private const string AUTH_SECRET_CONFIG_KEY = 'waffle.auth.secret';

    /**
     * Vrai pour tout environnement autre que `dev` et `test`, comparés tels quels :
     * un nom inconnu échoue du côté sûr (fail-closed).
     */
    public static function isProduction(string $env): bool
    {
        return !in_array($env, self::DEVELOPMENT_ENVIRONMENTS, true);
    }

    /**
     * Clé de signature des jetons CSRF : WAFFLE_CSRF_SECRET quand il est renseigné,
     * sinon 32 octets dérivés d'APP_SECRET.
     *
     * @param LoggerInterface|null $logger Reçoit l'avertissement d'un secret ignoré
     *                                     hors production (canal SECURITY par défaut).
     */
    public static function csrf(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): string
    {
        $isProd = self::isProduction($env);
        $explicit = self::read($config, self::CSRF_SECRET_CONFIG_KEY, CsrfConstant::SECRET_ENV_KEY);
        if (self::accepts($explicit, CsrfConstant::SECRET_ENV_KEY, CsrfConstant::MIN_SECRET_BYTES, $isProd, $logger)) {
            return $explicit;
        }

        // Hors production, un secret explicite refusé cède la place à la dérivation.
        $root = self::read($config, self::APP_SECRET_CONFIG_KEY, self::APP_SECRET_ENV_KEY);
        if (self::accepts($root, self::APP_SECRET_ENV_KEY, KeyMaterial::MIN_BYTES, $isProd, $logger)) {
            return hash_hkdf('sha256', $root, CsrfConstant::MIN_SECRET_BYTES, self::CSRF_KEY_INFO);
        }

        if ($isProd) {
            throw new RuntimeException(sprintf(
                'Secret CSRF manquant en production : renseignez %s (openssl rand -hex 32), dont la clé '
                . 'CSRF dérive, ou %s.',
                self::APP_SECRET_ENV_KEY,
                CsrfConstant::SECRET_ENV_KEY,
            ));
        }

        // Hors production : une clé éphémère, propre au processus. Un jeton émis par
        // un worker échoue alors sur un autre ; renseigner APP_SECRET l'évite.
        return random_bytes(CsrfConstant::MIN_SECRET_BYTES);
    }

    /**
     * Secret partagé du pont d'authentification (RFC-021 §4.2), toujours explicite.
     *
     * @param LoggerInterface|null $logger Reçoit l'avertissement d'un secret ignoré
     *                                     hors production (canal SECURITY par défaut).
     */
    public static function auth(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): string
    {
        $isProd = self::isProduction($env);
        $candidate = self::read($config, self::AUTH_SECRET_CONFIG_KEY, AuthConstant::SECRET_ENV_KEY);
        if (self::accepts($candidate, AuthConstant::SECRET_ENV_KEY, AuthConstant::MIN_SECRET_BYTES, $isProd, $logger)) {
            return $candidate;
        }

        if ($isProd) {
            throw new RuntimeException(sprintf(
                'Secret du pont d\'authentification manquant en production. Renseignez "%s" ou la '
                . 'variable d\'environnement %s (openssl rand -hex 32).',
                self::AUTH_SECRET_CONFIG_KEY,
                AuthConstant::SECRET_ENV_KEY,
            ));
        }

        // Hors production : les assertions émises ne sont vérifiables que par ce processus.
        return random_bytes(AuthConstant::MIN_SECRET_BYTES);
    }

    /**
     * S-A04-03 : les clés du pont, une par usage. Chacune vaut le secret explicite de son
     * usage quand il est renseigné et que la règle l'accepte, sinon 32 octets de
     * HKDF-SHA256 sur le secret du pont ({@see self::auth()}, résolu une seule fois) sous
     * le contexte de cet usage, comme le skeleton.
     *
     * Un secret explicite suit la règle du secret du pont : en production, refusé, il
     * arrête le démarrage ; hors production, il cède la place à la dérivation, et
     * `$logger` le signale. Deux usages qui reçoivent la même clé, un usage dont la
     * clé est la racine, ou une clé du pont (la racine comprise) égale à APP_SECRET ou au
     * secret CSRF explicite, refusent le démarrage en production ; hors production, le
     * journal l'annonce et les clés sont gardées.
     *
     * @param LoggerInterface|null $logger Reçoit les avertissements hors production
     *                                     (canal SECURITY par défaut).
     *
     * @throws RuntimeException En production, un secret refusé ou des clés confondues.
     */
    public static function authKeys(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): AuthKeys
    {
        $root = self::auth($config, $env, $logger);
        $isProd = self::isProduction($env);
        $key = static fn(string $info): string => (
            self::purposeSecret($config, $info, $isProd, $logger) ?? hash_hkdf(
                'sha256',
                $root,
                AuthConstant::MIN_SECRET_BYTES,
                $info,
            )
        );

        $keys = new AuthKeys(
            assertion: $key(self::AUTH_ASSERTION_KEY_INFO),
            jwt: $key(self::AUTH_JWT_KEY_INFO),
            oauthTransaction: $key(self::AUTH_OAUTH_TRANSACTION_KEY_INFO),
        );
        self::refuseCollapsedKeys($config, $root, $keys, $isProd, $logger);

        return $keys;
    }

    /**
     * Le secret explicite de l'usage `$info`, ou null pour dériver.
     *
     * @return non-empty-string|null
     *
     * @throws RuntimeException En production, un secret que la règle refuse.
     */
    private static function purposeSecret(
        ConfigInterface $config,
        string $info,
        bool $isProd,
        ?LoggerInterface $logger,
    ): ?string {
        [$configKey, $envKey] = self::AUTH_PURPOSE_OVERRIDES[$info] ?? ['', ''];
        $candidate = self::read($config, $configKey, $envKey);

        return self::accepts($candidate, $envKey, AuthConstant::MIN_SECRET_BYTES, $isProd, $logger) ? $candidate : null;
    }

    /**
     * Chaque usage veut sa propre clé : deux clés égales, ou une clé égale à la racine,
     * annulent la séparation (S-A04-03). Aucune clé du pont, la racine comprise, ne vaut
     * non plus un secret propre à l'application, APP_SECRET (dont la clé CSRF dérive) ou
     * le secret CSRF explicite : la racine est partagée avec d'autres services, qui
     * pourraient alors signer les jetons CSRF de l'application. APP_SECRET et le secret
     * CSRF ne sont pas comparés entre eux : cette paire ne relève pas du pont. La
     * comparaison est à temps constant ; le message nomme les variables, jamais les valeurs.
     *
     * @throws RuntimeException En production, des clés confondues.
     */
    private static function refuseCollapsedKeys(
        ConfigInterface $config,
        #[\SensitiveParameter]
        string $root,
        AuthKeys $keys,
        bool $isProd,
        ?LoggerInterface $logger,
    ): void {
        $named = [
            AuthConstant::SECRET_ENV_KEY => $root,
            self::AUTH_ASSERTION_SECRET_ENV_KEY => $keys->assertion,
            self::AUTH_JWT_SECRET_ENV_KEY => $keys->jwt,
            self::AUTH_OAUTH_SECRET_ENV_KEY => $keys->oauthTransaction,
        ];
        $bridgeNames = array_keys($named);
        // Les secrets de l'application, quand ils sont renseignés (valeur brute, telle que lue).
        foreach ([
            self::APP_SECRET_ENV_KEY => self::read($config, self::APP_SECRET_CONFIG_KEY, self::APP_SECRET_ENV_KEY),
            CsrfConstant::SECRET_ENV_KEY => self::read(
                $config,
                self::CSRF_SECRET_CONFIG_KEY,
                CsrfConstant::SECRET_ENV_KEY,
            ),
        ] as $envKey => $value) {
            if ($value === null) {
                continue;
            }

            $named[$envKey] = $value;
        }

        $names = array_keys($named);
        $pairs = [];
        foreach ($names as $index => $left) {
            foreach (array_slice($names, $index + 1) as $right) {
                $concernsTheBridge = in_array($left, $bridgeNames, true) || in_array($right, $bridgeNames, true);
                if (!$concernsTheBridge || !hash_equals($named[$left], $named[$right])) {
                    continue;
                }

                $pairs[] = sprintf('%s et %s', $left, $right);
            }
        }

        if ($pairs === []) {
            return;
        }

        $message = sprintf(
            '%s donnent la même clé : clés du pont confondues (S-A04-03), chaque usage veut la sienne, '
            . 'et aucune ne vaut %s ni %s. Videz le secret propre à l\'usage pour que sa clé dérive de %s, '
            . 'ou générez-en un autre : openssl rand -hex 32.',
            implode(' ; ', $pairs),
            self::APP_SECRET_ENV_KEY,
            CsrfConstant::SECRET_ENV_KEY,
            AuthConstant::SECRET_ENV_KEY,
        );
        if ($isProd) {
            throw new RuntimeException('Démarrage refusé en production : ' . $message);
        }

        ($logger ?? new StreamLogger(channel: LogChannel::SECURITY))->warning($message
        . ' Hors production, les clés sont gardées.');
    }

    /**
     * Le secret lu suit-il la règle de la bibliothèque ? En production, une valeur
     * refusée refuse le démarrage ; hors production, elle est ignorée et annoncée.
     *
     * @param non-empty-string|null $value
     *
     * @phpstan-assert-if-true non-empty-string $value
     *
     * @throws RuntimeException Un secret refusé en production.
     */
    private static function accepts(
        #[\SensitiveParameter]
        ?string $value,
        string $envKey,
        int $minBytes,
        bool $isProd,
        ?LoggerInterface $logger,
    ): bool {
        if ($value === null) {
            return false;
        }

        if (KeyMaterial::isStrong($value, $minBytes)) {
            return true;
        }

        if ($isProd) {
            throw new RuntimeException(sprintf(
                '%s est trop faible pour la production : il faut %s. Générez-le au hasard : openssl rand -hex 32.',
                $envKey,
                self::rule($minBytes),
            ));
        }

        ($logger ?? new StreamLogger(channel: LogChannel::SECURITY))->warning(sprintf(
            '%s est ignoré hors production : il faut %s. Un secret de repli le remplace ; '
            . 'générez-le au hasard : openssl rand -hex 32.',
            $envKey,
            self::rule($minBytes),
        ));

        return false;
    }

    /**
     * La règle de {@see KeyMaterial}, en français, sans jamais citer la valeur. Publique
     * pour les autres secrets de l'application (METRICS_TOKEN, {@see MetricsFactory::token()}).
     */
    public static function rule(int $minBytes = KeyMaterial::MIN_BYTES): string
    {
        return sprintf(
            'au moins %d octets de matière de clé (une clé hexadécimale ou base64 est d\'abord décodée), '
            . 'dont %d octets distincts, sans séquence de %d octets répétée ni « %s »',
            $minBytes,
            KeyMaterial::MIN_DISTINCT_BYTES,
            KeyMaterial::REPEAT_WINDOW,
            KeyMaterial::PLACEHOLDER_MARKER,
        );
    }

    /**
     * La clé de configuration l'emporte, sinon l'environnement du processus ; vide vaut absent.
     *
     * @return non-empty-string|null
     */
    private static function read(ConfigInterface $config, string $key, string $envKey): ?string
    {
        $fromConfig = $config->getString($key);

        if ($fromConfig !== null && $fromConfig !== '') {
            return $fromConfig;
        }

        $fromEnv = getenv($envKey);

        return $fromEnv !== false && $fromEnv !== '' ? $fromEnv : null;
    }
}
