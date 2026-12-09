<?php

declare(strict_types=1);

namespace WorkspaceTests\WebAuthn;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Workspace\Controller\WebAuthnDemoController;
use Workspace\Factory\AppKernelFactory;
use Workspace\Factory\WebAuthnFactory;
use Workspace\WebAuthn\CacheSharedStore;
use Workspace\WebAuthn\SharedCredentialRepository;
use Workspace\WebAuthn\SharedRegistrationStore;
use WorkspaceTests\Fixture\ArrayConfig;
use WorkspaceTests\Fixture\RecordingRegistrationStore;
use WorkspaceTests\Fixture\TestRedis;

use function define;
use function defined;
use function dirname;

/**
 * Les cérémonies WebAuthn servies par le kernel réel, pile de middlewares comprise
 * (S-W1-03, S-WA-02). Le kernel est réinitialisé entre deux requêtes, comme dans le
 * worker : une cérémonie commencée à une requête doit être retrouvée à la suivante.
 * Le pont d'authentification passe avant le routage : il ne doit jamais prendre la
 * fin d'enrôlement pour une connexion.
 *
 * Le stockage du kernel câblé est le Redis du cache, sous l'espace de clés de test
 * `waffle:test:<aléa>:` imposé par tests/bootstrap.php : jamais les clés de
 * l'application.
 */
final class WebAuthnRoutesTest extends TestCase
{
    private const string BODY = '{"id":"inconnu","type":"public-key"}';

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

    public function testRegisterFinishAtteintLeControleurApresRegisterStartPuisRefuseLeRejeu(): void
    {
        [$kernel, $spy] = self::kernelWithRecordedRegistrations();

        $started = self::post($kernel, '/webauthn/register/start', [], '');
        static::assertSame(200, $started->getStatusCode());
        $ceremonyId = self::ceremonyId($started);
        $kernel->reset();

        // Une attestation fabriquée : la cérémonie la refuse (422 du contrôleur), ce qui
        // prouve que la requête a atteint le contrôleur au lieu d'être prise par le pont
        // d'authentification pour une connexion (401). Le relevé prouve que le refus vient
        // de l'attestation : les options gardées par register/start ont été retrouvées
        // après le reset, donc consommées.
        $finished = self::post(
            $kernel,
            '/webauthn/register/finish',
            [WebAuthnDemoController::REGISTRATION_HEADER => $ceremonyId],
            self::BODY,
        );

        static::assertSame(422, $finished->getStatusCode());
        static::assertSame([true], $spy->found);
        $kernel->reset();

        // Rejeu : la même cérémonie est désormais inconnue, les options ne reviennent pas.
        $replayed = self::post(
            $kernel,
            '/webauthn/register/finish',
            [WebAuthnDemoController::REGISTRATION_HEADER => $ceremonyId],
            self::BODY,
        );

        static::assertSame(422, $replayed->getStatusCode());
        static::assertSame([true, false], $spy->found);
        static::assertStringContainsString('Unknown or expired', (string) $replayed->getBody());

        $kernel->reset();
    }

    public function testRegisterFinishSansRegisterStartEstUneCeremonieInconnue(): void
    {
        [$kernel, $spy] = self::kernelWithRecordedRegistrations();

        $finished = self::post(
            $kernel,
            '/webauthn/register/finish',
            [WebAuthnDemoController::REGISTRATION_HEADER => '0123456789abcdef0123456789abcdef'],
            self::BODY,
        );

        static::assertSame(422, $finished->getStatusCode());
        static::assertSame([false], $spy->found);

        $kernel->reset();
    }

    public function testLEnTeteDeConnexionChoisitToujoursLAuthenticatorWebAuthn(): void
    {
        $kernel = self::kernel();

        $response = self::post(
            $kernel,
            '/webauthn/register/finish',
            [AuthConstant::WEBAUTHN_CEREMONY_HEADER => '0123456789abcdef0123456789abcdef'],
            '{"id":"inconnu"}',
        );

        // Une cérémonie de connexion inconnue reste refusée par le pont, avant le routage.
        static::assertSame(401, $response->getStatusCode());

        $kernel->reset();
    }

    /**
     * Le kernel tel que câblé (sans magasin substitué) : register/start garde les
     * options dans Redis, sous l'espace de clés de test ; register/finish les y
     * consomme après le reset, puis le rejeu ne les retrouve plus.
     */
    public function testLeKernelCableGardeLaCeremonieDansRedisEntreDeuxRequetes(): void
    {
        TestRedis::liveDsnOrSkip();
        $namespace = getenv(TestRedis::NAMESPACE_ENV);
        static::assertIsString($namespace);
        $kernel = self::kernel();

        $ceremonyId = self::ceremonyId(self::post($kernel, '/webauthn/register/start', [], ''));
        $key = $namespace . 'waffle:webauthn:registration_' . $ceremonyId;
        static::assertContains($key, TestRedis::keys($namespace));
        $kernel->reset();

        $finished = self::post(
            $kernel,
            '/webauthn/register/finish',
            [WebAuthnDemoController::REGISTRATION_HEADER => $ceremonyId],
            self::BODY,
        );
        static::assertSame(422, $finished->getStatusCode());
        static::assertStringNotContainsString('Unknown or expired', (string) $finished->getBody());
        static::assertNotContains($key, TestRedis::keys($namespace));
        $kernel->reset();

        $replayed = self::post(
            $kernel,
            '/webauthn/register/finish',
            [WebAuthnDemoController::REGISTRATION_HEADER => $ceremonyId],
            self::BODY,
        );
        static::assertSame(422, $replayed->getStatusCode());
        static::assertStringContainsString('Unknown or expired', (string) $replayed->getBody());

        $kernel->reset();
    }

    /** La connexion aussi : le défi de login/start est gardé dans Redis, à usage unique. */
    public function testLeDefiDeConnexionEstGardeDansRedis(): void
    {
        TestRedis::liveDsnOrSkip();
        $namespace = getenv(TestRedis::NAMESPACE_ENV);
        static::assertIsString($namespace);
        $kernel = self::kernel();

        $started = self::post($kernel, '/webauthn/login/start', [], '');
        static::assertSame(200, $started->getStatusCode());
        $ceremonyId = self::ceremonyId($started);
        static::assertContains($namespace . 'waffle:webauthn:challenge_' . $ceremonyId, TestRedis::keys($namespace));

        $kernel->reset();
    }

    private static function kernel(): KernelInterface
    {
        return AppKernelFactory::create(env: Constant::ENV_TEST);
    }

    /**
     * Le kernel réel dont l'enrôlement garde ses options dans un magasin en mémoire
     * propre au test, et dont la cérémonie les relit à travers un magasin espion. Les
     * deux sont posés avant configure(), avant que le conteneur ne se verrouille
     * ([CARRY-04]) : register/start écrit dans le magasin que register/finish lit.
     *
     * @return array{KernelInterface, RecordingRegistrationStore}
     */
    private static function kernelWithRecordedRegistrations(): array
    {
        $kernel = self::kernel();

        $store = new CacheSharedStore(new ArrayCache());
        $registrations = new SharedRegistrationStore($store);
        $spy = new RecordingRegistrationStore($registrations);
        $kernel->container->set(SharedRegistrationStore::class, $registrations);
        $kernel->container->set(
            WebAuthnCeremony::class,
            new WebAuthnCeremony(
                WebAuthnFactory::verifier(new ArrayConfig([])),
                new SharedCredentialRepository($store),
                $spy,
            ),
        );
        $kernel->configure();

        return [$kernel, $spy];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function post(KernelInterface $kernel, string $path, array $headers, string $body): ResponseInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest('POST', 'https://localhost' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream($body));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $kernel->handle($request);
    }

    private static function ceremonyId(ResponseInterface $response): string
    {
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        static::assertIsArray($payload);
        $ceremonyId = $payload['ceremony_id'] ?? null;
        static::assertIsString($ceremonyId);

        return $ceremonyId;
    }
}
