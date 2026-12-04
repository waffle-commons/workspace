<?php

declare(strict_types=1);

namespace WorkspaceTests\Smoke;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Workspace\Factory\SecretFactory;

use function dirname;
use function file_get_contents;

/**
 * S-A04-03 : le README dit à un pair du pont comment dériver les clés du workspace. Ses
 * contextes HKDF sont ceux de SecretFactory, à l'octet près : en changer un sans le
 * README laisserait un pair dériver une clé que le workspace refuse.
 */
final class ReadmeBridgeInteropTest extends TestCase
{
    #[Test]
    public function the_readme_documents_the_bridge_interop(): void
    {
        $readme = file_get_contents(dirname(__DIR__, 3) . '/README.md');
        self::assertIsString($readme);

        self::assertStringContainsString('### Bridge interop', $readme);
        self::assertStringContainsString("hash_hkdf('sha256', \$secret, 32, \$label)", $readme);
        foreach ([
            SecretFactory::AUTH_ASSERTION_KEY_INFO,
            SecretFactory::AUTH_JWT_KEY_INFO,
            SecretFactory::AUTH_OAUTH_TRANSACTION_KEY_INFO,
            SecretFactory::CSRF_KEY_INFO,
        ] as $label) {
            self::assertStringContainsString('`' . $label . '`', $readme);
        }

        // Le pair qui garde le secret brut échoue, la surcharge explicite, et l'absence de drapeau.
        self::assertStringContainsString('signs or verifies with the raw secret', $readme);
        self::assertStringContainsString('WAFFLE_AUTH_ASSERTION_SECRET', $readme);
        self::assertStringContainsString('**no legacy flag**', $readme);
    }
}
