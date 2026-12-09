<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;
use Workspace\Factory\AppKernelFactory;

/**
 * Garde fail-closed : `APP_ENV=prod` combiné à `APP_DEBUG=true` doit refuser
 * de démarrer (audit sécurité Beta6 AXE2 [FIX-01] #11). Un débogueur actif en
 * production exposerait des traces via `JsonErrorRenderer` — même discipline
 * que les gardes existantes sur les secrets CSRF / du pont d'authentification
 * dans la même fabrique.
 */
final class AppKernelFactoryTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Constantes de boot normalement définies par public/index.php.
        if (!defined('APP_ROOT')) {
            define('APP_ROOT', dirname(__DIR__, 3));
        }
        if (!defined('APP_CONFIG')) {
            define('APP_CONFIG', 'config');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_CSRF_SECRET');
        putenv('WAFFLE_AUTH_SECRET');
        putenv('WAFFLE_CONNECTION_TRACKER');

        parent::tearDown();
    }

    /** Le traceur de connexions du soak [STAB-01] : seulement sur une valeur vraie, absent par défaut. */
    #[DataProvider('trackerSwitch')]
    public function testLeTraceurDeConnexionsSuitWaffleConnectionTracker(?string $value, bool $expected): void
    {
        putenv($value === null ? 'WAFFLE_CONNECTION_TRACKER' : 'WAFFLE_CONNECTION_TRACKER=' . $value);

        static::assertSame($expected, AppKernelFactory::connectionTrackerEnabled());
    }

    /**
     * @return iterable<string, array{0: ?string, 1: bool}>
     */
    public static function trackerSwitch(): iterable
    {
        yield 'absent' => [null, false];
        yield 'vide' => ['', false];
        yield '0' => ['0', false];
        yield 'off' => ['off', false];
        yield '1' => ['1', true];
        yield 'true' => ['true', true];
        yield 'on' => ['on', true];
    }

    /** En production, le traceur n'est enregistré que si le soak le demande. */
    public function testEnProductionLeTraceurNEstEnregistreQueSurDemande(): void
    {
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_CSRF_SECRET=');

        $without = AppKernelFactory::create(env: 'prod', debug: false);
        putenv('WAFFLE_CONNECTION_TRACKER=1');
        $with = AppKernelFactory::create(env: 'prod', debug: false);

        static::assertFalse($without->container->has(ConnectionTrackerInterface::class));
        static::assertTrue($with->container->has(ConnectionTrackerInterface::class));
    }

    public function testProdWithDebugTrueThrowsFailClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG=true n\'est admis qu\'avec APP_ENV=dev ou test');

        AppKernelFactory::create(env: 'prod', debug: true);
    }

    /** S-A02-02 : tout environnement autre que dev et test reçoit les garde-fous de la production. */
    public function testUnEnvironnementInconnuAvecLeDebugRefuseLeDemarrage(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG=true n\'est admis qu\'avec APP_ENV=dev ou test');

        AppKernelFactory::create(env: 'staging', debug: true);
    }

    #[DataProvider('safeCombinations')]
    public function testOtherCombinationsStillBootTheKernel(string $env, bool $debug): void
    {
        $kernel = AppKernelFactory::create(env: $env, debug: $debug);

        static::assertInstanceOf(KernelInterface::class, $kernel);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function safeCombinations(): iterable
    {
        yield 'dev + debug on' => ['dev', true];
        yield 'dev + debug off' => ['dev', false];
    }

    /**
     * La production démarre sur APP_SECRET, dont dérive la clé CSRF, et le secret du
     * pont. Les secrets sont fournis ici : le test dépendait d'un `.env` local, absent
     * de la CI. WAFFLE_CSRF_SECRET est vidé pour l'emporter sur celui du `.env` (le
     * processus prime) et emprunter la dérivation.
     */
    public function testProdWithDebugOffBootsOnAppSecretAndTheAuthSecret(): void
    {
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_CSRF_SECRET=');

        $kernel = AppKernelFactory::create(env: 'prod', debug: false);

        static::assertInstanceOf(KernelInterface::class, $kernel);
    }

    /**
     * FIX-01 (audit Beta6): a malformed config YAML must not blow through
     * kernel boot as an uncaught exception — AppKernelFactory::create() now
     * catches InvalidConfigurationException and retries with
     * Failsafe::ENABLED. config/app.yaml is the app's real, git-tracked
     * config (this app has no isolated test fixture the way skeleton does)
     * — corrupted here and restored in `finally`, never left invalid even if
     * the assertion itself fails.
     */
    public function testFallsBackToFailsafeWhenConfigIsMalformed(): void
    {
        $configPath = APP_ROOT . '/' . APP_CONFIG . '/app.yaml';
        $original = file_get_contents($configPath);
        static::assertIsString($original);

        file_put_contents($configPath, "waffle:\n  invalid: [ unclosed sequence\n");

        try {
            $kernel = AppKernelFactory::create(env: 'dev', debug: true);

            static::assertInstanceOf(KernelInterface::class, $kernel);
        } finally {
            file_put_contents($configPath, $original);
        }
    }

    /**
     * Hors dev et test, une configuration illisible refuse le démarrage : le repli
     * Failsafe écarte TOUTE la configuration (hôtes de confiance, liste blanche CORS,
     * niveau du SecureContainer, secrets), et un worker de production servirait alors
     * une application dégradée. Les secrets sont fournis : le refus vient bien de la
     * configuration, pas d'un secret manquant. config/app.yaml est restauré dans
     * `finally`, comme ci-dessus.
     *
     * @return iterable<string, array{string}>
     */
    public static function productionEnvironments(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'un environnement inconnu' => ['staging'];
    }

    #[DataProvider('productionEnvironments')]
    public function testEnProductionUneConfigurationIllisibleRefuseLeDemarrage(string $env): void
    {
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));

        $configPath = APP_ROOT . '/' . APP_CONFIG . '/app.yaml';
        $original = file_get_contents($configPath);
        static::assertIsString($original);

        file_put_contents($configPath, "waffle:\n  invalid: [ unclosed sequence\n");

        try {
            AppKernelFactory::create(env: $env, debug: false);
            static::fail('Une configuration illisible a démarré un kernel de production.');
        } catch (RuntimeException $e) {
            static::assertStringContainsString('Configuration invalide en production', $e->getMessage());
            static::assertInstanceOf(InvalidConfigurationException::class, $e->getPrevious());
        } finally {
            file_put_contents($configPath, $original);
        }
    }
}
