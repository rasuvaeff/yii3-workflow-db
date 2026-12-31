<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb\Tests\Integration;

use Rasuvaeff\Yii3Workflow\Audit\TransitionRecord;
use Rasuvaeff\Yii3Workflow\IdempotentWorkflow;
use Rasuvaeff\Yii3Workflow\WorkflowFactory;
use Rasuvaeff\Yii3WorkflowDb\DbTransitionLog;
use Rasuvaeff\Yii3WorkflowDb\Migration\M260722000000CreateWorkflowTransitionsTable;
use Rasuvaeff\Yii3WorkflowDb\Migration\M261231000000MakeWorkflowTransitionKeysCaseSensitive;
use Rasuvaeff\Yii3WorkflowDb\WorkflowTransaction;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\EventDispatcher\SimpleEventDispatcher;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * What SQLite cannot show: collations, the snapshot of REPEATABLE READ and a
 * second connection. Runs only when `WORKFLOW_TEST_DB` names a live server; the
 * `database-integration` job in CI supplies all three.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseTest
{
    private const string KEY_COLUMNS = "'workflow', 'subject_id', 'idempotency_key'";

    private ?ConnectionInterface $db = null;

    private string $database = '';

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = (string) getenv('WORKFLOW_TEST_DB');

        if ($this->database === '') {
            return;
        }

        Assert::true(in_array($this->database, ['mysql', 'mariadb', 'pgsql'], strict: true));
        $this->db = $this->connection();
        $this->dropTables($this->db);
        $this->db->createCommand('CREATE TABLE workflow_note (note VARCHAR(20) NOT NULL)')->execute();
        (new M260722000000CreateWorkflowTransitionsTable())->up($this->builder($this->db));
    }

    #[AfterTest]
    public function tearDown(): void
    {
        if ($this->db instanceof \Yiisoft\Db\Connection\ConnectionInterface) {
            $this->dropTables($this->db);
            $this->db->close();
            $this->db = null;
        }
    }

    public function theMigrationKeepsTheRowsAndTellsTheKeysApart(): void
    {
        if (!$this->db instanceof \Yiisoft\Db\Connection\ConnectionInterface) {
            Assert::same($this->database, '');

            return;
        }

        $log = new DbTransitionLog($this->db);
        $log->append($this->record('dQw4', 'aB'));
        $log->append($this->record('dQw4', null));
        $log->append($this->record('dQw4', null));
        $before = $this->rows($this->db);
        $mysqlFamily = $this->database !== 'pgsql';
        Assert::same($log->hasIdempotencyKey('order', 'DqW4', 'aB'), $mysqlFamily, 'the defect the migration is for');

        $migration = new M261231000000MakeWorkflowTransitionKeysCaseSensitive();
        $migration->up($this->builder($this->db));
        $migration->up($this->builder($this->db));

        Assert::same($this->rows($this->db), $before);
        if ($mysqlFamily) {
            $collation = $this->database === 'mysql' ? 'utf8mb4_0900_bin' : 'utf8mb4_nopad_bin';
            Assert::same($this->columns($this->db), [
                'idempotency_key' => $collation . ' YES',
                'subject_id' => $collation . ' NO',
                'workflow' => $collation . ' NO',
            ]);
        }

        // each differs from a stored value in case, accent or a trailing space only
        $workflow = $this->workflow($log);
        foreach ([['DqW4', 'aB'], ['dQw4', 'Ab'], ['dQw4', 'aB '], ['dQw4', 'e'], ['dQw4', 'é'], ['dQw4 ', 'aB']] as [$subject, $key]) {
            Assert::true($workflow->applyOnce(new IntegrationOrder($subject), 'pay', $key), sprintf('"%s" "%s"', $subject, $key));
            Assert::false($workflow->applyOnce(new IntegrationOrder($subject), 'pay', $key));
        }
        Assert::true($workflow->applyOnce(new IntegrationOrder('dQw4'), 'pay'));
        Assert::same(count($log->forSubject('order', 'dQw4')), 8);

        $this->db->createCommand()->delete('workflow_transitions', ['not', ['idempotency_key' => 'aB', 'subject_id' => 'dQw4']])->execute();
        $migration->down($this->builder($this->db));
        Assert::same($log->hasIdempotencyKey('order', 'DqW4', 'aB'), $mysqlFamily);
        $migration->up($this->builder($this->db));
        Assert::false($log->hasIdempotencyKey('order', 'DqW4', 'aB'));
        Assert::true($log->hasIdempotencyKey('order', 'dQw4', 'aB'));
    }

    /**
     * The rival commits the same key after this transaction took its snapshot,
     * so a second lookup would not find it on MySQL and MariaDB.
     */
    public function aLostRaceIsAReplayAndLeavesNothingBehind(): void
    {
        if (!$this->db instanceof \Yiisoft\Db\Connection\ConnectionInterface) {
            Assert::same($this->database, '');

            return;
        }

        $db = $this->db;
        $rival = $this->connection();
        $rivalLog = new DbTransitionLog($rival);
        $listener = function (object $event) use ($db, $rivalLog): void {
            if ($event instanceof EnteredEvent) {
                $db->createCommand()->insert('workflow_note', ['note' => 'loser'])->execute();
                $rivalLog->append($this->record('order-1', 'req-1'));
            }
        };
        $log = new DbTransitionLog($db);
        $workflow = $this->workflow($log, new SimpleEventDispatcher($listener));
        $transaction = new WorkflowTransaction($db);
        $saved = false;
        $then = static function () use (&$saved): void {
            $saved = true;
        };

        try {
            Assert::false($transaction->applyOnce($workflow, new IntegrationOrder(), 'pay', 'req-1', then: $then));
            Assert::same($this->notes($db), []);
            Assert::count($log->forSubject('order', 'order-1'), 1);

            // inside a transaction of the caller only the part of the call goes
            $rival->createCommand()->delete('workflow_transitions')->execute();
            $db->transaction(static function () use ($db, $transaction, $workflow, $then): void {
                $db->createCommand()->insert('workflow_note', ['note' => 'before'])->execute();
                Assert::false($transaction->applyOnce($workflow, new IntegrationOrder(), 'pay', 'req-1', then: $then));
                $db->createCommand()->insert('workflow_note', ['note' => 'after'])->execute();
            });
            Assert::same($this->notes($db), ['after', 'before']);
            Assert::count($log->forSubject('order', 'order-1'), 1);
            Assert::false($saved);
        } finally {
            $rival->close();
        }
    }

    public function aNulByteNeverMakesTwoKeysOne(): void
    {
        if (!$this->db instanceof \Yiisoft\Db\Connection\ConnectionInterface) {
            Assert::same($this->database, '');

            return;
        }

        $log = new DbTransitionLog($this->db);
        $refused = 0;
        foreach (["x\0a", "x\0b"] as $key) {
            try {
                $log->append($this->record('order-1', $key));
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }

        Assert::same($refused, $this->database === 'pgsql' ? 2 : 0);
        Assert::count($log->forSubject('order', 'order-1'), 2 - $refused);
    }

    private function workflow(DbTransitionLog $log, ?SimpleEventDispatcher $dispatcher = null): IdempotentWorkflow
    {
        return (new WorkflowFactory(
            clock: new StaticClock(new \DateTimeImmutable('2026-07-23T12:00:00+00:00')),
            dispatcher: $dispatcher,
            log: $log,
        ))->create('order', [
            'initial' => IntegrationOrderStatus::Pending,
            'places' => IntegrationOrderStatus::cases(),
            'transitions' => [
                ['name' => 'pay', 'from' => IntegrationOrderStatus::Pending, 'to' => IntegrationOrderStatus::Paid],
            ],
            'markingStore' => ['type' => 'enum', 'enum' => IntegrationOrderStatus::class, 'property' => 'status'],
        ]);
    }

    private function record(string $subjectId, ?string $key): TransitionRecord
    {
        return new TransitionRecord(
            workflow: 'order',
            subjectId: $subjectId,
            transition: 'pay',
            from: 'pending',
            to: 'paid',
            at: new \DateTimeImmutable('2026-07-23T12:00:00+00:00'),
            idempotencyKey: $key,
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(ConnectionInterface $db): array
    {
        return $db->createCommand('SELECT * FROM workflow_transitions ORDER BY id')->queryAll();
    }

    /** @return list<string> */
    private function notes(ConnectionInterface $db): array
    {
        return $db->createCommand('SELECT note FROM workflow_note ORDER BY note')->queryColumn();
    }

    /** @return array<string, string> collation and nullability by column */
    private function columns(ConnectionInterface $db): array
    {
        $columns = array_column($db->createCommand(
            "SELECT COLUMN_NAME AS name, CONCAT(COLLATION_NAME, ' ', IS_NULLABLE) AS state"
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME = 'workflow_transitions' AND COLUMN_NAME IN (" . self::KEY_COLUMNS . ')',
        )->queryAll(), 'state', 'name');
        ksort($columns);

        return $columns;
    }

    private function dropTables(ConnectionInterface $db): void
    {
        $db->createCommand('DROP TABLE IF EXISTS workflow_note')->execute();
        $db->createCommand('DROP TABLE IF EXISTS workflow_transitions')->execute();
    }

    private function builder(ConnectionInterface $db): MigrationBuilder
    {
        return new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
    }

    private function connection(): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());
        $defaultPort = ['mysql' => '3306', 'mariadb' => '3307', 'pgsql' => '5432'][$this->database];
        $port = getenv('WORKFLOW_TEST_PORT') ?: $defaultPort;

        $db = $this->database === 'pgsql'
            ? new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: sprintf('pgsql:host=127.0.0.1;port=%s;dbname=workflow', $port),
                    username: 'postgres',
                    password: 'workflow',
                ),
                schemaCache: $cache,
            )
            : new MysqlConnection(
                driver: new MysqlDriver(
                    dsn: sprintf('mysql:host=127.0.0.1;port=%s;dbname=workflow;charset=utf8mb4', $port),
                    username: 'root',
                    password: 'workflow',
                ),
                schemaCache: $cache,
            );
        $db->open();

        return $db;
    }
}
