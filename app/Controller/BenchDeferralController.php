<?php

declare(strict_types=1);

namespace Workspace\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Async\DeferredTaskRunner;
use Waffle\Commons\Contracts\Async\TaskRunnerInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Commons\Utils\Exception\ValidationException;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;
use Workspace\Bench\CpuBoundTask;

/**
 * La route de mesure SPK-01 (beta8, verdict « go, mesuré » du 2026-12-05) : le coût d'une tâche différée et le
 * débit avec et sans déferralisation, sur l'image de production (bench/k6/scenarios/spk01-deferral.js).
 *
 * `GET /bench/defer?mode=deferred|inline|none&tasks=N&rounds=R&work=W`
 *  - `deferred` met N tâches en file ({@see CpuBoundTask}) : elles s'exécutent après l'émission de la réponse,
 *    sur TerminateEvent, et chacune remet en file la suivante jusqu'à R tours ; N × R tâches en tout.
 *  - `inline` fait le même travail (N × R fois W empreintes) avant de répondre ;
 *  - `none` répond sans travail : la référence.
 *
 * Bornes, celles du runner : N × R ≤ DEFAULT_BUDGET (64), son plafond de tâches acceptées par requête, tous
 * tours compris, et R ≤ MAX_ROUNDS (8) ; plus N × R × W ≤ 2 000 000 empreintes (environ une seconde de
 * processeur). Fermée hors des piles mesurées : sans `waffle.bench.routes` (config/app_bench.yaml,
 * APP_ENV=bench), elle répond 404.
 */
#[Route(path: '/bench', name: 'bench_')]
final class BenchDeferralController extends BaseController
{
    public const int MAX_WORK = 100_000;

    public const int MAX_TOTAL_WORK = 2_000_000;

    /** @var list<string> */
    public const array MODES = ['deferred', 'inline', 'none'];

    /**
     * @throws RenderingException
     * @throws RouteNotFoundException Hors des piles mesurées.
     * @throws ValidationException Un paramètre hors de ses bornes.
     */
    #[Route(path: 'defer', methods: [Routing::METHOD_GET], name: 'defer')]
    #[PublicAccess]
    public function defer(
        ServerRequestInterface $request,
        TaskRunnerInterface $runner,
        ConfigInterface $config,
    ): ResponseInterface {
        if ($config->getBool('waffle.bench.routes') !== true) {
            throw new RouteNotFoundException();
        }

        $mode = self::mode($request);
        $tasks = self::integer($request, 'tasks', 16, 0, DeferredTaskRunner::DEFAULT_BUDGET);
        $rounds = self::integer($request, 'rounds', 1, 1, DeferredTaskRunner::MAX_ROUNDS);
        $work = self::integer($request, 'work', 1_000, 0, self::MAX_WORK);
        if (($tasks * $rounds) > DeferredTaskRunner::DEFAULT_BUDGET) {
            throw new ValidationException(sprintf(
                'tasks × rounds dépasse le budget du runner (%d tâches par requête).',
                DeferredTaskRunner::DEFAULT_BUDGET,
            ));
        }
        if (($tasks * $rounds * $work) > self::MAX_TOTAL_WORK) {
            throw new ValidationException(sprintf(
                'tasks × rounds × work dépasse %d empreintes.',
                self::MAX_TOTAL_WORK,
            ));
        }

        $digest = null;
        if ($mode === 'deferred') {
            for ($i = 0; $i < $tasks; ++$i) {
                $runner->defer(new CpuBoundTask($runner, $work, $rounds));
            }
        }
        if ($mode === 'inline') {
            for ($i = 0; $i < ($tasks * $rounds); ++$i) {
                $digest = CpuBoundTask::burn($work);
            }
        }

        return $this->jsonResponse(data: [
            'mode' => $mode,
            'tasks' => $tasks,
            'rounds' => $rounds,
            'work' => $work,
            'pending' => $runner->pending(),
            'digest' => $digest,
        ]);
    }

    /** @throws ValidationException */
    private static function mode(ServerRequestInterface $request): string
    {
        $raw = $request->getQueryParams()['mode'] ?? 'deferred';
        if (!is_string($raw) || !in_array($raw, self::MODES, true)) {
            throw new ValidationException('mode : deferred, inline ou none.');
        }

        return $raw;
    }

    /** @throws ValidationException */
    private static function integer(
        ServerRequestInterface $request,
        string $name,
        int $default,
        int $min,
        int $max,
    ): int {
        $raw = $request->getQueryParams()[$name] ?? null;
        if ($raw === null) {
            return $default;
        }
        if (!is_string($raw) || preg_match('/^\d{1,9}$/', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
            throw new ValidationException(sprintf('%s : un entier entre %d et %d est attendu.', $name, $min, $max));
        }

        return (int) $raw;
    }
}
