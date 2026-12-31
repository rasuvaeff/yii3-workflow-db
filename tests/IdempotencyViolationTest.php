<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb\Tests;

use Rasuvaeff\Yii3WorkflowDb\IdempotencyViolation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The messages are the ones the servers send: PostgreSQL 17.11, MariaDB 11.8.9,
 * MySQL 8.4.13, SQLite 3.
 */
#[Test]
#[Covers(IdempotencyViolation::class)]
final class IdempotencyViolationTest
{
    private const string INDEX = 'uq_workflow_transitions_idempotency';

    private const string SQLITE = 'UNIQUE constraint failed: workflow_transitions.workflow, '
        . 'workflow_transitions.subject_id, workflow_transitions.idempotency_key';

    /**
     * @param array<array-key, mixed>|null $errorInfo
     */
    #[DataProvider('answersProvider')]
    public function readsTheAnswerOfTheDriver(string $driver, ?array $errorInfo, ?bool $expected): void
    {
        Assert::same(IdempotencyViolation::check($driver, self::INDEX, $errorInfo), $expected);
    }

    public static function answersProvider(): iterable
    {
        $mysql = static fn(string $message, int $code = 1062): array => ['23000', $code, $message];
        $pgsql = static fn(string $message, string $state = '23505'): array => [$state, 7, $message];
        $index = self::INDEX;

        yield 'MariaDB' => ['mysql', $mysql("Duplicate entry 'order-o-1-r' for key '$index'"), true];
        yield 'MySQL names the table' => ['mysql', $mysql("Duplicate entry 'order-o-1-r' for key 'workflow_transitions.$index'"), true];
        yield 'MySQL in German' => ['mysql', $mysql("Doppelter Eintrag 'x' für Schlüssel 'workflow_transitions.$index'"), true];
        yield 'MariaDB in Japanese' => ['mysql', $mysql("'x' は索引 '$index' で重複しています。"), true];
        yield 'MySQL, a value with a quote and a newline' => ['mysql', $mysql("Duplicate entry 'order-o'1\n-r' for key '$index'"), true];
        yield 'MySQL, another index' => ['mysql', $mysql("Duplicate entry 'pay' for key 'uq_other'"), null];
        yield 'MySQL, the index only in the value' => ['mysql', $mysql("Duplicate entry '$index' for key 'uq_other'"), null];
        yield 'MySQL, an index with a longer name' => ['mysql', $mysql("Duplicate entry 'x' for key '{$index}_2'"), null];
        yield 'MySQL, an index that ends the same' => ['mysql', $mysql("Duplicate entry 'x' for key 'my_$index'"), null];
        yield 'MySQL, not a duplicate' => ['mysql', $mysql("Column 'at' cannot be null in '$index'", 1048), false];

        yield 'PostgreSQL' => [
            'pgsql',
            $pgsql("ERROR:  duplicate key value violates unique constraint \"$index\"\nDETAIL:  Key (workflow)=(order) already exists."),
            true,
        ];
        yield 'PostgreSQL in Russian' => ['pgsql', $pgsql("ОШИБКА:  повторяющееся значение ключа нарушает ограничение уникальности \"$index\""), true];
        yield 'PostgreSQL in French' => ['pgsql', $pgsql("ERREUR:  la valeur viole la contrainte unique « $index »"), true];
        yield 'PostgreSQL, another index' => ['pgsql', $pgsql('ERROR:  duplicate key value violates unique constraint "uq_other"'), null];
        yield 'PostgreSQL, an index with a longer name' => ['pgsql', $pgsql("ERROR:  violates unique constraint \"{$index}_2\""), null];
        yield 'PostgreSQL, an index that ends the same' => ['pgsql', $pgsql("ERROR:  violates unique constraint \"my_$index\""), null];
        yield 'PostgreSQL, the index only in the value' => [
            'pgsql',
            $pgsql("ERROR:  duplicate key value violates unique constraint \"uq_other\"\nDETAIL:  Key (transition)=($index) already exists."),
            null,
        ];
        yield 'PostgreSQL, not a duplicate' => ['pgsql', $pgsql("ERROR:  null value violates \"$index\"", '23502'), false];

        yield 'SQLite' => ['sqlite', ['23000', 19, self::SQLITE], true];
        yield 'SQLite, another table name' => ['sqlite', ['23000', 19, str_replace('workflow_transitions', 'wf', self::SQLITE)], true];
        yield 'SQLite, more columns' => ['sqlite', ['23000', 19, self::SQLITE . ', workflow_transitions.at'], null];
        yield 'SQLite, another index' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: workflow_transitions.transition'], null];
        yield 'SQLite, not a duplicate' => ['sqlite', ['23000', 19, 'NOT NULL constraint failed: workflow_transitions.at'], false];
        yield 'SQLite, the text inside another message' => ['sqlite', ['23000', 19, 'trigger: ' . self::SQLITE], false];
        yield 'SQLite, another code' => ['sqlite', ['HY000', 5, self::SQLITE], false];

        yield 'another database' => ['sqlsrv', ['23000', 2601, "Cannot insert duplicate key row with unique index '$index'"], null];
        yield 'no answer' => ['mysql', null, null];
        yield 'an empty answer' => ['mysql', [], null];
        yield 'no state' => ['mysql', [null, 1062, "for key '$index'"], null];
        yield 'no code' => ['mysql', ['23000', null, "for key '$index'"], null];
        yield 'no message' => ['mysql', ['23000', 1062, null], null];
        yield 'a message that is not text' => ['mysql', ['23000', 1062, 1062], null];
    }

    public function postgresCutsALongIndexName(): void
    {
        $index = 'uq_' . str_repeat('t', 70) . '_idempotency';
        $cut = static fn(int $bytes): array => ['23505', 7, 'ERROR:  violates unique constraint "' . substr($index, 0, $bytes) . '"'];

        Assert::true(IdempotencyViolation::check('pgsql', $index, $cut(63)));
        Assert::null(IdempotencyViolation::check('pgsql', $index, $cut(62)));
        Assert::null(IdempotencyViolation::check('pgsql', $index, $cut(64)));
    }
}
