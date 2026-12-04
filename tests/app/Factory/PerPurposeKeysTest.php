<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Auth\Codec\Base64Url;
use Waffle\Commons\Auth\Exception\InvalidTokenException;
use Waffle\Commons\Auth\Exception\SignatureVerificationException;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Uab\AuthBridgeSigner;
use Waffle\Commons\Auth\Uab\AuthBridgeVerifier;
use Waffle\Commons\Auth\Uab\UserAssertion;
use Waffle\Commons\Contracts\Constant\Constant;
use Workspace\Factory\AuthKeys;
use Workspace\Factory\SecretFactory;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Queue\JournalEspion;

/**
 * S-A04-03 : une clé par usage, dérivée du secret du pont (WAFFLE_AUTH_SECRET) par
 * HKDF-SHA256 sous les mêmes contextes que le skeleton. Les deux applications qui
 * reçoivent la même racine acceptent donc les assertions l'une de l'autre. Un secret
 * explicite propre à un usage ne remplace que la clé de cet usage ; en production,
 * deux clés égales (ou une clé égale à la racine) refusent le démarrage.
 *
 * Les secrets sont fabriqués (hash, random_bytes) plutôt qu'écrits en clair : un
 * littéral de secret est refusé par le linter, y compris dans les tests.
 */
final class PerPurposeKeysTest extends TestCase
{
    /** Les contextes HKDF du skeleton, recopiés ici : en changer un casse l'interopérabilité. */
    private const array LABELS = [
        'assertion' => 'waffle-commons/auth/assertion/v1',
        'jwt' => 'waffle-commons/auth/jwt-hs256/v1',
        'oauthTransaction' => 'waffle-commons/auth/oauth-transaction/v1',
    ];

    private const string CLIENT_IP = '10.0.0.1';

    #[\Override]
    protected function tearDown(): void
    {
        foreach ([
            'APP_SECRET',
            'WAFFLE_AUTH_SECRET',
            'WAFFLE_CSRF_SECRET',
            'WAFFLE_AUTH_ASSERTION_SECRET',
            'WAFFLE_AUTH_JWT_SECRET',
            'WAFFLE_AUTH_OAUTH_SECRET',
        ] as $variable) {
            putenv($variable);
        }

        parent::tearDown();
    }

    /**
     * Interopérabilité : une assertion signée avec la clé que dérive le skeleton
     * (calculée ici, à la main, avec ses contextes) est vérifiée par le workspace qui
     * reçoit la même racine, et inversement.
     */
    #[Test]
    public function an_assertion_signed_the_skeleton_way_verifies_in_the_workspace(): void
    {
        $root = self::strong('racine partagée');
        $skeletonKey = hash_hkdf('sha256', $root, 32, self::LABELS['assertion']);
        $workspaceKeys = SecretFactory::authKeys(new ArrayConfig(['waffle.auth.secret' => $root]), Constant::ENV_PROD);

        $fromSkeleton = self::signedAssertion(new AuthBridgeSigner($skeletonKey), 'skeleton');
        $verified = new AuthBridgeVerifier($workspaceKeys->assertion)->verify($fromSkeleton, self::CLIENT_IP);
        self::assertSame('alice', $verified->subject);
        self::assertSame('skeleton', $verified->tenant);

        $fromWorkspace = self::signedAssertion(new AuthBridgeSigner($workspaceKeys->assertion), 'workspace');
        $verified = new AuthBridgeVerifier($skeletonKey)->verify($fromWorkspace, self::CLIENT_IP);
        self::assertSame('workspace', $verified->tenant);
    }

    /** L'ancien câblage (la racine brute comme clé) n'accepte plus une assertion du skeleton. */
    #[Test]
    public function the_raw_root_no_longer_verifies_a_derived_assertion(): void
    {
        $root = self::strong('racine partagée');
        $fromSkeleton = self::signedAssertion(
            new AuthBridgeSigner(hash_hkdf('sha256', $root, 32, self::LABELS['assertion'])),
            'skeleton',
        );

        $this->expectException(SignatureVerificationException::class);

        new AuthBridgeVerifier($root)->verify($fromSkeleton, self::CLIENT_IP);
    }

    /** Trois usages, trois clés : aucune n'est la racine, ni la clé CSRF. */
    #[Test]
    public function every_purpose_gets_its_own_key(): void
    {
        $root = self::strong('racine');
        $config = new ArrayConfig(['waffle.secret' => self::strong('application'), 'waffle.auth.secret' => $root]);

        $keys = SecretFactory::authKeys($config, Constant::ENV_PROD);
        $all = [...self::keysOf($keys), 'csrf' => SecretFactory::csrf($config, Constant::ENV_PROD)];

        self::assertCount(4, array_unique($all));
        foreach ($all as $purpose => $key) {
            self::assertNotSame($root, $key, $purpose);
            self::assertSame(32, strlen($key), $purpose);
        }
    }

    /** Chaque clé est HKDF-SHA256(racine, 32 octets, son contexte) : stable pour une racine. */
    #[Test]
    public function each_key_is_stable_for_one_root(): void
    {
        $root = self::strong('stable');
        $config = new ArrayConfig(['waffle.auth.secret' => $root]);

        $first = self::keysOf(SecretFactory::authKeys($config, Constant::ENV_PROD));
        $second = self::keysOf(SecretFactory::authKeys($config, Constant::ENV_DEV, new JournalEspion()));

        self::assertSame($first, $second);
        self::assertSame(
            array_map(static fn(string $label): string => hash_hkdf('sha256', $root, 32, $label), self::LABELS),
            $first,
        );
    }

    #[Test]
    public function changing_the_root_changes_every_key(): void
    {
        $before = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('avant'),
        ]), Constant::ENV_PROD));
        $after = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('après'),
        ]), Constant::ENV_PROD));

        self::assertSame([], array_intersect($before, $after));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function explicitSecrets(): iterable
    {
        yield 'assertion (clé de config)' => ['assertion', 'waffle.auth.assertion_secret', ''];
        yield 'assertion (environnement)' => ['assertion', '', 'WAFFLE_AUTH_ASSERTION_SECRET'];
        yield 'jwt (clé de config)' => ['jwt', 'waffle.auth.jwt.secret', ''];
        yield 'jwt (environnement)' => ['jwt', '', 'WAFFLE_AUTH_JWT_SECRET'];
        yield 'oauth (clé de config)' => ['oauthTransaction', 'waffle.auth.oauth.transaction_secret', ''];
        yield 'oauth (environnement)' => ['oauthTransaction', '', 'WAFFLE_AUTH_OAUTH_SECRET'];
    }

    #[Test]
    #[DataProvider('explicitSecrets')]
    public function an_explicit_secret_overrides_its_purpose_only(
        string $purpose,
        string $configKey,
        string $envKey,
    ): void {
        $root = self::strong('racine');
        $explicit = bin2hex(random_bytes(32));
        $values = ['waffle.auth.secret' => $root];
        if ($configKey !== '') {
            $values[$configKey] = $explicit;
        }
        if ($envKey !== '') {
            putenv($envKey . '=' . $explicit);
        }

        $keys = self::keysOf(SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_PROD));
        putenv('WAFFLE_AUTH_ASSERTION_SECRET');
        putenv('WAFFLE_AUTH_JWT_SECRET');
        putenv('WAFFLE_AUTH_OAUTH_SECRET');
        $derived = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => $root,
        ]), Constant::ENV_PROD));

        $expected = $derived;
        $expected[$purpose] = $explicit;
        self::assertSame($expected, $keys);
    }

    /** Une clé d'assertion ne signe jamais un JWT valable : seule la clé JWT est acceptée. */
    #[Test]
    public function a_jwt_signed_with_the_assertion_key_is_rejected(): void
    {
        $keys = SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => bin2hex(random_bytes(32)),
        ]), Constant::ENV_PROD);
        $validator = new JwtValidator(
            config: new JwtConfig(algorithms: ['HS256'], issuer: 'https://iss.test', audience: 'aud-test'),
            keys: new StaticKeyResolver(['HS256' => $keys->jwt]),
        );

        self::assertSame('demo', $validator->validate(self::jwt($keys->jwt))->subject);

        $this->expectException(InvalidTokenException::class);
        $validator->validate(self::jwt($keys->assertion));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function collapsedKeys(): iterable
    {
        $root = self::strong('racine');
        $shared = bin2hex(hash('sha256', 'clé partagée', true));

        yield 'JWT égal à la racine' => [
            ['waffle.auth.secret' => $root, 'waffle.auth.jwt.secret' => $root],
            'WAFFLE_AUTH_JWT_SECRET',
        ];
        yield 'assertion égale à la racine' => [
            ['waffle.auth.secret' => $root, 'waffle.auth.assertion_secret' => $root],
            'WAFFLE_AUTH_ASSERTION_SECRET',
        ];
        yield 'assertion égale au JWT' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.auth.assertion_secret' => $shared,
                'waffle.auth.jwt.secret' => $shared,
            ],
            'WAFFLE_AUTH_JWT_SECRET',
        ];
        yield 'OAuth égal à l\'assertion' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.auth.assertion_secret' => $shared,
                'waffle.auth.oauth.transaction_secret' => $shared,
            ],
            'WAFFLE_AUTH_OAUTH_SECRET',
        ];
        // Une clé du pont ne vaut jamais un secret propre à l'application : APP_SECRET
        // (dont la clé CSRF dérive) ni le secret CSRF explicite.
        yield 'JWT égal à APP_SECRET' => [
            ['waffle.auth.secret' => $root, 'waffle.secret' => $shared, 'waffle.auth.jwt.secret' => $shared],
            'APP_SECRET',
        ];
        yield 'assertion égale au secret CSRF' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.security.csrf.secret' => $shared,
                'waffle.auth.assertion_secret' => $shared,
            ],
            'WAFFLE_CSRF_SECRET',
        ];
        yield 'OAuth égal au secret CSRF' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.security.csrf.secret' => $shared,
                'waffle.auth.oauth.transaction_secret' => $shared,
            ],
            'WAFFLE_CSRF_SECRET',
        ];
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function rootSharedWithTheApplication(): iterable
    {
        $root = self::strong('racine');

        yield 'racine égale à APP_SECRET' => [
            ['waffle.auth.secret' => $root, 'waffle.secret' => $root],
            'APP_SECRET',
        ];
        yield 'racine égale au secret CSRF' => [
            ['waffle.auth.secret' => $root, 'waffle.security.csrf.secret' => $root],
            'WAFFLE_CSRF_SECRET',
        ];
    }

    /**
     * La racine du pont est partagée avec d'autres services : égale à un secret de
     * l'application, elle leur donnerait de quoi signer ses jetons CSRF. En production,
     * le démarrage est refusé ; hors production, le journal l'annonce, sans la valeur.
     *
     * @param array<string, string> $values
     */
    #[Test]
    #[DataProvider('rootSharedWithTheApplication')]
    public function the_root_never_equals_an_application_secret(array $values, string $variable): void
    {
        $journal = new JournalEspion();
        SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_DEV, $journal);
        [$level, $message] = self::onlyEntry($journal);
        self::assertSame('warning', $level);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET et ' . $variable, $message);
        foreach ($values as $value) {
            self::assertStringNotContainsString($value, $message);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/clés du pont confondues/');

        SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_PROD);
    }

    /** APP_SECRET et le secret CSRF comptent aussi quand ils viennent de l'environnement. */
    #[Test]
    public function an_application_secret_from_the_environment_is_compared_too(): void
    {
        $shared = bin2hex(random_bytes(32));
        putenv('APP_SECRET=' . $shared);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_JWT_SECRET et APP_SECRET/');

        SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.jwt.secret' => $shared,
        ]), Constant::ENV_PROD);
    }

    /**
     * En production, deux usages qui partagent une clé, ou un usage dont la clé est la
     * racine, refusent le démarrage : le message nomme les variables, jamais la valeur.
     *
     * @param array<string, string> $values
     */
    #[Test]
    #[DataProvider('collapsedKeys')]
    public function production_refuses_collapsed_keys(array $values, string $variable): void
    {
        try {
            SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_PROD);
            self::fail('Des clés confondues auraient dû refuser le démarrage.');
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString('clés du pont confondues', $message);
            self::assertStringContainsString($variable, $message);
            foreach ($values as $value) {
                self::assertStringNotContainsString($value, $message);
            }
        }
    }

    /** En dev et en test, des clés confondues sont gardées, avec un avertissement sans valeur. */
    #[Test]
    #[DataProvider('collapsedKeys')]
    public function outside_production_collapsed_keys_only_warn(array $values, string $variable): void
    {
        $journal = new JournalEspion();

        $keys = SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_TEST, $journal);

        [$level, $message] = self::onlyEntry($journal);
        self::assertSame('warning', $level);
        self::assertStringContainsString('clés du pont confondues', $message);
        self::assertStringContainsString($variable, $message);
        foreach ($values as $value) {
            self::assertStringNotContainsString($value, $message);
        }
        // Les clés sont gardées : le secret explicite confondu sert toujours son usage.
        self::assertNotSame([], array_intersect(self::keysOf($keys), $values));
    }

    /** Des clés distinctes ne déclenchent aucun avertissement. */
    #[Test]
    public function distinct_keys_stay_silent(): void
    {
        $journal = new JournalEspion();

        SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => self::strong('racine'),
                'waffle.auth.jwt.secret' => bin2hex(random_bytes(32)),
            ]),
            Constant::ENV_DEV,
            $journal,
        );

        self::assertSame([], $journal->entries);
    }

    /** En production, un secret explicite que la règle refuse arrête le démarrage, sans la valeur. */
    #[Test]
    public function production_refuses_a_weak_explicit_purpose_secret(): void
    {
        $weak = str_repeat('j', 64);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^WAFFLE_AUTH_JWT_SECRET est trop faible pour la production/');

        SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.jwt.secret' => $weak,
        ]), Constant::ENV_PROD);
    }

    /** Hors production, un secret explicite refusé cède la place à la dérivation, et le journal le dit. */
    #[Test]
    public function outside_production_a_refused_explicit_secret_gives_way_to_derivation(): void
    {
        $root = self::strong('racine');
        $refused = str_repeat('o', 40);
        $journal = new JournalEspion();

        $keys = SecretFactory::authKeys(
            new ArrayConfig(['waffle.auth.secret' => $root, 'waffle.auth.oauth.transaction_secret' => $refused]),
            Constant::ENV_DEV,
            $journal,
        );

        self::assertSame(hash_hkdf('sha256', $root, 32, self::LABELS['oauthTransaction']), $keys->oauthTransaction);
        [$level, $message] = self::onlyEntry($journal);
        self::assertSame('warning', $level);
        self::assertStringContainsString('WAFFLE_AUTH_OAUTH_SECRET est ignoré hors production', $message);
        self::assertStringNotContainsString($refused, $message);
    }

    /** Un print_r() des clés ne montre que les noms des usages. */
    #[Test]
    public function the_keys_never_appear_in_a_dump(): void
    {
        $keys = SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('dump'),
        ]), Constant::ENV_PROD);

        $dump = print_r($keys, return: true);

        foreach (self::keysOf($keys) as $key) {
            self::assertStringNotContainsString($key, $dump);
        }
        self::assertStringContainsString('oauthTransaction', $dump);
    }

    /**
     * La seule entrée du journal : son niveau et son message.
     *
     * @return array{string, string}
     */
    private static function onlyEntry(JournalEspion $journal): array
    {
        self::assertCount(1, $journal->entries);
        $entry = $journal->entries[0] ?? null;
        self::assertNotNull($entry);

        return [$entry[0], $entry[1]];
    }

    /** @return array{assertion: string, jwt: string, oauthTransaction: string} */
    private static function keysOf(AuthKeys $keys): array
    {
        return ['assertion' => $keys->assertion, 'jwt' => $keys->jwt, 'oauthTransaction' => $keys->oauthTransaction];
    }

    /** Une assertion d'alice, liée à l'IP de test, signée par `$signer`. */
    private static function signedAssertion(AuthBridgeSigner $signer, string $tenant): string
    {
        $now = time();

        return $signer->sign(new UserAssertion(
            subject: 'alice',
            email: 'alice@waffle.dev',
            roles: ['ROLE_USER'],
            tenant: $tenant,
            issuedAt: $now,
            expiresAt: $now + 5,
            ipHash: $signer->hashClientIp(self::CLIENT_IP),
        ));
    }

    /** Un JWT HS256 minimal, signé avec `$key`. */
    private static function jwt(#[\SensitiveParameter] string $key): string
    {
        $now = time();
        $signingInput =
            Base64Url::encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.'
            . Base64Url::encode(json_encode([
                'sub' => 'demo',
                'iss' => 'https://iss.test',
                'aud' => 'aud-test',
                'iat' => $now,
                'exp' => $now + 60,
            ], JSON_THROW_ON_ERROR));

        return $signingInput . '.' . Base64Url::encode(hash_hmac('sha256', $signingInput, $key, binary: true));
    }

    /** Un secret fort et déterministe : 64 caractères hexadécimaux, sans motif. */
    private static function strong(string $seed): string
    {
        return hash('sha256', $seed);
    }
}
