<?php

declare(strict_types=1);

namespace Workspace\Factory;

/**
 * La règle d'accès à `/waffle-metrics` et au rapport détaillé de `/readyz` (S-A01-08),
 * résolue une fois au démarrage par {@see MetricsFactory::access()} : le jeton porteur,
 * déjà jugé par la règle des clés (S-A04-07), et les adresses TCP admises.
 */
final readonly class MetricsAccess
{
    /**
     * @param list<string> $allowedIps
     */
    public function __construct(
        #[\SensitiveParameter]
        public ?string $token,
        public array $allowedIps,
    ) {}

    /**
     * Jamais le jeton dans un var_dump() ou un print_r() : seulement s'il est renseigné.
     *
     * @return array{jetonRenseigne: bool, allowedIps: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['jetonRenseigne' => $this->token !== null, 'allowedIps' => $this->allowedIps];
    }
}
