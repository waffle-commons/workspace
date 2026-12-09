<?php

declare(strict_types=1);

namespace Workspace\Bench;

use Waffle\Commons\Contracts\Async\DeferredTaskInterface;
use Waffle\Commons\Contracts\Async\TaskRunnerInterface;

/**
 * Tâche de mesure SPK-01 : un travail processeur de coût connu, puis, tant que sa profondeur reste sous
 * `$rounds`, la mise en file de la tâche suivante (un tour de vidage de plus du runner).
 *
 * Le travail : `$work` empreintes SHA-256 enchaînées, un calcul déterministe sans entrée-sortie. Le coût
 * d'une tâche différée se lit alors par différence de débit entre les modes `deferred`, `inline` et `none`
 * de {@see \Workspace\Controller\BenchDeferralController}.
 */
final readonly class CpuBoundTask implements DeferredTaskInterface
{
    public function __construct(
        private TaskRunnerInterface $runner,
        private int $work,
        private int $rounds,
        private int $depth = 1,
    ) {}

    #[\Override]
    public function run(): void
    {
        self::burn($this->work);

        if ($this->depth < $this->rounds) {
            $this->runner->defer(new self($this->runner, $this->work, $this->rounds, $this->depth + 1));
        }
    }

    #[\Override]
    public function name(): string
    {
        return 'workspace.bench.cpu-bound';
    }

    /**
     * `$work` empreintes SHA-256 enchaînées ; l'empreinte finale prouve que le calcul a eu lieu.
     */
    public static function burn(int $work): string
    {
        $digest = 'spk-01';
        for ($i = 0; $i < $work; ++$i) {
            $digest = hash('sha256', $digest);
        }

        return $digest;
    }
}
