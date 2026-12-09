<?php

declare(strict_types=1);

namespace Workspace\Command;

use Closure;
use Waffle\Commons\Console\Command\AbstractCommand;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\Enum\Verbosity;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Mailer\Email;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;
use Waffle\Commons\Contracts\Queue\QueueDispatcherInterface;

/**
 * `bench:enqueue` : le producteur du soak de 72 h ([STAB-01]). Il met en file des courriels (`Email`, QUEUE-03)
 * à débit fixe, pour que le worker `queue:work` travaille sans interruption pendant toute la campagne : aucune
 * route du workspace ne met de message en file.
 *
 * Débit constant (`--rate` messages par seconde, cadencés sur l'horloge monotone, sans rattrapage d'un retard),
 * jusqu'à `--count` messages (0 : sans limite) ou jusqu'à SIGTERM ou SIGINT. Un envoi refusé par la file est
 * compté et signalé, jamais réessayé : le soak lit ces refus dans les journaux.
 */
final readonly class BenchEnqueueCommand extends AbstractCommand
{
    public const int MAX_RATE = 1_000;

    /** @var Closure(int): void */
    private Closure $sleep;

    /**
     * @param (Closure(int): void)|null $sleep Attend le nombre de microsecondes donné (usleep par défaut).
     */
    public function __construct(
        private QueueDispatcherInterface $dispatcher,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    #[\Override]
    public function getName(): string
    {
        return 'bench:enqueue';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Met en file des courriels à débit fixe (producteur du soak [STAB-01]).';
    }

    #[\Override]
    public function getSynopsis(): string
    {
        return 'bench:enqueue [--rate=10] [--count=0] [--queue=default]';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $rate = self::integerOption($input, 'rate', 10);
        $count = self::integerOption($input, 'count', 0);
        $queue =
            $input->getOption('queue', QueueDispatcherInterface::DEFAULT_QUEUE)
            ?? QueueDispatcherInterface::DEFAULT_QUEUE;
        if ($rate === null || $rate < 1 || $rate > self::MAX_RATE || $count === null || $count < 0) {
            $output->writeError(sprintf(
                '--rate : un entier de 1 à %d ; --count : un entier positif ou nul.',
                self::MAX_RATE,
            ));

            return ExitCode::USAGE->value;
        }

        $signal = 0;
        $restore = self::trapStopSignals($signal);
        try {
            [$sent, $refused] = $this->produce($rate, $count, $queue, $signal);
        } finally {
            $restore();
        }

        $output->writeLine(
            sprintf('bench:enqueue : %d message(s) en file, %d refusé(s).', $sent, $refused),
            Verbosity::NORMAL,
        );

        return $refused === 0 ? ExitCode::SUCCESS->value : ExitCode::FAILURE->value;
    }

    /**
     * @param int $signal Posé par le gestionnaire de signal : le signal d'arrêt reçu, 0 tant qu'il n'y en a pas.
     *
     * @return array{int, int} Les messages mis en file, puis les envois refusés.
     */
    private function produce(int $rate, int $count, string $queue, int &$signal): array
    {
        $interval = intdiv(1_000_000_000, $rate);
        $next = (int) hrtime(true);
        $sent = 0;
        $refused = 0;
        for ($i = 0; ($count === 0 || $i < $count) && $signal === 0; ++$i) {
            try {
                $this->dispatcher->dispatch(self::email($i), $queue);
                ++$sent;
            } catch (QueueExceptionInterface $refusal) {
                ++$refused;
                error_log(sprintf('bench:enqueue : envoi refusé par la file : %s', $refusal->getMessage()));
            }

            // Cadence fixe sans rattrapage : un retard décale les envois suivants au lieu de les rafaler.
            $next = max($next + $interval, (int) hrtime(true));
            $wait = intdiv($next - (int) hrtime(true), 1_000);
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
        }

        return [$sent, $refused];
    }

    private static function email(int $sequence): Email
    {
        return new Email(
            from: 'soak@example.com',
            to: ['worker@example.com'],
            subject: sprintf('Soak STAB-01 n° %d', $sequence),
            text: 'Message de charge du soak : le worker le confie au LogMailer.',
        );
    }

    private static function integerOption(InputInterface $input, string $name, int $default): ?int
    {
        $raw = $input->getOption($name);
        if ($raw === null) {
            return $default;
        }

        return preg_match('/^\d{1,9}$/', $raw) === 1 ? (int) $raw : null;
    }

    /**
     * SIGTERM et SIGINT deviennent une demande d'arrêt : `$signal` reçoit le signal, et la boucle s'arrête après
     * l'envoi en cours. Sans pcntl, un signal arrête le processus aussitôt.
     *
     * @param int $signal Le signal d'arrêt reçu, 0 tant qu'il n'y en a pas.
     *
     * @return Closure(): void Remet en place le traitement par défaut des signaux.
     */
    private static function trapStopSignals(int &$signal): Closure
    {
        if (!function_exists('pcntl_signal')) {
            return static function (): void {};
        }

        $wasAsync = pcntl_async_signals(true);
        $stop = static function (int $received) use (&$signal): void {
            $signal = $received;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);

        return static function () use ($wasAsync): void {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals($wasAsync);
        };
    }
}
