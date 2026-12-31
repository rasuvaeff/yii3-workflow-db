<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb;

use Rasuvaeff\Yii3Workflow\Audit\DuplicateIdempotencyKey;
use Rasuvaeff\Yii3Workflow\Audit\TransitionLog;
use Rasuvaeff\Yii3Workflow\Audit\TransitionRecord;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

/**
 * {@see TransitionLog} on top of `yiisoft/db`.
 *
 * The table carries a unique index on
 * `(workflow, subject_id, idempotency_key)`, which is the point of this
 * package: the pre-flight {@see hasIdempotencyKey()} lookup cannot decide a
 * race between two concurrent requests, but the insert can. A violation is
 * translated into {@see DuplicateIdempotencyKey}, which
 * `IdempotentWorkflow::applyOnce()` reports as a replay. The driver's own error
 * tells the violation apart, see {@see IdempotencyViolation}.
 *
 * Timestamps are normalised to UTC and stored as ATOM strings, so ordering is
 * lexicographic and identical across drivers. Without the normalisation a
 * varying UTC offset (a DST switch, app servers in different timezones) would
 * break the string ordering that {@see prune()} relies on.
 *
 * @api
 */
final readonly class DbTransitionLog implements TransitionLog
{
    private string $table;

    private string $idempotencyIndex;

    /**
     * @param non-empty-string $table
     *
     * @throws \InvalidArgumentException when the name is not a valid identifier
     */
    public function __construct(
        private ConnectionInterface $db,
        string $table = 'workflow_transitions',
    ) {
        // validation lives in the value object, so the log and the bundled
        // migration cannot disagree about what a valid table name is
        $name = new WorkflowTransitionsTableName($table);
        $this->table = $name->value;
        $this->idempotencyIndex = sprintf('uq_%s_idempotency', $name->forIndexName());
    }

    /**
     * @throws DuplicateIdempotencyKey
     * @throws \InvalidArgumentException on PostgreSQL, when a value holds a NUL byte
     */
    #[\Override]
    public function append(TransitionRecord $record): void
    {
        $this->assertStorable(
            $record->workflow,
            $record->subjectId,
            $record->transition,
            $record->from,
            $record->to,
            $record->idempotencyKey ?? '',
        );

        try {
            // The nested transaction is a savepoint: on PostgreSQL a failed
            // INSERT aborts the surrounding transaction. Rolling back to the
            // savepoint keeps the caller's transaction usable.
            $this->db->transaction(function () use ($record): void {
                $this->db->createCommand()->insert($this->table, [
                    'workflow' => $record->workflow,
                    'subject_id' => $record->subjectId,
                    'transition' => $record->transition,
                    'from_place' => $record->from,
                    'to_place' => $record->to,
                    'at' => $this->utc($record->at),
                    'idempotency_key' => $record->idempotencyKey,
                ])->execute();
            });
        } catch (IntegrityException $exception) {
            if ($record->idempotencyKey === null || !$this->isReplay($record, $record->idempotencyKey, $exception)) {
                throw $exception;
            }

            throw new DuplicateIdempotencyKey(
                $record->workflow,
                $record->subjectId,
                $record->idempotencyKey,
                $exception,
            );
        }
    }

    /** @return list<TransitionRecord> */
    #[\Override]
    public function forSubject(string $workflow, string $subjectId): array
    {
        $this->assertStorable($workflow, $subjectId);

        return $this->hydrateAll(
            $this->query()
                ->where(['workflow' => $workflow, 'subject_id' => $subjectId])
                ->orderBy(['id' => \SORT_ASC])
                ->all(),
        );
    }

    #[\Override]
    public function hasIdempotencyKey(string $workflow, string $subjectId, string $key): bool
    {
        $this->assertStorable($workflow, $subjectId, $key);

        return $this->query()
            ->where(['workflow' => $workflow, 'subject_id' => $subjectId, 'idempotency_key' => $key])
            ->exists();
    }

    /**
     * Most recent records first — the shape an admin screen needs.
     *
     * @return list<TransitionRecord>
     */
    public function latest(
        string $workflow,
        int $limit = 50,
        int $offset = 0,
    ): array {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Limit must be a positive integer');
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset must not be negative');
        }

        return $this->hydrateAll(
            $this->query()
                ->where(['workflow' => $workflow])
                ->orderBy(['id' => \SORT_DESC])
                ->limit($limit)
                ->offset($offset)
                ->all(),
        );
    }

    /** How many rows one workflow holds — the total an admin pager needs next to {@see latest()}. */
    public function count(string $workflow): int
    {
        return (int) $this->query()
            ->where(['workflow' => $workflow])
            ->count();
    }

    /**
     * Delete records older than the given instant and report how many went.
     *
     * History grows one row per transition and is never read back by the
     * machine, so pruning is a policy decision, not a data loss.
     */
    public function prune(\DateTimeImmutable $before): int
    {
        return $this->db->createCommand()->delete($this->table, [
            '<', 'at', $this->utc($before),
        ])->execute();
    }

    /**
     * Only where the driver's answer does not settle it is the key looked up.
     */
    private function isReplay(TransitionRecord $record, string $key, IntegrityException $exception): bool
    {
        return IdempotencyViolation::check($this->db->getDriverName(), $this->idempotencyIndex, $exception->errorInfo)
            ?? $this->hasIdempotencyKey($record->workflow, $record->subjectId, $key);
    }

    /**
     * PostgreSQL text cannot hold a NUL byte, and its client library cuts the
     * value there without an error: the keys "x\0a" and "x\0b" became one.
     */
    private function assertStorable(string ...$values): void
    {
        if ($this->db->getDriverName() === 'pgsql' && str_contains(implode('', $values), "\0")) {
            throw new \InvalidArgumentException('PostgreSQL cannot store a NUL byte in a transition record');
        }
    }

    private function query(): Query
    {
        return (new Query($this->db))->from($this->table);
    }

    private function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }

    /**
     * `Query::all()` is typed loosely enough that psalm sees rows as `mixed`;
     * anything that is not an associative row is dropped rather than hydrated
     * into a half-empty record.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return list<TransitionRecord>
     */
    private function hydrateAll(array $rows): array
    {
        return \array_values(\array_map($this->hydrate(...), \array_filter($rows, \is_array(...))));
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): TransitionRecord
    {
        return new TransitionRecord(
            workflow: $this->string($row, 'workflow'),
            subjectId: $this->string($row, 'subject_id'),
            transition: $this->string($row, 'transition'),
            from: $this->string($row, 'from_place'),
            to: $this->string($row, 'to_place'),
            at: new \DateTimeImmutable($this->string($row, 'at')),
            idempotencyKey: isset($row['idempotency_key']) ? $this->string($row, 'idempotency_key') : null,
        );
    }

    /** @param array<array-key, mixed> $row */
    private function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!\is_string($value)) {
            throw new \RuntimeException(\sprintf(
                'Column "%s" of table "%s" must hold a string, %s given',
                $column,
                $this->table,
                \get_debug_type($value),
            ));
        }

        return $value;
    }
}
