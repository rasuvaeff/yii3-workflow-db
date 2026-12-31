# Upgrade guide

## 2.0 → 2.1

Run the migrations: `./yii migrate:up`.

### MySQL and MariaDB: the table is rebuilt

`M261231000000MakeWorkflowTransitionKeysCaseSensitive` changes the collation of
`workflow`, `subject_id` and `idempotency_key`. Existing rows stay as they are,
and a stricter collation cannot fail on them. On other databases it does nothing.

It is one `ALTER TABLE` with `ALGORITHM=COPY`: the server copies the table and
builds its indexes again. Reads go on, writes wait, and every audited transition
writes. For a large table:

- prune first: `./yii workflow:transitions:prune`;
- have free disk space for a second copy;
- run it in a maintenance window, or make the same change with
  `pt-online-schema-change` or `gh-ost` beforehand and mark the migration as applied.

It needs MySQL 8.0.17 or MariaDB, and stops with an error before changing
anything on an older MySQL. The key columns take up to 1280 bytes in an index:
the table must have `ROW_FORMAT=DYNAMIC`, the default.

If it was interrupted, run it again. Repeating it is safe.

### A call that was not applied is rolled back

`WorkflowTransaction::applyOnce()` used to commit when it returned `false`. It
now rolls back, so rows written by listeners during that call are gone. This
includes a `TransitionReplayed` listener that writes through the same
connection: write after the call returned `false`.

If you wrote the transaction yourself after the earlier README, throw instead of
returning on `false`: see "Transactions" in the README.

### PostgreSQL: a NUL byte is refused

A key, subject id or name with a NUL byte is an `InvalidArgumentException`. It
used to be cut there without an error.

## 1.x → 2.0

The bundled migration moved into the package namespace:

```
M260722000000CreateWorkflowTransitionsTable
→ Rasuvaeff\Yii3WorkflowDb\Migration\M260722000000CreateWorkflowTransitionsTable
```

`yiisoft/db-migration` stores the applied migration's class name verbatim in the
`migration` table. Without the two steps below, `migrate:up` sees the namespaced
class as a *new* migration and fails with "table already exists".

### 1. Rewrite the applied migration's name

```sql
UPDATE migration
SET name = 'Rasuvaeff\\Yii3WorkflowDb\\Migration\\M260722000000CreateWorkflowTransitionsTable'
WHERE name = 'M260722000000CreateWorkflowTransitionsTable';
```

Run this **before** the first `migrate:up` on 2.0. If you have never applied the
migration, skip it — there is nothing to rename.

### 2. Register by namespace instead of by path

```diff
 MigrationService::class => [
-    'setSourcePaths()' => [[__DIR__ . '/../vendor/rasuvaeff/yii3-workflow-db/migrations']],
+    'setSourceNamespaces()' => [['Rasuvaeff\\Yii3WorkflowDb\\Migration']],
 ],
```

The path form no longer resolves: `migrations/` is gone and the class lives
under `src/Migration/`, autoloaded via PSR-4.

### 3. Remove any DI definition of the migration

```diff
-M260722000000CreateWorkflowTransitionsTable::class => [
-    '__construct()' => ['table' => 'my_table'],
-],
```

That recipe was documented in 1.x and **never worked** — the migration is built
by `Injector::make()`, which resolves arguments by type and ignores container
definitions keyed by the migration's class. It also makes the container fatal at
build time in every request, because the class is not autoloadable until the
migration runner requires it.

Set the table name in params instead; the same value now reaches the migration
and `DbTransitionLog`:

```php
'rasuvaeff/yii3-workflow-db' => [
    'table' => 'my_table',
    'table_prefix' => '',
],
```

### Defaults are unchanged

The default table and index names are exactly what 1.x produced, so this release
needs no schema migration — only the `migration` table row above.
