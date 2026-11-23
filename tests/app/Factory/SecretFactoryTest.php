<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Security\Csrf\CsrfTokenManager;
use Waffle\Commons\Utils\Security\KeyMaterial;
use Workspace\Factory\SecretFactory;
use WorkspaceTests\Queue\JournalEspion;

/**
 * APP_SECRET, secret racine : la clé CSRF en dérive (HKDF-SHA256) quand
 * WAFFLE_CSRF_SECRET est vide, la même dans chaque worker ; le secret du pont
 * d'authentification reste explicite. La production refuse de démarrer sans
 * secret valable.
 *
 * Les secrets sont fabriqués (str_repeat, hash) plutôt qu'écrits en clair : un
 * littéral de secret est refusé par le linter, y compris dans les tests. Partout,
 * un secret suit la règle de la bibliothèque (S-A04-07, {@see KeyMaterial::isStrong()}) :
 * la production refuse de démarrer, le développement le remplace en l'annonçant.
 */
final class SecretFactoryTest extends TestCase
{
    /** HKDF-SHA256(APP_SECRET = sha256(« k ») en hexadécimal, sel vide, info « waffle-commons/csrf/v1 », 32 octets). */
    private const string CSRF_KEY_OF_K = '6bd0297cb0b2692bae14a3292a749e1c9ca8d51694ecb95027742f7737942c5b';

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_CSRF_SECRET');
        putenv('WAFFLE_AUTH_SECRET');

        parent::tearDown();
    }

    /**
     * @param array<string, string> $values
     */
    private function config(array $values): ConfigInterface
    {
        return new class($values) implements ConfigInterface {
            /**
             * @param array<string, string> $values
             */
            public function __construct(
                private readonly array $values,
            ) {}

            #[\Override]
            public function getInt(string $key, ?int $default = null): ?int
            {
                return $default;
            }

            #[\Override]
            public function getString(string $key, ?string $default = null): ?string
            {
                return $this->values[$key] ?? $default;
            }

            #[\Override]
            public function getArray(string $key, ?array $default = null): ?array
            {
                return $default;
            }

            #[\Override]
            public function getBool(string $key, ?bool $default = null): ?bool
            {
                return $default;
            }
        };
    }

    #[Test]
    public function the_csrf_key_is_hkdf_sha256_of_app_secret(): void
    {
        $config = $this->config(['waffle.secret' => self::strong('k')]);

        // Vecteur figé : changer l'algorithme, la longueur ou le contexte invaliderait
        // tous les jetons en circulation, et doit donc être une décision explicite.
        self::assertSame(self::CSRF_KEY_OF_K, bin2hex(SecretFactory::csrf($config, Constant::ENV_DEV)));
        self::assertSame(self::CSRF_KEY_OF_K, bin2hex(SecretFactory::csrf($config, Constant::ENV_PROD)));
    }

    #[Test]
    public function every_worker_derives_the_same_csrf_key(): void
    {
        // Chaque appel tient lieu d'un worker qui démarre : la clé ne doit plus être
        // tirée au hasard, en développement comme en production.
        $config = $this->config(['waffle.secret' => self::strong('r')]);

        self::assertSame(
            SecretFactory::csrf($config, Constant::ENV_DEV),
            SecretFactory::csrf($config, Constant::ENV_DEV),
        );
        self::assertSame(
            SecretFactory::csrf($config, Constant::ENV_PROD),
            SecretFactory::csrf($config, Constant::ENV_DEV),
        );
    }

    /**
     * Deux gestionnaires tiennent lieu de deux workers, construits comme le fait
     * AppKernelFactory : avec le même APP_SECRET, un jeton émis par l'un est accepté
     * par l'autre ; une application dont l'APP_SECRET diffère le refuse.
     */
    #[Test]
    public function a_csrf_token_issued_by_one_worker_validates_on_another(): void
    {
        $config = $this->config(['waffle.secret' => self::strong('r')]);
        $issuer = new CsrfTokenManager(secret: SecretFactory::csrf($config, Constant::ENV_DEV));
        $verifier = new CsrfTokenManager(secret: SecretFactory::csrf($config, Constant::ENV_DEV));
        $otherApp = new CsrfTokenManager(secret: SecretFactory::csrf($this->config([
            'waffle.secret' => self::strong('o'),
        ]), Constant::ENV_DEV));

        $sessionId = bin2hex(random_bytes(16));
        $token = $issuer->issue('form:demo', $sessionId)->getValue();

        self::assertTrue($verifier->validate('form:demo', $sessionId, $token));
        self::assertFalse($otherApp->validate('form:demo', $sessionId, $token));
    }

    #[Test]
    public function the_csrf_key_is_never_app_secret_itself(): void
    {
        // Une « dérivation » par troncature recopierait 32 octets du secret racine.
        $root = self::strong('r') . self::strong('s');
        $key = SecretFactory::csrf($this->config(['waffle.secret' => $root]), Constant::ENV_PROD);

        self::assertSame(32, strlen($key));
        self::assertStringNotContainsString($key, $root);
    }

    #[Test]
    public function an_explicit_csrf_secret_wins_over_app_secret(): void
    {
        $explicit = self::strong('c');
        $config = $this->config([
            'waffle.secret' => self::strong('r'),
            'waffle.security.csrf.secret' => $explicit,
        ]);

        self::assertSame($explicit, SecretFactory::csrf($config, Constant::ENV_PROD));
    }

    #[Test]
    public function the_process_environment_is_read_when_the_config_keys_are_empty(): void
    {
        $config = $this->config(['waffle.secret' => '', 'waffle.security.csrf.secret' => '']);

        putenv('APP_SECRET=' . self::strong('k'));
        self::assertSame(self::CSRF_KEY_OF_K, bin2hex(SecretFactory::csrf($config, Constant::ENV_DEV)));

        $explicit = self::strong('e');
        putenv('WAFFLE_CSRF_SECRET=' . $explicit);
        self::assertSame($explicit, SecretFactory::csrf($config, Constant::ENV_PROD));
    }

    #[Test]
    public function production_refuses_a_short_explicit_csrf_secret_even_with_app_secret(): void
    {
        $config = $this->config([
            'waffle.secret' => self::strong('r'),
            'waffle.security.csrf.secret' => str_repeat('c', 20),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_CSRF_SECRET est trop faible pour la production/');

        SecretFactory::csrf($config, Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_a_short_explicit_csrf_secret_gives_way_to_app_secret(): void
    {
        // Un .env d'avant la dérivation garde WAFFLE_CSRF_SECRET=ChangeMeInProduction
        // (20 octets) : en développement, la clé dérive alors d'APP_SECRET.
        $root = self::strong('r');
        $withShort = $this->config(['waffle.secret' => $root, 'waffle.security.csrf.secret' => str_repeat('c', 20)]);
        $withoutCsrf = $this->config(['waffle.secret' => $root]);

        self::assertSame(
            SecretFactory::csrf($withoutCsrf, Constant::ENV_DEV),
            SecretFactory::csrf($withShort, Constant::ENV_DEV, new JournalEspion()),
        );
    }

    #[Test]
    public function production_refuses_an_app_secret_shorter_than_32_bytes(): void
    {
        $config = $this->config(['waffle.secret' => str_repeat('r', 31)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_SECRET est trop faible pour la production/');

        SecretFactory::csrf($config, Constant::ENV_PROD);
    }

    #[Test]
    public function production_refuses_to_boot_without_any_csrf_secret(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_SECRET.*WAFFLE_CSRF_SECRET/');

        SecretFactory::csrf($this->config([]), Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_without_any_secret_the_csrf_key_is_random_per_process(): void
    {
        $first = SecretFactory::csrf($this->config([]), Constant::ENV_DEV);

        self::assertSame(32, strlen($first));
        self::assertNotSame($first, SecretFactory::csrf($this->config([]), Constant::ENV_DEV));
    }

    #[Test]
    public function the_auth_secret_comes_from_its_config_key_then_the_environment(): void
    {
        $fromConfig = self::strong('a');
        self::assertSame($fromConfig, SecretFactory::auth($this->config([
            'waffle.auth.secret' => $fromConfig,
        ]), Constant::ENV_PROD));

        $fromEnv = self::strong('b');
        putenv('WAFFLE_AUTH_SECRET=' . $fromEnv);
        self::assertSame($fromEnv, SecretFactory::auth($this->config([
            'waffle.auth.secret' => '',
        ]), Constant::ENV_PROD));
    }

    #[Test]
    public function the_auth_secret_never_derives_from_app_secret(): void
    {
        // Les autres services du pont partagent ce secret : APP_SECRET, propre à
        // l'application, ne peut pas le remplacer.
        $config = $this->config(['waffle.secret' => str_repeat('r', 64)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/pont d\'authentification/');

        SecretFactory::auth($config, Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_without_an_auth_secret_it_is_random_per_process(): void
    {
        $first = SecretFactory::auth($this->config([]), Constant::ENV_DEV);

        self::assertSame(32, strlen($first));
        self::assertNotSame($first, SecretFactory::auth($this->config([]), Constant::ENV_DEV));
    }

    /** S-A02-02 : seuls `dev` et `test`, écrits tels quels, échappent aux garde-fous de la production. */
    public function testToutEnvironnementAutreQueDevEtTestEstLaProduction(): void
    {
        static::assertFalse(SecretFactory::isProduction(Constant::ENV_DEV));
        static::assertFalse(SecretFactory::isProduction(Constant::ENV_TEST));
        foreach ([Constant::ENV_PROD, 'staging', 'Dev', 'production', ''] as $env) {
            static::assertTrue(SecretFactory::isProduction($env), $env);
        }
    }

    #[Test]
    public function a_staging_environment_refuses_to_boot_without_an_auth_secret(): void
    {
        $this->expectException(RuntimeException::class);

        SecretFactory::auth($this->config([]), 'staging');
    }

    /**
     * S-A04-07 : en production, un secret doit avoir la forme d'un secret tiré au
     * hasard, pas seulement 32 caractères. Les valeurs refusées sont fabriquées.
     *
     * @return iterable<string, array{string}>
     */
    public static function weakSecrets(): iterable
    {
        yield '32 fois le même caractère' => [str_repeat('a', 32)];
        yield '64 fois le même caractère' => [str_repeat('a', 64)];
        yield 'ChangeMe répété' => [str_repeat('ChangeMeInProduction', 2)];
        yield 'ChangeMe répété, séparé' => ['ChangeMeInProduction-ChangeMeInProduction'];
        yield 'le marqueur de .env.example' => ['ChangeMeInProduction'];
        yield '128 bits en hexadécimal' => [bin2hex(random_bytes(16))];
        yield 'base64 de 24 octets' => [base64_encode(random_bytes(24))];
        yield 'motif répété' => [str_repeat(substr(hash('sha256', 'motif'), 0, 16), 4)];
        yield 'moins de 10 octets distincts' => [self::fewDistinctBytes()];
        yield 'un marqueur caché dans l\'hexadécimal' => [self::hiddenPlaceholder()];
    }

    #[Test]
    #[DataProvider('weakSecrets')]
    public function production_refuses_a_weak_auth_secret(string $weak): void
    {
        self::assertFalse(KeyMaterial::isStrong($weak));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_SECRET est trop faible pour la production/');

        SecretFactory::auth($this->config(['waffle.auth.secret' => $weak]), Constant::ENV_PROD);
    }

    #[Test]
    #[DataProvider('weakSecrets')]
    public function production_refuses_a_weak_csrf_or_app_secret(string $weak): void
    {
        try {
            SecretFactory::csrf($this->config(['waffle.secret' => $weak]), Constant::ENV_PROD);
            self::fail('APP_SECRET faible accepté.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('APP_SECRET est trop faible pour la production', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_CSRF_SECRET est trop faible pour la production/');

        SecretFactory::csrf($this->config([
            'waffle.secret' => self::strong(),
            'waffle.security.csrf.secret' => $weak,
        ]), Constant::ENV_PROD);
    }

    /**
     * La règle est une heuristique de forme : le refus, en français, dit ce qui est
     * vérifié, nomme la variable et jamais la valeur, sans promettre de bits.
     */
    #[Test]
    public function the_refusal_states_the_library_rule_in_french(): void
    {
        $weak = str_repeat('a', 64);

        try {
            SecretFactory::auth($this->config(['waffle.auth.secret' => $weak]), Constant::ENV_PROD);
            self::fail('Secret faible accepté.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('WAFFLE_AUTH_SECRET est trop faible pour la production', $e->getMessage());
            self::assertStringContainsString(
                'au moins 32 octets de matière de clé (une clé hexadécimale ou base64 est d\'abord décodée)',
                $e->getMessage(),
            );
            self::assertStringContainsString('10 octets distincts', $e->getMessage());
            self::assertStringContainsString('« changeme »', $e->getMessage());
            self::assertStringNotContainsString($weak, $e->getMessage());
            self::assertStringNotContainsString('bits', $e->getMessage());
        }
    }

    /**
     * Un marqueur d'exemple écrit en hexadécimal : 64 caractères, assez distincts et
     * sans motif pour l'ancienne heuristique, mais la matière décodée contient
     * « ChangeMe ». La production le refuse.
     */
    #[Test]
    public function production_refuses_a_placeholder_hidden_in_hex(): void
    {
        $hidden = self::hiddenPlaceholder();

        self::assertSame(64, strlen($hidden));
        self::assertFalse(KeyMaterial::isStrong($hidden));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_CSRF_SECRET est trop faible pour la production/');

        SecretFactory::csrf($this->config([
            'waffle.secret' => self::strong(),
            'waffle.security.csrf.secret' => $hidden,
        ]), Constant::ENV_PROD);
    }

    /**
     * S-A04-07 : en développement, un WAFFLE_CSRF_SECRET de 32 caractères ou plus que
     * la règle refuse ne tue plus le démarrage (CsrfTokenManager le refuserait) : la
     * clé dérive d'APP_SECRET, ou à défaut est aléatoire, et un avertissement en
     * français nomme la variable, jamais la valeur.
     *
     * @return iterable<string, array{string}>
     */
    public static function weakLongSecrets(): iterable
    {
        yield '40 fois le même caractère' => [str_repeat('c', 40)];
        yield 'ChangeMe répété' => [str_repeat('ChangeMeInProduction', 2)];
        yield 'un marqueur caché dans l\'hexadécimal' => [self::hiddenPlaceholder()];
    }

    #[Test]
    #[DataProvider('weakLongSecrets')]
    public function outside_production_a_weak_csrf_secret_falls_back_with_a_french_warning(string $weak): void
    {
        $journal = new JournalEspion();
        $root = self::strong('r');
        $withWeak = $this->config(['waffle.secret' => $root, 'waffle.security.csrf.secret' => $weak]);

        $key = SecretFactory::csrf($withWeak, Constant::ENV_DEV, $journal);

        self::assertSame(SecretFactory::csrf($this->config(['waffle.secret' => $root]), Constant::ENV_DEV), $key);
        self::assertInstanceOf(CsrfTokenManager::class, new CsrfTokenManager(secret: $key));
        self::assertFrenchWarning($journal, 'WAFFLE_CSRF_SECRET', $weak);

        // Sans APP_SECRET valable, la clé est tirée au hasard : le démarrage continue.
        $alone = new JournalEspion();
        $random = SecretFactory::csrf(
            $this->config(['waffle.security.csrf.secret' => $weak]),
            Constant::ENV_TEST,
            $alone,
        );
        self::assertSame(32, strlen($random));
        self::assertNotSame($weak, $random);
        self::assertInstanceOf(CsrfTokenManager::class, new CsrfTokenManager(secret: $random));
        self::assertFrenchWarning($alone, 'WAFFLE_CSRF_SECRET', $weak);
    }

    /** Un APP_SECRET que la règle refuse cède lui aussi au hasard hors production, annoncé. */
    #[Test]
    public function outside_production_a_weak_app_secret_falls_back_with_a_french_warning(): void
    {
        $journal = new JournalEspion();
        $weak = str_repeat('k', 64);

        $first = SecretFactory::csrf($this->config(['waffle.secret' => $weak]), Constant::ENV_DEV, $journal);

        self::assertNotSame($first, SecretFactory::csrf(
            $this->config(['waffle.secret' => $weak]),
            Constant::ENV_DEV,
            new JournalEspion(),
        ));
        self::assertFrenchWarning($journal, 'APP_SECRET', $weak);
    }

    /** Le secret du pont, refusé par la règle, cède au hasard hors production, annoncé. */
    #[Test]
    #[DataProvider('weakLongSecrets')]
    public function outside_production_a_weak_auth_secret_falls_back_with_a_french_warning(string $weak): void
    {
        $journal = new JournalEspion();

        $secret = SecretFactory::auth($this->config(['waffle.auth.secret' => $weak]), Constant::ENV_DEV, $journal);

        self::assertNotSame($weak, $secret);
        self::assertSame(32, strlen($secret));
        self::assertTrue(KeyMaterial::isStrong($secret));
        self::assertFrenchWarning($journal, 'WAFFLE_AUTH_SECRET', $weak);
    }

    /** Un secret absent n'est pas un secret refusé : le repli hors production reste silencieux. */
    #[Test]
    public function outside_production_an_absent_secret_falls_back_silently(): void
    {
        $journal = new JournalEspion();

        SecretFactory::csrf($this->config([]), Constant::ENV_DEV, $journal);
        SecretFactory::auth($this->config([]), Constant::ENV_DEV, $journal);

        self::assertSame([], $journal->entries);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strongSecrets(): iterable
    {
        yield 'openssl rand -hex 32' => [bin2hex(random_bytes(32))];
        yield 'openssl rand -base64 32' => [base64_encode(random_bytes(32))];
        yield 'base64url sans remplissage' => [rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')];
    }

    #[Test]
    #[DataProvider('strongSecrets')]
    public function production_accepts_a_generated_secret(string $strong): void
    {
        self::assertTrue(KeyMaterial::isStrong($strong));
        self::assertSame($strong, SecretFactory::auth($this->config([
            'waffle.auth.secret' => $strong,
        ]), Constant::ENV_PROD));
        self::assertSame(
            32,
            strlen(SecretFactory::csrf($this->config(['waffle.secret' => $strong]), Constant::ENV_PROD)),
        );
    }

    /** Hors production, un secret qui suit la règle est gardé tel quel. */
    #[Test]
    public function outside_production_a_strong_secret_is_kept(): void
    {
        $journal = new JournalEspion();
        $strong = bin2hex(random_bytes(32));

        self::assertSame($strong, SecretFactory::auth(
            $this->config([
                'waffle.auth.secret' => $strong,
            ]),
            Constant::ENV_DEV,
            $journal,
        ));
        self::assertSame($strong, SecretFactory::csrf(
            $this->config([
                'waffle.security.csrf.secret' => $strong,
            ]),
            Constant::ENV_DEV,
            $journal,
        ));
        self::assertSame([], $journal->entries);
    }

    /** Un secret fort et déterministe : 64 caractères hexadécimaux, sans motif. */
    private static function strong(string $seed = 'secret'): string
    {
        return hash('sha256', $seed);
    }

    /** 32 octets d'au plus 9 valeurs distinctes, sans motif répété, écrits en hexadécimal. */
    private static function fewDistinctBytes(): string
    {
        $bytes = '';
        foreach (str_split(hash('sha256', 'peu distincts', true)) as $byte) {
            $bytes .= chr(ord('a') + (ord($byte) % 9));
        }

        return bin2hex($bytes);
    }

    /** « ChangeMe » entouré d'octets tirés d'un hachage : 32 octets, 64 caractères hexadécimaux. */
    private static function hiddenPlaceholder(): string
    {
        $noise = hash('sha256', 'bruit', true);

        return bin2hex(substr($noise, 0, 12) . 'ChangeMe' . substr($noise, 12, 12));
    }

    /** Un seul avertissement, en français, qui nomme la variable et jamais la valeur. */
    private static function assertFrenchWarning(JournalEspion $journal, string $variable, string $value): void
    {
        $entry = $journal->entries[0] ?? null;
        self::assertCount(1, $journal->entries);
        self::assertNotNull($entry);
        [$level, $message] = $entry;
        self::assertSame('warning', $level);
        self::assertStringContainsString($variable . ' est ignoré hors production', $message);
        self::assertStringContainsString('octets de matière de clé', $message);
        self::assertStringNotContainsString($value, $message);
    }
}
