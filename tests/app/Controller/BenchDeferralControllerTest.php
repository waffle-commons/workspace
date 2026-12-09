<?php

declare(strict_types=1);

namespace WorkspaceTests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Async\DeferredTaskRunner;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Utils\Exception\ValidationException;
use Workspace\Bench\CpuBoundTask;
use Workspace\Controller\BenchDeferralController;
use WorkspaceTests\Fixture\ArrayConfig;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * La route de mesure SPK-01 (`GET /bench/defer`) : fermée hors des piles mesurées, bornée par le budget du
 * runner (64 tâches par requête, tous tours compris), et ses trois modes font le travail annoncé.
 */
final class BenchDeferralControllerTest extends TestCase
{
    private DeferredTaskRunner $runner;

    #[\Override]
    protected function setUp(): void
    {
        $this->runner = new DeferredTaskRunner();
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    private function call(array $query, bool $open = true): ResponseInterface
    {
        $controller = new BenchDeferralController();
        $controller->setResponseFactory(new ResponseFactory());
        $request = new ServerRequestFactory()
            ->createServerRequest('GET', '/bench/defer')
            ->withQueryParams($query);

        return $controller->defer($request, $this->runner, new ArrayConfig(['waffle.bench.routes' => $open]));
    }

    /**
     * @return array<string, scalar|null>
     */
    private static function body(ResponseInterface $response): array
    {
        /** @var array<string, scalar|null> $body */
        $body = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        static::assertSame(200, $response->getStatusCode());

        return $body;
    }

    public function testFermeeHorsDesPilesMesurees(): void
    {
        $this->expectException(RouteNotFoundException::class);

        $this->call([], open: false);
    }

    public function testLeModeDiffereMetEnFileLesTachesEtLesToursSuivent(): void
    {
        $body = self::body($this->call(['tasks' => '4', 'rounds' => '2', 'work' => '3']));

        static::assertSame('deferred', $body['mode']);
        static::assertSame(4, $body['pending']);
        static::assertNull($body['digest']);

        // Premier tour : les 4 tâches, qui remettent chacune leur suivante en file ; second tour : les 4 suivantes.
        $this->runner->run();
        static::assertSame(0, $this->runner->pending());
    }

    public function testLeModeEnLigneFaitLeTravailAvantDeRepondre(): void
    {
        $body = self::body($this->call(['mode' => 'inline', 'tasks' => '2', 'work' => '5']));

        static::assertSame(0, $body['pending']);
        static::assertSame(CpuBoundTask::burn(5), $body['digest']);
    }

    public function testLeModeSansTravailEstLaReference(): void
    {
        $body = self::body($this->call(['mode' => 'none']));

        static::assertSame(
            ['mode' => 'none', 'tasks' => 16, 'rounds' => 1, 'work' => 1000, 'pending' => 0, 'digest' => null],
            $body,
        );
    }

    public function testLeBudgetDuRunnerEstAtteignableSansLeDepasser(): void
    {
        $body = self::body($this->call(['tasks' => '32', 'rounds' => '2', 'work' => '0']));

        static::assertSame(32, $body['pending']);
        $this->runner->run();
        static::assertSame(0, $this->runner->pending());
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    #[DataProvider('outOfBounds')]
    public function testUnParametreHorsBornesEstRefuse(array $query): void
    {
        $this->expectException(ValidationException::class);

        $this->call($query);
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>}>
     */
    public static function outOfBounds(): iterable
    {
        yield 'mode inconnu' => [['mode' => 'later']];
        yield 'mode en tableau' => [['mode' => ['deferred']]];
        yield 'tasks négatif' => [['tasks' => '-1']];
        yield 'tasks non entier' => [['tasks' => '1.5']];
        yield 'tasks au-delà du budget' => [['tasks' => '65', 'work' => '0']];
        yield 'rounds nul' => [['rounds' => '0']];
        yield 'rounds au-delà de MAX_ROUNDS' => [['tasks' => '1', 'rounds' => '9', 'work' => '0']];
        yield 'tâches × tours au-delà du budget' => [['tasks' => '33', 'rounds' => '2', 'work' => '0']];
        yield 'work au-delà de son plafond' => [['tasks' => '1', 'work' => '100001']];
        yield 'travail total au-delà du plafond' => [['tasks' => '64', 'work' => '40000']];
    }
}
