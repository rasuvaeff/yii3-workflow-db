<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb\Tests;

use Rasuvaeff\Yii3WorkflowDb\Migration\M260722000000CreateWorkflowTransitionsTable;
use Rasuvaeff\Yii3WorkflowDb\Migration\M261231000000MakeWorkflowTransitionKeysCaseSensitive;
use Rasuvaeff\Yii3WorkflowDb\Tests\Support\ImpersonatingConnection;
use Rasuvaeff\Yii3WorkflowDb\WorkflowTransitionsTableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * Pins the statement sent to MySQL and MariaDB, on an SQLite connection that
 * reports the `mysql` driver. `Integration\CrossDatabaseTest` runs it for real.
 */
#[Test]
#[Covers(M261231000000MakeWorkflowTransitionKeysCaseSensitive::class)]
final class M261231000000MakeWorkflowTransitionKeysCaseSensitiveTest
{
    private ConnectionInterface $sqlite;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->sqlite = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $this->sqlite->open();
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->sqlite->close();
    }

    public function upAndDownLeaveOtherEnginesAlone(): void
    {
        $db = new ImpersonatingConnection(inner: $this->sqlite, driverName: 'pgsql');
        $builder = $this->builder($db);
        (new M260722000000CreateWorkflowTransitionsTable())->up($this->builder($this->sqlite));

        $migration = new M261231000000MakeWorkflowTransitionKeysCaseSensitive();
        $migration->up($builder);
        $migration->down($builder);

        Assert::same($db->statements, []);
    }

    #[DataProvider('mysqlFamilyProvider')]
    public function upSwitchesTheKeyColumnsToTheNoPadBinaryCollation(string $version, string $collation): void
    {
        $db = $this->mysql(version: $version, collationCount: '1');

        (new M261231000000MakeWorkflowTransitionKeysCaseSensitive())->up($this->builder($db));

        Assert::same(
            end($db->statements),
            $this->alter('workflow_transitions', ' CHARACTER SET utf8mb4 COLLATE ' . $collation),
        );
    }

    public static function mysqlFamilyProvider(): iterable
    {
        yield 'MySQL 8.4' => ['8.4.13', 'utf8mb4_0900_bin'];
        yield 'MariaDB 11.8' => ['11.8.9-MariaDB-ubu2404', 'utf8mb4_nopad_bin'];
    }

    public function upWithoutTheCollationAltersNothing(): void
    {
        $db = $this->mysql(version: '5.7.44', collationCount: '0');

        try {
            Expect::exception(\RuntimeException::class)->withMessageContaining('MySQL 5.7.44 has no NO PAD');
            (new M261231000000MakeWorkflowTransitionKeysCaseSensitive())->up($this->builder($db));
        } finally {
            Assert::same(
                array_filter($db->statements, static fn(string $sql): bool => str_starts_with($sql, 'ALTER')),
                [],
            );
        }
    }

    public function downReturnsTheKeyColumnsToTheTableDefault(): void
    {
        $db = $this->mysql(version: '8.4.13', collationCount: '1');

        (new M261231000000MakeWorkflowTransitionKeysCaseSensitive(new WorkflowTransitionsTableName('wf_log')))
            ->down($this->builder($db));

        Assert::same($db->statements, [$this->alter('wf_log', '')]);
    }

    private function mysql(string $version, string $collationCount): ImpersonatingConnection
    {
        return new ImpersonatingConnection(
            inner: $this->sqlite,
            driverName: 'mysql',
            answers: [
                'SELECT VERSION()' => sprintf("SELECT '%s'", $version),
                "SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = 'utf8mb4_0900_bin'"
                    => sprintf("SELECT '%s'", $collationCount),
            ],
        );
    }

    private function builder(ConnectionInterface $db): MigrationBuilder
    {
        return new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
    }

    /** Quoted by the SQLite quoter underneath; MySQL would use backticks. */
    private function alter(string $table, string $collation): string
    {
        return sprintf(
            'ALTER TABLE "%1$s" MODIFY "workflow" VARCHAR(64)%2$s NOT NULL, '
            . 'MODIFY "subject_id" VARCHAR(128)%2$s NOT NULL, MODIFY "idempotency_key" VARCHAR(128)%2$s NULL',
            $table,
            $collation,
        );
    }
}
