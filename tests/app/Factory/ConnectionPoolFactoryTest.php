<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Config\Config;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Data\Exception\DatabaseException;
use Workspace\Factory\ConnectionPoolFactory;
use WorkspaceTests\Fixture\ArrayConfig;

/**
 * [CARRY-01] : la fenêtre de fraîcheur du ping du pool PDO, pilotée par
 * DB_PING_FRESHNESS_MS (`waffle.database.ping_freshness_ms`). Seule la lecture est
 * verrouillée ici (défaut 500, entier >= 0, repli sur le défaut si invalide) ; le
 * pool lui-même est paresseux et n'ouvre aucune connexion à sa construction.
 */
final class ConnectionPoolFactoryTest extends TestCase
{
    private const string KEY = 'waffle.database.ping_freshness_ms';

    public function testLaFenetreVautCinqCentsMillisecondesParDefaut(): void
    {
        static::assertSame(500, ConnectionPoolFactory::resolvePingFreshness(new ArrayConfig([])));
    }

    public function testUneFenetreValideEstLueZeroCompris(): void
    {
        static::assertSame(250, ConnectionPoolFactory::resolvePingFreshness(new ArrayConfig([self::KEY => '250'])));
        // 0 est légitime : il rétablit le ping à chaque emprunt.
        static::assertSame(0, ConnectionPoolFactory::resolvePingFreshness(new ArrayConfig([self::KEY => '0'])));
    }

    public function testUneFenetreInvalideRetombeSurLeDefaut(): void
    {
        foreach (['-1', 'cinq-cents', ''] as $invalide) {
            static::assertSame(500, ConnectionPoolFactory::resolvePingFreshness(new ArrayConfig([
                self::KEY => $invalide,
            ])));
        }
    }

    public function testLaCleDuFichierAppYamlSuitDbPingFreshnessMs(): void
    {
        // Le vrai config/app.yaml : la clé lue par la fabrique est celle qu'il déclare.
        $config = new Config(configDir: dirname(__DIR__, 3) . '/config', environment: Constant::ENV_DEV, env: [
            'DB_PING_FRESHNESS_MS' => '250',
        ]);

        static::assertSame(250, ConnectionPoolFactory::resolvePingFreshness($config));
    }

    public function testLeDelaiDeConnexionVautDeuxSecondesParDefautEtLitUneValeurValide(): void
    {
        $key = 'waffle.database.connect_timeout';
        static::assertSame(2, ConnectionPoolFactory::resolveConnectTimeout(new ArrayConfig([])));
        static::assertSame(5, ConnectionPoolFactory::resolveConnectTimeout(new ArrayConfig([$key => '5'])));
        // Zéro supprimerait le délai (attente illimitée) : refusé, comme une valeur non numérique.
        foreach (['0', '-3', 'deux', ''] as $invalide) {
            static::assertSame(2, ConnectionPoolFactory::resolveConnectTimeout(new ArrayConfig([$key => $invalide])));
        }
    }

    /**
     * RFC-023 §3.2 : une base qui ne répond jamais (10.255.255.1 ne répond à aucun
     * SYN) fait échouer l'emprunt dans le délai de connexion, au lieu de bloquer le
     * worker — et la sonde /readyz — pendant les minutes du délai TCP du système.
     */
    public function testUneBaseQuiNeRepondJamaisEchoueDansLeDelaiDeConnexion(): void
    {
        $pool = ConnectionPoolFactory::create(new ArrayConfig([
            'waffle.database.driver' => 'pgsql',
            'waffle.database.host' => '10.255.255.1',
            'waffle.database.port' => '5432',
            'waffle.database.database' => 'waffle_test',
            'waffle.database.connect_timeout' => '2',
        ]));
        $debut = hrtime(true);

        try {
            $pool->acquire();
            static::fail('Une base qui ne répond jamais ne peut pas prêter de connexion.');
        } catch (DatabaseException) {
            static::assertLessThan(5.0, (hrtime(true) - $debut) / 1e9);
        }
    }

    public function testLePoolSQLiteSOuvreAuPremierEmprunt(): void
    {
        $pool = ConnectionPoolFactory::create(new ArrayConfig([
            'waffle.database.driver' => 'sqlite',
            'waffle.database.database' => ':memory:',
        ]));
        static::assertSame(0, $pool->idleCount());
        static::assertSame(0, $pool->activeCount());

        $pdo = $pool->acquire()->pdo();

        static::assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        static::assertSame(1, $pool->activeCount());

        $pool->reset();
    }

    /** S-A10-07 : la durée maximale d'une requête SQL, 5 s par défaut, 0 la coupe. */
    public function testLaDureeMaximaleDUneRequeteVautCinqSecondesParDefaut(): void
    {
        $key = 'waffle.database.statement_timeout_ms';
        static::assertSame(5000, ConnectionPoolFactory::resolveStatementTimeout(new ArrayConfig([])));
        static::assertSame(0, ConnectionPoolFactory::resolveStatementTimeout(new ArrayConfig([$key => '0'])));
        static::assertSame(5000, ConnectionPoolFactory::resolveStatementTimeout(new ArrayConfig([$key => '-1'])));
    }

    /**
     * Le réglage de session posé sur chaque connexion neuve : PostgreSQL et MySQL en
     * millisecondes, MariaDB en secondes ; aucun pour SQLite ni quand il est coupé.
     */
    public function testLaDureeMaximaleEstPoseeDansLeDialecteDeChaqueMoteur(): void
    {
        static::assertSame('SET statement_timeout = 2500', ConnectionPoolFactory::statementTimeoutSql('pgsql', 2500));
        static::assertSame('SET SESSION max_execution_time = 2500', ConnectionPoolFactory::statementTimeoutSql(
            'mysql',
            2500,
        ));
        static::assertSame('SET SESSION max_statement_time = 2.5', ConnectionPoolFactory::statementTimeoutSql(
            'mariadb',
            2500,
        ));
        static::assertNull(ConnectionPoolFactory::statementTimeoutSql('sqlite', 2500));
        static::assertNull(ConnectionPoolFactory::statementTimeoutSql('pgsql', 0));
    }

    /** Chaque connexion neuve du pool reçoit le réglage de session (SQLite : aucun). */
    public function testUneConnexionSqliteNeRecoitAucunReglage(): void
    {
        $pool = ConnectionPoolFactory::create(new ArrayConfig([
            'waffle.database.driver' => 'sqlite',
            'waffle.database.database' => ':memory:',
        ]));

        $lease = $pool->acquire();
        try {
            static::assertInstanceOf(PDO::class, $lease->pdo());
        } finally {
            $pool->release($lease);
        }
    }

    /**
     * S-A10-07 : le DSN PostgreSQL porte les délais réseau de libpq : les keepalives
     * TCP détectent une connexion inactive dont le pair a disparu, `tcp_user_timeout`
     * borne une requête envoyée qui ne reçoit plus aucun acquittement.
     */
    public function testLeDsnPgsqlPorteLesDelaisReseauDeLibpqParDefaut(): void
    {
        static::assertSame(
            'pgsql:host=127.0.0.1;port=1;dbname=waffle_test;keepalives=1;keepalives_idle=5;'
            . 'keepalives_interval=2;keepalives_count=3;tcp_user_timeout=5000',
            ConnectionPoolFactory::dsn(self::pgsql([])),
        );
    }

    public function testLesDelaisReseauSuiventLaConfiguration(): void
    {
        static::assertStringEndsWith(
            ';keepalives=1;keepalives_idle=30;keepalives_interval=10;keepalives_count=6;tcp_user_timeout=12000',
            ConnectionPoolFactory::dsn(self::pgsql([
                'waffle.database.keepalives_idle' => '30',
                'waffle.database.keepalives_interval' => '10',
                'waffle.database.keepalives_count' => '6',
                'waffle.database.tcp_user_timeout_ms' => '12000',
            ])),
        );
        // 0 coupe tcp_user_timeout ; une valeur invalide retombe sur le défaut.
        static::assertStringEndsWith(
            ';keepalives=1;keepalives_idle=5;keepalives_interval=2;keepalives_count=3',
            ConnectionPoolFactory::dsn(self::pgsql([
                'waffle.database.tcp_user_timeout_ms' => '0',
                'waffle.database.keepalives_idle' => 'zéro',
                'waffle.database.keepalives_count' => '0',
            ])),
        );
    }

    /**
     * libpq reconnaît chacun de ces mots-clés : une option inconnue échouerait sur
     * « invalid connection option » avant toute tentative réseau. Ici, la tentative a
     * lieu (le port 1 refuse la connexion), donc le DSN est accepté tel quel.
     */
    public function testLibpqAccepteLesMotsClesDesDelaisReseau(): void
    {
        try {
            new PDO(ConnectionPoolFactory::dsn(self::pgsql([])), 'waffle', '', [PDO::ATTR_TIMEOUT => 1]);
            static::fail('Le port 1 ne doit rien accepter.');
        } catch (PDOException $e) {
            static::assertStringNotContainsString('invalid connection option', $e->getMessage());
        }
    }

    public function testSeulPgsqlRecoitLesDelaisDeLibpq(): void
    {
        static::assertSame('sqlite::memory:', ConnectionPoolFactory::dsn(new ArrayConfig([
            'waffle.database.driver' => 'sqlite',
            'waffle.database.database' => ':memory:',
        ])));
    }

    /**
     * Une base PostgreSQL injoignable (port 1), sans aucune écriture.
     *
     * @param array<string, string> $values
     */
    private static function pgsql(array $values): ArrayConfig
    {
        return new ArrayConfig([
            'waffle.database.driver' => 'pgsql',
            'waffle.database.host' => '127.0.0.1',
            'waffle.database.port' => '1',
            'waffle.database.database' => 'waffle_test',
            ...$values,
        ]);
    }
}
