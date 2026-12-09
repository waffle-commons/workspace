<?php

declare(strict_types=1);

namespace WorkspaceTests\Command;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Console\Output\StreamOutput;
use Waffle\Commons\Contracts\Mailer\Email;
use Waffle\Commons\Contracts\Queue\Envelope;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;
use Waffle\Commons\Contracts\Queue\MessageInterface;
use Waffle\Commons\Contracts\Queue\QueueDispatcherInterface;
use Workspace\Command\BenchEnqueueCommand;

use function fopen;
use function rewind;
use function stream_get_contents;

/**
 * Le producteur du soak (`bench:enqueue`) : des courriels à débit fixe, cadencés par l'attente injectée, un refus
 * de la file compté et jamais réessayé, et des options hors bornes refusées.
 */
final class BenchEnqueueCommandTest extends TestCase
{
    /** @var list<array{MessageInterface, string}> */
    private array $dispatched = [];

    private bool $refuse = false;

    /** @var list<int> */
    private array $waits = [];

    private function command(): BenchEnqueueCommand
    {
        $test = $this;
        $dispatcher = new class($test) implements QueueDispatcherInterface {
            public function __construct(
                private readonly BenchEnqueueCommandTest $test,
            ) {}

            #[\Override]
            public function dispatch(
                MessageInterface $message,
                string $queue = self::DEFAULT_QUEUE,
                ?DateTimeImmutable $availableAt = null,
            ): Envelope {
                return $this->test->record($message, $queue);
            }
        };

        return new BenchEnqueueCommand($dispatcher, function (int $microseconds): void {
            $this->waits[] = $microseconds;
        });
    }

    /** Appelé par le répartiteur espion. */
    public function record(MessageInterface $message, string $queue): Envelope
    {
        if ($this->refuse) {
            throw new class('file pleine') extends RuntimeException implements QueueExceptionInterface {};
        }
        $this->dispatched[] = [$message, $queue];

        return new Envelope('id-' . count($this->dispatched), $message, $queue, new DateTimeImmutable());
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function execute(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        static::assertIsResource($out);
        static::assertIsResource($err);
        $code = $this->command()->execute(new ArgvInput($argv), new StreamOutput($out, $err));
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testMetEnFileLeNombreDemandeDeCourrielsSurLaFileNommee(): void
    {
        [$code, $out] = $this->execute(['--count=3', '--rate=1000', '--queue=soak']);

        static::assertSame(0, $code);
        static::assertCount(3, $this->dispatched);
        static::assertSame('soak', $this->dispatched[2][1]);
        static::assertInstanceOf(Email::class, $this->dispatched[0][0]);
        static::assertStringContainsString('3 message(s) en file, 0 refusé(s)', $out);
    }

    public function testLaCadenceAttendEntreDeuxEnvois(): void
    {
        $this->execute(['--count=2', '--rate=1']);

        // L'attente factice ne fait pas avancer l'horloge monotone : seul le premier intervalle est significatif.
        static::assertNotSame([], $this->waits);
        static::assertGreaterThan(0, $this->waits[0]);
        static::assertLessThanOrEqual(1_000_000, $this->waits[0]);
    }

    public function testUnRefusDeLaFileEstCompteEtLaSortieEchoue(): void
    {
        $this->refuse = true;

        [$code, $out] = $this->execute(['--count=2', '--rate=1000']);

        static::assertSame(1, $code);
        static::assertSame([], $this->dispatched);
        static::assertStringContainsString('0 message(s) en file, 2 refusé(s)', $out);
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('invalidOptions')]
    public function testDesOptionsHorsBornesSontRefusees(array $argv): void
    {
        [$code, , $err] = $this->execute($argv);

        static::assertSame(64, $code);
        static::assertStringContainsString('--rate', $err);
        static::assertSame([], $this->dispatched);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'débit nul' => [['--rate=0']];
        yield 'débit au-delà du plafond' => [['--rate=1001']];
        yield 'débit non entier' => [['--rate=abc']];
        yield 'nombre négatif' => [['--count=-1']];
    }

    public function testDecritSaCommande(): void
    {
        $command = $this->command();

        static::assertSame('bench:enqueue', $command->getName());
        static::assertStringContainsString('soak', $command->getDescription());
        static::assertStringStartsWith('bench:enqueue', $command->getSynopsis());
    }
}
