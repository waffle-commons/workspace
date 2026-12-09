<?php

declare(strict_types=1);

namespace WorkspaceTests\Bench;

use PHPUnit\Framework\TestCase;
use Waffle\Commons\Async\DeferredTaskRunner;
use Workspace\Bench\CpuBoundTask;

use function hash;

/**
 * La tâche de mesure SPK-01 : un travail déterministe, et la remise en file de la suivante tant que sa
 * profondeur reste sous le nombre de tours demandé.
 */
final class CpuBoundTaskTest extends TestCase
{
    public function testLeTravailEstUneChaineDEmpreintesDeterministe(): void
    {
        static::assertSame('spk-01', CpuBoundTask::burn(0));
        static::assertSame(hash('sha256', hash('sha256', 'spk-01')), CpuBoundTask::burn(2));
    }

    public function testLaTacheRemetSaSuivanteEnFileJusquAuDernierTour(): void
    {
        $runner = new DeferredTaskRunner();

        new CpuBoundTask($runner, work: 1, rounds: 3, depth: 2)->run();
        static::assertSame(1, $runner->pending());

        new CpuBoundTask($runner, work: 1, rounds: 3, depth: 3)->run();
        static::assertSame(1, $runner->pending());
    }

    public function testUnSeulTourNeRemetRienEnFile(): void
    {
        $runner = new DeferredTaskRunner();

        $task = new CpuBoundTask($runner, work: 1, rounds: 1);
        $task->run();

        static::assertSame(0, $runner->pending());
        static::assertSame('workspace.bench.cpu-bound', $task->name());
    }
}
