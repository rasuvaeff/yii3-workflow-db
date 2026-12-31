<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb\Migration;

use Rasuvaeff\Yii3WorkflowDb\ExactCollation;
use Rasuvaeff\Yii3WorkflowDb\WorkflowTransitionsTableName;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Compares the idempotency key byte for byte on MySQL and MariaDB.
 *
 * Their default collations ignore case and accents, so subject `dQw4` and
 * subject `DqW4` were one subject: with the same key the transition of the
 * second was skipped as a replay. The same held for `workflow` and for the key
 * itself. This switches the three columns to a binary NO PAD collation —
 * `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB — so
 * trailing spaces count too. Older MySQL is refused with a `RuntimeException`.
 * SQLite and PostgreSQL already compare exactly, and there it does nothing.
 *
 * A collation that only gets stricter cannot fail on existing rows. `down()`
 * returns the columns to the table's default collation, and fails if the table
 * by then holds keys that differ only in case, accents or trailing spaces.
 *
 * It rebuilds the table (`ALGORITHM=COPY`): writes to it, and with them every
 * audited transition, wait for the rebuild. On a large table prune first, or
 * run it in a maintenance window. Running it again changes nothing.
 *
 * Not transactional: MySQL commits implicitly on `ALTER TABLE`.
 *
 * @api
 */
final readonly class M261231000000MakeWorkflowTransitionKeysCaseSensitive implements RevertibleMigrationInterface
{
    private const array COLUMNS = [
        'workflow' => 'VARCHAR(64)%s NOT NULL',
        'subject_id' => 'VARCHAR(128)%s NOT NULL',
        'idempotency_key' => 'VARCHAR(128)%s NULL',
    ];

    public function __construct(
        private WorkflowTransitionsTableName $table = new WorkflowTransitionsTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        if ($b->getDb()->getDriverName() !== 'mysql') {
            return;
        }

        $this->modify($b, ' CHARACTER SET utf8mb4 COLLATE ' . $this->exactCollation($b->getDb()));
    }

    #[\Override]
    public function down(MigrationBuilder $b): void
    {
        if ($b->getDb()->getDriverName() !== 'mysql') {
            return;
        }

        $this->modify($b, '');
    }

    private function modify(MigrationBuilder $b, string $collation): void
    {
        $quoter = $b->getDb()->getQuoter();
        $columns = [];

        foreach (self::COLUMNS as $column => $type) {
            $columns[] = sprintf('MODIFY %s %s', $quoter->quoteColumnName($column), sprintf($type, $collation));
        }

        $b->execute(sprintf(
            'ALTER TABLE %s %s',
            $quoter->quoteTableName($this->table->value),
            implode(', ', $columns),
        ));
    }

    /**
     * See {@see ExactCollation}: the server is asked, the choice is made there.
     */
    private function exactCollation(ConnectionInterface $db): string
    {
        return ExactCollation::choose(
            serverVersion: $db->createCommand('SELECT VERSION()')->queryScalar(),
            collationCount: $db->createCommand(
                "SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = 'utf8mb4_0900_bin'",
            )->queryScalar(),
        );
    }
}
