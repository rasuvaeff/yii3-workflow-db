# rasuvaeff/yii3-workflow-db

![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/yii3-workflow-db?label=stable)
![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/yii3-workflow-db?label=downloads)
![Build](https://github.com/rasuvaeff/yii3-workflow-db/actions/workflows/build.yml/badge.svg)
![Static analysis](https://github.com/rasuvaeff/yii3-workflow-db/actions/workflows/static-analysis.yml/badge.svg)
![License](https://img.shields.io/packagist/l/rasuvaeff/yii3-workflow-db?label=license)

Бэкенд хранения для [`rasuvaeff/yii3-workflow`](https://github.com/rasuvaeff/yii3-workflow):
история переходов в `yiisoft/db` и защита от повторов, ставшая ограничением БД,
а не проверкой в коде.

> Используете AI-ассистента? [llms.txt](llms.txt) — компактный API-справочник,
> созданный для LLM.

[English version](README.md)

## Что делает

- **Биндит `TransitionLog`.** Ядро сознательно оставляет интерфейс несвязанным;
  установка этого пакета включает аудит и идемпотентность.
- **Пишет по строке на каждый закоммиченный переход** — `symfony/workflow`
  хранит только текущий marking, истории у него нет.
- **Делает идемпотентность инвариантом БД.** Уникальный индекс по
  `(workflow, subject_id, idempotency_key)` решает гонку, которую не может
  решить проверка «сначала посмотрел, потом записал»: у проигравшего INSERT
  падает, а ядро трактует это как повтор.
- **Поставляет миграцию** и команду `workflow:transitions:prune`, потому что
  таблица, которую никто не читает обратно, растёт вечно.

## Требования

- PHP 8.3 / 8.4 / 8.5
- `rasuvaeff/yii3-workflow` ^1.0
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.0
- `symfony/console` (для команды очистки), `psr/clock`

## Установка

```bash
composer require rasuvaeff/yii3-workflow-db
```

`yiisoft/config` сам свяжет `TransitionLog` с `DbTransitionLog`. Затем миграции:

Миграции лежат в namespace `Rasuvaeff\Yii3WorkflowDb\Migration` и
регистрируются по нему:

```php
// config/common/di/migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [['App\\Migration', 'Rasuvaeff\\Yii3WorkflowDb\\Migration']],
    ],
];
```

```bash
./yii migrate:up
```

| Миграция | Что делает |
|---|---|
| `M260722000000CreateWorkflowTransitionsTable` | таблица и индексы |
| `M261231000000MakeWorkflowTransitionKeysCaseSensitive` | MySQL и MariaDB сравнивают `workflow`, `subject_id` и `idempotency_key` побайтно; на других базах ничего |

Вторая на MySQL и MariaDB перестраивает таблицу, переходы на это время ждут.
Обновление большой таблицы — в [UPGRADE.md](UPGRADE.md).

`yiisoft/db-migration` строит миграцию через `Injector::make()`, поэтому она
получает value object имени таблицы из контейнера так же, как и лог —
никакой ручной проводки сверх `setSourceNamespaces()` выше не нужно.

> **Не настраивайте миграцию через DI-контейнер.**
> `M...::class => ['__construct()' => ['table' => ...]]` не работает: миграцию
> создаёт `Injector::make()`, который резолвит аргументы по типу и никогда не
> читает определение контейнера по имени класса самой миграции. Хуже того,
> добавление такого определения роняет контейнер на этапе сборки в **каждом**
> запросе, потому что класс не автозагружается, пока его не подключит раннер
> миграций. Этот рецепт был описан в 1.x и никогда не работал.

## Конфигурация

```php
// config/common/params.php
return [
    'rasuvaeff/yii3-workflow-db' => [
        'table' => 'workflow_transitions',
        'table_prefix' => '',    // добавляется перед `table`; например 'rsv_' → rsv_workflow_transitions
        'retentionDays' => 90,   // значение по умолчанию для workflow:transitions:prune
    ],
];
```

## Схема

| Колонка | Тип | Заметка |
|---|---|---|
| `id` | bigint PK | порядок вставки = хронология |
| `workflow` | string(64) | имя автомата |
| `subject_id` | string(128) | из `SubjectIdentity::workflowSubjectId()` |
| `transition` | string(64) | применённый переход |
| `from_place` / `to_place` | string(512) | для сетей Петри — через запятую |
| `at` | string(30) | ATOM, нормализованный в UTC, поэтому сортировка лексикографическая на любом драйвере |
| `idempotency_key` | string(128), nullable | NULL повторяется свободно, значение — уникально в пределах субъекта |

Индексы: `(workflow, subject_id, id)` для истории субъекта, `(at)` для очистки и
отчётов, и **уникальный** `(workflow, subject_id, idempotency_key)`.

Метки времени переводятся в UTC перед записью: при плавающем смещении
(переход на летнее время, app-серверы в разных часовых поясах) строковый
порядок, на который опирается очистка, сломался бы.

Миграция подстраивает уникальный индекс под драйвер. MySQL, PostgreSQL и SQLite
считают NULL в уникальном индексе различными — обычного индекса достаточно,
чтобы строки без ключа повторялись свободно; MSSQL и Oracle считают их равными,
поэтому там индекс покрывает только строки с ключом (filtered index в MSSQL,
function-based в Oracle). Тесты гоняются на SQLite, PostgreSQL, MySQL и MariaDB —
ветки MSSQL/Oracle считайте best-effort и проверьте в своём окружении. Их
collation не меняется: если ваша не различает регистр, как обычная по умолчанию
в MSSQL, ключи и объекты, которые отличаются только регистром, — одно и то же.

На MySQL и MariaDB у трёх ключевых колонок точная collation
(`utf8mb4_0900_bin`, `utf8mb4_nopad_bin`): регистр, диакритика и пробелы в конце
различаются. Если создаёте таблицу сами, сделайте так же и назовите уникальный
индекс `uq_<table>_idempotency`: по этому имени распознаётся проигранная гонка.

Текст в PostgreSQL не может содержать байт NUL: там `append()`,
`hasIdempotencyKey()` и `forSubject()` бросают `InvalidArgumentException` на
значение с ним.

## Использование

На стороне вызова ничего не меняется — тот же API ядра, только теперь он
записывает и проверяет:

```php
$workflow = $registry->get('order');

if (!$workflow->applyOnce($order, 'ship', idempotencyKey: $requestId)) {
    return;   // повтор: так решила либо проверка, либо уникальный индекс
}
```

Чтение истории за пределами интерфейса `TransitionLog`:

```php
use Rasuvaeff\Yii3WorkflowDb\DbTransitionLog;

$log->forSubject('order', $order->getId());   // хронологически
$log->latest('order', limit: 50, offset: 0);  // свежие первыми, для админки
$log->count('order');                         // всего строк, для пейджера
$log->prune(new DateTimeImmutable('-90 days'));
```

### Транзакции

Строка аудита пишется внутри `apply()`, то есть **после** того, как объект уже
изменён в памяти. Если уникальный индекс отклонит запись, `applyOnce()` вернёт
`false`, а объект в памяти уже «уехал». К этому моменту отработали и слушатели
перехода. `WorkflowTransaction` держит всё это в одной транзакции: замыкание
`then` выполняется, только если переход применился, иначе всё откатывается:

```php
use Rasuvaeff\Yii3WorkflowDb\WorkflowTransaction;

final readonly class ShipOrderHandler
{
    public function __construct(
        private WorkflowRegistry $registry,
        private WorkflowTransaction $transaction,
    ) {}

    public function handle(Order $order, string $requestId): void
    {
        $this->transaction->applyOnce(
            $this->registry->get('order'),
            $order,
            'ship',
            $requestId,
            then: fn() => $this->orders->save($order),
        );
    }
}
```

Упавший `save()` откатывает и строку аудита, поэтому ключ не сжигается и повтор
может пройти. После `false` объект нужно выбросить.

Вручную — бросайте исключение, чтобы транзакция откатилась. Обычный `return`
закоммитит строки, которые записали слушатели проигравшего вызова:

```php
try {
    $this->db->transaction(function () use ($order, $requestId): void {
        if (!$this->registry->get('order')->applyOnce($order, 'ship', $requestId)) {
            throw new AlreadyApplied();   // ваше исключение
        }

        $this->orders->save($order);
    });
} catch (AlreadyApplied) {
    return;
}
```

Чего транзакция не решает:

- **Разные ключи не исключают друг друга.** Два запроса загрузили один заказ и
  вызвали `ship` и `cancel` каждый со своим ключом: оба успешны, побеждает
  последнее сохранение. Блокируйте строку при загрузке (`SELECT ... FOR UPDATE`
  в той же транзакции) или сохраняйте с проверкой версии.
- **Слушатель `TransitionReplayed` работает внутри транзакции, которую
  откатят.** Записанное через то же соединение пропадёт. Считайте и логируйте
  там, а пишите после того, как `applyOnce()` вернул `false`.
- **Почта, очереди и другие системы не откатываются.** Слушатели проигравшего
  вызова уже отработали: отправляйте такое после того, как вызов вернул `true`.
- **Слушателю, который применяет следующий переход** того же объекта, нужен
  `rasuvaeff/yii3-workflow` 1.2.0. До неё оба получали один ключ, и вызов
  возвращал `false`.

### Очистка

```bash
./yii workflow:transitions:prune                      # настроенный срок хранения
./yii workflow:transitions:prune --older-than=30
./yii workflow:transitions:prune --older-than=30 --dry-run
```

Очистка стирает и idempotency-ключи: запрос, повторённый с ключом старше окна
хранения, будет применён заново. Держите окно длиннее самого долгого
правдоподобного повтора (ретраи клиента, redelivery очередей).

## Безопасность

Строки пишутся из событий workflow, а не из пользовательского ввода; все запросы
параметризованные, через `yiisoft/db`. История — источник аудита: не давайте
пользователю БД приложения право `DELETE` на эту таблицу, если он не запускает
команду очистки, и помните, что `subject_id` может идентифицировать человека —
срок хранения это решение про приватность, а не только про место на диске.

## Примеры

См. [`examples/`](examples/) — исполняемый скрипт на in-memory SQLite.

## Разработка

```bash
make install
make build       # validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make test-integration
make mutation    # нужен pcov; Makefile его ставит
```

Unit- и интеграционные тесты идут на in-memory SQLite. `make build` запускает
unit-набор; для интеграционного используйте `make test-integration`. Collation и
проигранные гонки видны только на настоящем сервере: `CrossDatabaseTest`
работает, когда `WORKFLOW_TEST_DB` — `mysql`, `mariadb` или `pgsql` (CI гоняет
все три; база и пароль `workflow`, порт в `WORKFLOW_TEST_PORT`). PHP и Composer на
хосте нет — все цели выполняются в Docker-образе `composer:2`.

## Лицензия

BSD-3-Clause. См. [`LICENSE.md`](LICENSE.md).
