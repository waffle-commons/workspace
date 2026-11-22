<?php

declare(strict_types=1);

namespace WorkspaceTests\Service;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\Client\AuthenticatedSettlingClient;
use Waffle\Commons\Auth\Credential\AssertionCredentialsProvider;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Auth\Uab\AuthBridgeSigner;
use Waffle\Commons\Contracts\Auth\Constant;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Workspace\Factory\AppKernelFactory;
use Workspace\Service\ProxyService;
use WorkspaceTests\Fixture\RecordingSettlingClient;

/**
 * Chemin des identifiants du proxy, sans réseau : le ProxyService relaie vers
 * `http://legacy-backend:80` à travers le décorateur d'identifiants câblé avec
 * la liste blanche de l'AppKernelFactory. Le pont lit un hôte nu comme https
 * sur 443 : sans l'opt-in http explicite, chaque requête relayée lèverait
 * InsecureCredentialTransportException (500).
 */
final class ProxyServiceTest extends TestCase
{
    private RecordingSettlingClient $transport;

    private SecurityContext $context;

    private ProxyService $proxy;

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new RecordingSettlingClient();
        $this->context = new SecurityContext();
        $this->proxy = new ProxyService(new AuthenticatedSettlingClient($this->transport, [
            new AssertionCredentialsProvider(
                signer: new AuthBridgeSigner(random_bytes(32)),
                context: $this->context,
                allowedHosts: AppKernelFactory::LEGACY_BACKEND_CREDENTIAL_HOSTS,
            ),
        ]));
    }

    public function testAnAuthenticatedRequestReachesTheLegacyBackendWithItsAssertion(): void
    {
        $this->context->authenticate(
            new UserIdentity(subject: 'alice', email: 'alice@waffle.dev', roles: ['ROLE_USER']),
            '203.0.113.7',
        );

        $response = $this->proxy->passThrough($this->incoming());

        static::assertSame(200, $response->getStatusCode());
        $sent = $this->onlySentRequest();
        static::assertSame('http', $sent->getUri()->getScheme());
        static::assertSame('legacy-backend', $sent->getUri()->getHost());
        static::assertSame('/legacy/orders', $sent->getUri()->getPath());
        static::assertNotSame('', $sent->getHeaderLine(Constant::ASSERTION_HEADER));
        static::assertSame('203.0.113.7', $sent->getHeaderLine('X-Forwarded-For'));
    }

    public function testAnAnonymousRequestIsRelayedWithoutAssertion(): void
    {
        $response = $this->proxy->passThrough($this->incoming());

        static::assertSame(200, $response->getStatusCode());
        static::assertFalse($this->onlySentRequest()->hasHeader(Constant::ASSERTION_HEADER));
    }

    /** La requête unique qu'a reçue le transport factice. */
    private function onlySentRequest(): RequestInterface
    {
        $requests = $this->transport->requests;
        static::assertCount(1, $requests);
        $sent = $requests[0] ?? null;
        static::assertInstanceOf(RequestInterface::class, $sent);

        return $sent;
    }

    private function incoming(): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/legacy/orders', [
            'REMOTE_ADDR' => '203.0.113.7',
        ]);
    }
}
