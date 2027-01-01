# MoonTrail · Справочник

[← MoonTrail](README.ru.md)

## Возможности

MoonTrail — пакет для Laravel/Eloquent, а не только модуль MoonShine. По умолчанию работает без UI; доступны адаптеры MoonShine и Livewire.

| Возможность | Контракт |
|---|---|
| Версии | Снимки поддерживаемых безопасных атрибутов при событиях Eloquent; массовые SQL-операции не отслеживаются |
| Сравнение | Авторизованное сравнение безопасных полей; защищённые поля, имена авторов и произвольные старые описания скрыты |
| Откат | Транзакционное восстановление разрешённых полей с проверкой актуального состояния, валидацией и одноразовым подтверждением |
| Журнал | Native database, stock Spatie, none или явно настроенный custom; интерфейс требует доверенного scope и права на каждую запись |
| Хранение | Устойчивый ledger, монотонные номера версий, неизменяемая связь собственных событий с версиями, безопасная очистка без повторного использования идентичности |
| UI | Лента и диффы на английском и русском; MoonShine или Livewire; headless без зависимостей от админки |

См. [границы безопасности](docs/security-record-boundary.md) и [обновление и восстановление](docs/upgrade.md).

---

## Когда MoonTrail не стоит использовать

Не используйте MoonTrail, когда:
- нужен только базовый CRUD-журнал без снапшотов версий и rollback;
- нельзя гарантировать консистентность Eloquent-моделей (кастомное хранилище без инвариантов на уровне модели);
- откат должен выполняться только через доменные бизнес-процессы;
- политика запрещает хранение аудита, и окно очистки (pruning) недопустимо.

MoonTrail оптимизирован под административный аудит с явными снапшотами версий и проверками безопасности отката.

---

## Гайд по выбору драйвера

Выбирайте бэкенд по операционным потребностям:

- `spatie`:
  - лучший выбор, если вы уже используете `spatie/laravel-activitylog`;
  - совместимость с богатой экосистемой;
  - выбор по умолчанию для большинства Laravel-приложений.

- `database`:
  - без зависимости от Spatie;
  - предсказуемая схема под контролем MoonTrail;
  - хорош для минимальных развёртываний и переносимости пакета.

- `custom`:
  - используйте, когда путь чтения/записи должен интегрироваться с существующим корпоративным аудит-хранилищем;
  - минимально необходимые биндинги: `ActivityLoggerContract`, `ActivityQueryContract`;
  - опциональные legacy-биндинги совместимости остались, но устарели.

- `none`:
  - отключает запись журнала активности;
  - ветки версионирования/rollback продолжают работать, где применимо.

- `auto`:
  - резолвится в `spatie`, если он установлен, иначе в `database`;
  - boot-лог явно фиксирует итоговый резолв.

---

## UI-адаптеры

MoonTrail поставляется с тремя взаимозаменяемыми UI-адаптерами, настраиваемыми ключом `ui_adapter` в `config/moontrail.php`:

| Адаптер | Значение | Что даёт | Требует |
|---|---|---|---|
| Headless | `headless` | Ничего визуального — только версионирование, логирование, rollback и программный API. По умолчанию. | — |
| MoonShine | `moonshine` | Ресурс и страницы журнала, вкладка истории (`WithMoonTrailTab`), rollback UI, HTTP-эндпоинты, пункт меню | `moonshine/moonshine` |
| Livewire | `livewire` | Автономные Livewire-компоненты: `moontrail-index`, `moontrail-timeline`, `moontrail-timeline-modal`, `moontrail-diff-modal`, `moontrail-detail-modal` | `livewire/livewire` |

Поведение по адаптерам:

- **Роуты и эндпоинты rollback/diff регистрируются только в `moonshine`-адаптере** (они зависят от `moonshine.*`-конфига для префикса и middleware). См. [HTTP-эндпоинты](#http-эндпоинты).
- Trait `WithMoonTrailTab` и MoonShine-компонент `ActivityTimeline` имеют смысл только в `moonshine`-адаптере — они добавляют MoonShine-компоненты на detail-страницу ресурса MoonShine.
- `headless` — для использования только через API: оставьте `HasMoonTrailVersioning`/`HasMoonTrail` на моделях и используйте [Программный API](#программный-api).
- В режиме `livewire` монтируйте зарегистрированные компоненты в своих Blade-вьюхах. Индекс поддерживает `showKpi`, `onlyLogName` — см. [Отдельные журналы](#отдельные-журналы).

### Выбор адаптера

```bash
php artisan moontrail:install            # спросит UI-адаптер и логгер
php artisan moontrail:install --ui=moonshine --logger=database
```

Или задайте напрямую в `config/moontrail.php`:

```php
'ui_adapter' => 'moonshine', // headless | moonshine | livewire
```

> **Legacy-опубликованные конфиги:** конфиги, опубликованные до разделения на адаптеры,
> не содержат ключа `ui_adapter`. Только в существующем legacy-конфиге при подтверждённой поддерживаемой версии MoonShine (^4.18.2 или ^5.0) автоматически выбирается `moonshine`. Новая установка или неподдерживаемая/неизвестная версия остаются в `headless`. Явный выбор неподдерживаемого MoonShine завершится понятной ошибкой до регистрации UI. Задайте `ui_adapter` явно; headless не зависит от MoonShine.

> **Смена `ui_adapter`** влияет на то, какие вьюхи и роуты регистрируются. После смены сбросьте кеши:
> `php artisan optimize:clear`.

---

## Матрица поведения по окружениям

| Контекст | Поведение |
|---|---|
| HTTP | ошибки rollback/prune — явные исключения (без тихого no-op), конфликт и валидация мапятся в HTTP-коды |
| CLI | `moontrail:prune` — fail-fast (`--days > 0`, без конфликтующих флагов), завершается с ошибкой на некорректном вводе |
| Очереди/Jobs | исключения сервисов распространяются из VersionManager/RollbackService, если job их не ловит |
| Local | резолв рантайма и lifecycle-логи пишутся со структурным контекстом для отладки |
| Production | те же fail-fast правила; логи остаются структурными и лаконичными (runtime/observer/rollback/prune lifecycle) |

---

## Стратегия опций фильтров

В защищённом UI опции вычисляются только из разрешённого scope, общие сырые кеши обходятся. Статические опции пересекаются с реально доступными значениями. Сырой кеш требует доверенной привязки ActivityCacheNamespace; Redis использует fenced-refresh, а неподдерживаемые хранилища обходят публикацию.

`config/moontrail.php` содержит `filter_options.strategy`:

- `database_distinct` (по умолчанию): опции загружаются DISTINCT-запросами;
- `static`: опции берутся из статических массивов, DISTINCT-запрос не выполняется.

Конфиг статических значений:

```php
'filter_options' => [
    'strategy' => 'static',
    'static' => [
        'log_names' => ['default', 'security'],
        'events' => ['created', 'updated', 'deleted'],
        'subject_types' => [App\\Models\\Post::class],
        'causer_types' => [App\\Models\\User::class],
    ],
],
```

Опциональный кеш для distinct-стратегии:

```php
'filter_options' => [
    'strategy' => 'database_distinct',
    'cache' => [
        'enabled' => true,
        'ttl' => 60, // секунды
    ],
],
```

Устаревшие ключи предупреждений остались как fallback для database-стратегии:
- `ui.warn_on_expensive_distinct_values`
- `ui.distinct_values_warn_threshold`

---

## Custom-режим (минимально необходимые биндинги)

Для `activity_logger=custom` MoonTrail требует только:
- `ActivityLoggerContract`
- `ActivityQueryContract`

Legacy-контракты совместимости:
- `ActivityQueryUiContract`
- `ModelBackedActivityQueryContract`

Это устаревшие слои совместимости, больше не требуемые boot-валидацией пакета.

### Пример custom-логгера

```php
<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;

final class MyCustomLogger implements ActivityLoggerContract
{
    public function log(Model $model, string $event, array $data = []): ?int
    {
        // Запишите в своё аудит-хранилище и верните id активности, если он есть.
        return null;
    }
}
```

```php
<?php

// app/Providers/AppServiceProvider.php
use App\Logging\MyCustomLogger;
use App\Queries\MyCustomActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;

public function register(): void
{
    $this->app->bind(ActivityLoggerContract::class, MyCustomLogger::class);
    $this->app->bind(ActivityQueryContract::class, MyCustomActivityQuery::class);
}
```

```php
// config/moontrail.php
'activity_logger' => 'custom',
```

MoonTrail резолвит эти биндинги в рантайме и использует их для записей observer'а и запросов UI/read-пути.

---

## Гарантии поведения и ломающие изменения

Текущие гарантии:
- `overflow_strategy=prevent` проверяет лимит **до вставки** и бросает `VersionLimitExceededException`;
- rollback с пустым эффективным payload бросает `NoChangesToRollbackException` (без фальшивого успеха);
- prune — строгий fail-fast на некорректном вводе;
- резолв бэкенда в рантайме логируется с configured/resolved драйвером и моделью активности;
- `activity_model` в рантайм-метаданных — источник истины для резолва активности ресурса/prune/версий моделей.

Ломающие изменения поведения, которые нужно учесть:
- custom-режим больше не требует устаревшие UI/model-backed query-биндинги;
- стратегия prevent теперь бросает исключение вместо «предупредить и продолжить»;
- rollback для guarded/без-fillable модели теперь падает явно, а не молча ничего не делает.

---

## Требования

- **PHP** 8.2+ для Laravel 12; 8.3+ для Laravel 13 (MoonShine 5 требует PHP 8.4).
- **Laravel framework** 12 или 13. Laravel 11 (PHP 8.2+) вышел из поддержки и оставлен только для проверки совместимости со старым кодом, не рекомендуется для production. Отдельные компоненты Illuminate не поддерживаются.
- **Brick Math** — обязательная runtime-зависимость; Composer подбирает версию вместе с установленным Laravel. Для headless-режима не нужны админка, сторонний логгер или dev-пакеты.
- **MoonShine** 4.18.2+ или 5.x, опционально. Более ранние 4.x не поддерживаются: [уязвимость GHSA-54q6-6rhc-7gc4](https://github.com/moonshine-software/moonshine/security/advisories/GHSA-54q6-6rhc-7gc4) исправлена в 4.18.2.
- **spatie/laravel-activitylog** 4.7+ (опционально; используется по умолчанию, если установлен)
- **Tailwind CSS**, настроенный в host-приложении (нужен для стилей UI пакета)
- **Alpine.js** в host-приложении (нужен для rollback-модалки и JSON-контролов expand/copy)

### Проверенная совместимость кандидата

Физические версии PHP: 8.2.37, 8.3.38, 8.4.29. Проверены Laravel 11.57.2 (только legacy/EOL), 12.78.0, 13.50.0 (PHP 8.3+), Livewire 3.8.15, MoonShine 4.18.2 и 4.21.1; MoonShine 5.0.0 и 5.1.0 на PHP 8.4 и Laravel 12/13, а также Laravel 11 (только legacy/EOL-тест); stock Spatie 4.12.3. Это проверенные точки, не все возможные сочетания. MoonShine 4.8 исключён из-за upstream advisory, Laravel 13 + PHP 8.2 несовместимы.

| Проверка | Результаты приёмки PR #5 |
|---|---|
| Установка фактического ZIP без dev | 38 PASS, 3 исключения безопасности, 1 upstream несовместимость |
| Браузер/серверная авторизация | 18 сценариев, 36 фаз с холодным/прогретым кешем |
| Обновление 1.3.2 и восстановление | 6 сценариев native/stock Spatie × SQLite 3.40.1, MySQL 8.0.46, PostgreSQL 19.0 |
| Установка и полный цикл | 7 сценариев, включая PostgreSQL+Redis 7.4.12 (PhpRedis 6.2.0) |
| Исходники | 614 тестов, 2497 утверждений в контрольном окружении с зафиксированными зависимостями; 12 дополнительных stable dev-окружений |
| GitHub CI | 24/24 задания успешно, включая обязательную итоговую проверку точного кандидата |

Физические сценарии БД выполнены на PHP 8.3.38 (native Laravel 12.78.0, stock Spatie Laravel 13.50.0). [PR #5](https://github.com/tikhomirov/moontrail/pull/5), принятый кандидат `8f8daa12961ccc360c46a8befad01e6f28acddaa`, прошёл независимое ревью Astra High и [GitHub CI](https://github.com/tikhomirov/moontrail/actions/runs/53064101426). В наборе приёмки установленных пакетов: 69 реально успешных сценариев, 3 исключения безопасности и 1 upstream-несовместимость; исключения не считаются успешными сценариями. Результаты относятся к точному принятому кандидату и проверенным сочетаниям версий; они не гарантируют отсутствие CVE или готовность любой конфигурации host-приложения. Развёртывание на production-сайтах клиентов не заявлено. Laravel 11 EOL не рекомендуется для production.

### Требования к frontend в host-приложении (важно)

Пакет следует обычному подходу Laravel-пакетов:
- Blade-вьюхи используют inline Tailwind-классы
- внутри пакета нет frontend-сборки (`package.json`, Vite, Tailwind build pipeline)
- компиляция CSS — ответственность host-приложения

Добавьте пути пакета в `content` вашего `tailwind.config.*`:

```js
content: [
    './resources/**/*.blade.php',
    './app/**/*.php',
    './vendor/tikhomirov/moontrail/resources/**/*.blade.php',
    './vendor/tikhomirov/moontrail/src/**/*.php',
]
```

Без этих путей элементы UI (бейджи, секции, timeline, diff-таблица) могут рендериться без стилей.

> При path-репозитории (`"tikhomirov/moontrail": "@dev"` → `../moontrail`) Composer
> симлинкует пакет в `vendor/tikhomirov/moontrail`, поэтому те же `content`-пути
> работают без изменений.

---

## Установка

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

Пакет подключается автодискавери Laravel. Ручная регистрация провайдера не нужна.

### Миграции

Выберите логгер в конфигурации до выполнения `php artisan migrate`. Миграции ядра регистрируются автоматически, миграции собственного журнала — только при фактическом логгере `database`. Ядро также создаёт реестр версий, подтверждения отката и схему смешанных идентификаторов. Основные таблицы данных:

| Таблица | Создаётся | Когда нужна |
|---|---|---|
| `model_versions` | `2024_01_01_000001_create_model_versions_table.php` | Всегда (версионирование/rollback) |
| `moontrail_activity_log` | `2024_01_01_000002_create_moontrail_activity_log_table.php` + добавочные миграции выравнивания, индексов, расширения ключей и подготовки происхождения | Только для логгера `database` (`activity_logger=database`) |

Ключевые колонки `model_versions` (пригодятся при отладке цепочки история/diff): `versionable_type`/`versionable_id` (полиморфная связь с моделью), `version` (номер в рамках записи), `snapshot` (полный JSON атрибутов), `activity_id` (nullable-ссылка на соответствующую строку активности — у начальных версий может отсутствовать), `event`, `is_rollback`, `rollback_to_version`, `author` morphs.

Если предпочитаете держать миграции в `database/migrations` своего приложения (для ревью или правок), опубликуйте их:

```bash
php artisan vendor:publish --tag=moontrail-versions
php artisan migrate
```

> **Примечание:** пока вы не опубликовали копии с теми же именами файлов, миграции выполняются из каталога пакета; опубликованные копии получают приоритет. Не публикуйте и не правьте копии без намерения владеть ими — после публикации обновления файлов миграций придётся мержить вручную.

Для стандартного Spatie сначала установите и мигрируйте его собственную таблицу. На новой установке пакет не изменяет внешнюю таблицу автоматически. В окне обслуживания с остановленными процессами записи и проверенной резервной копией явно выполните:

```bash
php artisan moontrail:prepare-activity --logger=spatie --database=<фактическое-подключение>
```

Команда добавляет только nullable-поля корреляции и привязки и уникальный индекс корреляции. Она отклоняет неправильное подключение, отсутствующую или нестандартную таблицу, неподходящие ключи и отсутствие индексов subject/causer. Ключи внешнего Spatie не расширяются автоматически: схему выбирает владелец приложения (varchar для смешанных decimal, UUID и ULID). До подготовки совместимого хранилища запись активности пакетом запрещена. При позднем переходе на native сначала выберите `database`, перезапустите приложение с новым конфигом и выполните миграции. Если нужная миграция ранее была отмечена выполненной без таблицы, команда `moontrail:prepare-activity --logger=database --database=<фактическое-подключение>` дополнительно подготовит существующую native-таблицу без повторного запуска старых миграций. Для явной публикации native доступен тег `moontrail-native-activity`.

Историческая объединённая миграция `2026_12_31_000007_add_activity_provenance.php` остаётся неизменной, но не регистрируется и не публикуется автоматически на новой установке. Существующие записи реестра миграций и копии в приложении сохраняются; новые миграции ядра/native добавочные. Перед обновлением проверьте ещё не выполненные старые опубликованные миграции: историческая 000007 могла подготовить имеющуюся таблицу Spatie на том же подключении. Не перезаписывайте и не запускайте повторно уже установленные миграции.

Перед расширением ключей остановите все записи, включая очереди, сторонние SQL-процессы и очистку истории, проверьте полную резервную копию и отдельно сохранённый актуальный манифест реестра. Миграция сохраняет UUID хранилища, поколения/счётчики версий, числовые ID строк журнала и версий, исходные V1 привязки. Миграция 000011 сохраняет постоянные квитанции использованных корреляций без содержимого журнала; их состояние учитывается в актуальном манифесте резервной копии. Не удаляйте эти квитанции. До DDL фиксируются контрольные хеши данных, индексов и реестра, а также доказанные native-привязки. Эпоха отката меняется только после точной проверки. Прерванная миграция остаётся недоступной до безопасного возобновления. При расхождении данных восстановите проверенную копию, не пересоздавайте доказательства или признак готовности вручную. Для понижения версии требуется полное восстановление копии, а не деструктивный rollback схемы. Ограничения описаны в [security record boundary](docs/security-record-boundary.md).

## Заметки о переходе после ребрендинга

Если вы обновляетесь с исходных координат `tikhomirov/moon-trail`:

- обновите `composer.json` на `tikhomirov/moontrail`;
- используйте namespace `MoonShine\\MoonTrail\\...`;
- используйте файл/ключ конфигурации `moontrail`.

Детали миграции — в CHANGELOG.

### Мастер установки

```bash
php artisan moontrail:install
```

Мастер спрашивает UI-адаптер и логгер активности, затем:

- публикует `config/moontrail.php` (пропускает, если файл уже существует — в этом случае выводит напоминание задать `ui_adapter` и `activity_logger` вручную);
- копирует миграции пакета в `database/migrations/`: `model_versions` — всегда, миграции `moontrail_activity_log` — только при выборе логгера `database`.

Что мастер сознательно **не** делает:

- **не** выполняет миграции (запустите `php artisan migrate` сами отдельным шагом развёртывания);
- **не** модифицирует код приложения (никакого патчинга моделей/ресурсов);
- **не** публикует вьюхи, lang-файлы и ассеты (используйте теги `vendor:publish` ниже).

Флаги:

```bash
php artisan moontrail:install --ui=moonshine    # headless | moonshine | livewire
php artisan moontrail:install --logger=database # spatie | database | none
```

Предусловия, проверяемые установщиком: до выбора UI `moonshine` должен быть установлен `moonshine/moonshine`, до UI `livewire` — `livewire/livewire`, до логгера `spatie` — `spatie/laravel-activitylog`.

### Публикация ассетов (опционально)

```bash
# Конфигурация
php artisan vendor:publish --tag=moontrail-config

# Blade views (для кастомизации)
php artisan vendor:publish --tag=moontrail-views

# Переводы
php artisan vendor:publish --tag=moontrail-lang

# CSS-ассеты пакета (стили, подключаемые страницами moonshine-адаптера)
php artisan vendor:publish --tag=moontrail-assets
```

> Тег `moontrail-views` публикует два namespace вьюх: `moontrail` (адаптер-независимые
> вьюхи и Livewire UI) в `resources/views/vendor/moontrail` и `moontrail-moonshine`
> (MoonShine UI, требует `moonshine/moonshine`) в
> `resources/views/vendor/moontrail-moonshine`.

> **Примечание:** если вы публикуете views через `--tag=moontrail-views`, после обновления
> пакета выполните повторную публикацию, чтобы получить изменения шаблонов.
> Либо удалите опубликованные копии — тогда снова будут использоваться оригиналы пакета.
> То же относится к опубликованным CSS-ассетам (`--tag=moontrail-assets --force` для перезаписи).

> Тег `moontrail-assets` копирует `moontrail.css` и логотип в `public/vendor/moontrail`.
> Страницы moonshine-адаптера всегда подключают этот stylesheet — опубликуйте ассеты
> (или отдайте файл самостоятельно), иначе эти страницы рендерятся без стилей.

> **После публикации конфига или вьюх в production** сбросьте кеш приложения:
> ```bash
> php artisan optimize:clear
> ```

---

## Быстрый старт (подробный)

### Шаг 1: Добавьте trait в модель

```php
use MoonShine\MoonTrail\Traits\HasMoonTrail;

class Post extends Model
{
    use HasMoonTrail;

    protected $fillable = ['title', 'body', 'status'];
}
```

Это даёт:
- Логирование активности: `HasMoonTrail` подключает Spatie-опции `LogsActivity` (ниже) и собственного observer'а MoonTrail, который пишет активность через выбранный бэкенд — см. [Выбор логгера активности](#выбор-логгера-активности)
- Снимки безопасных атрибутов при поддерживаемых отслеживаемых событиях Eloquent
- Поддержку rollback (выключена по умолчанию — см. [Включение rollback](#включение-rollback))

**Правило выбора trait:** `HasMoonTrail` compose'ит `HasMoonTrailActivity`, который
жёстко зависит от пакета `spatie/laravel-activitylog` и падает на boot, если его нет —
независимо от значения `activity_logger`. Если Spatie не установлен, используйте
`HasMoonTrailVersioning`. По умолчанию трейт сохраняет только снимки. Чтобы включить журнал событий, см. [пример модели](README.ru.md#быстрый-старт).

```php
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;

class Post extends Model
{
    use HasMoonTrailVersioning;
}
```

### Шаг 2: Добавьте вкладку истории в ресурс MoonShine

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;

class PostResource extends ModelResource
{
    use WithMoonTrailTab;
    // Вкладка истории добавляется на detail-страницу автоматически
}
```

> Этот trait добавляет MoonShine-компонент `Tabs` на detail-страницу ресурса, поэтому
> работает только при выбранном `moonshine` UI-адаптере. Для самостоятельных Livewire-компонентов выберите `livewire`; headless не регистрирует UI, требуется своя авторизованная интеграция — см. [UI-адаптеры](#ui-адаптеры).
> Настройка вкладки: `activityTabLabel()`, `activityTabLimit()`, `activityTabShowRollback()`.

### Шаг 3: Добавьте журнал активности в меню

В вашем `MoonShineLayout`:

```php
use MoonShine\MoonTrail\Support\MoonTrailMenuItem;

protected function menu(): array
{
    return [
        // ...ваши пункты меню...
        MoonTrailMenuItem::make(),
    ];
}
```

`MoonTrailMenuItem` автоматически читает иконку и класс ресурса из конфига.

Выбранная модель может сохранять безопасные снимки поддерживаемых событий Eloquent. История и откат для пользователей остаются закрыты до настройки прав на конкретную запись ниже; глобальный просмотр дополнительно требует доверенного scope.

### Проверка установки

1. `php artisan route:list --name=moontrail` — есть четыре роута `admin/moontrail/*` (moonshine-адаптер).
2. После настройки авторизации записи и discovery provider ниже откройте страницу журнала через меню админки (`MoonTrailMenuItem`).
3. Создайте или обновите отслеживаемую модель и убедитесь, что появилась строка в `model_versions` (`versionable_type`, `snapshot`) и после авторизации запись видна во вкладке истории. Проверьте также отказ в доступе.
4. Ничего не пишется? Проверьте наличие trait на модели, `versioning.enabled` и резолв логгера — см. [Матрица режимов и требований](#матрица-режимов-и-требований) и лог-строку о resolved-драйвере.

---

## Включение rollback

История и откат закрыты по умолчанию. Сначала подтвердите доверенное физически изолированное подключение в `moontrail.authorization.isolated_connection`, настройте фактический guard, разрешённый тип модели и право `view` на конкретный объект. Для записи после soft delete дополнительно нужно `viewMoonTrailArchive`; для окончательно удалённой записи доступ закрыт. Глобальный список требует отдельный `ActivityScopeProvider` (см. [границы безопасности](docs/security-record-boundary.md)); `viewAny` не заменяет проверку объекта.

### Вариант A — `isRollbackAllowed()` в модели (простой)

Только для MoonShine, если нет решения Gate/policy. Явный отказ Gate имеет приоритет. Метод не заменяет `view` и остальных проверок.

### Вариант B — Laravel Policy (рекомендуется для гибкого контроля)

Реализуйте `view(User $user, Post $post)` и `rollback(User $user, Post $post)` по действительным правилам доступа приложения, зарегистрируйте policy через Laravel Gate. Для headless/Livewire opt-in в модели не заменяет policy/Gate.

### Матрица авторизации (secure-by-default)

| Условие | Результат |
|---|---|
| Нет актора, изолированного подключения, доверенного типа или права view | Отказ |
| Любой настроенный isolated log | История версий и откат недоступны |
| Нет отдельного разрешения rollback или проверенной цели | Отказ |
| Устаревшее/повторное/отсутствующее подтверждение | Отказ |

### Когда rollback недоступен

Интерфейс не предлагает действие для текущей версии; недоступная история явно обозначается, а не выдаётся за пустую. Не обходите проверки прямым POST или сырыми ORM-отношениями.

## Механика rollback

### Что происходит при rollback

Встроенный `ConfirmedRollbackContract` выдаёт непрозрачный токен на пять минут, привязанный к конкретной версии, актору, доверенной сессии, состоянию объекта и epoch хранилища. На подтверждении проверяются актуальные права и состояние. Блокировки, серверные правила валидации фактического безопасного payload, сохранение, номер новой версии, очистка и receipt выполняются в одной транзакции. Защищённые значения остаются текущими; неоднозначные вложенные структуры пропускаются. Неподтверждённая или повреждённая связь с активностью не становится rollback-целью по старому activity_id.

### Отмена rollback

Синхронный обработчик `ModelRollingBack` может вернуть false внутри транзакции. Отклонённое сохранение также отменяет операцию; не выполняйте необратимые внешние действия в таких обработчиках. `ModelRolledBack` приходит после внешнего commit.

### HTTP-коды ответов

Контроллер скрывает запрещённые/отсутствующие записи одинаковым 404; конфликт/устаревшее подтверждение — 409; валидация, отмена и отсутствие безопасного изменения — 422. Middleware приложения может перенаправить гостя или отклонить CSRF раньше.

### Правило видимости кнопки rollback

Только допустимая историческая версия, не текущая, при наличии разрешений и доказанной связи. Интерфейс не является заменой серверной проверки.

## HTTP-эндпоинты

Только адаптер MoonShine, префикс по настройке панели (обычно `admin`). Livewire использует свои компоненты, headless не регистрирует UI-маршруты.

| Метод | URL | Действие |
|---|---|---|
| POST | /admin/moontrail/rollback/preview | `modelVersion` → `confirmation` (no-store) |
| POST | /admin/moontrail/rollback | Тот же version ID и токен confirmation, CSRF/сессия |
| GET | /admin/moontrail/versions/{version}/diff | Проверенное сравнение версии |
| GET | /admin/moontrail/{activity}/diff | Проверенное сравнение активности |

---

## Конфигурация

После публикации (`vendor:publish --tag=moontrail-config`):

```php
// config/moontrail.php

return [
    // Какой UI загружать: 'headless' | 'moonshine' | 'livewire' — см. UI-адаптеры.
    'ui_adapter' => 'headless',

    // Бэкенд активности: 'auto' | 'spatie' | 'database' | 'none' | 'custom'
    // (env-переменная MOONTRAIL_LOGGER) — см. Выбор логгера активности.
    'activity_logger' => env('MOONTRAIL_LOGGER', 'auto'),

    // Значения log_name, исключённые из общей истории, её фильтра и итогов KPI.
    'isolated_log_names' => [],

    // Eloquent-модель read-пути при activity_logger = 'custom'.
    'activity_model' => \MoonShine\MoonTrail\Models\MoonTrailActivity::class,

    // true: исключения observer'а глотаются; false (по умолчанию): безопасная диагностика.
    'silent_failures' => false,

    'versioning' => [
        'enabled'           => true,
        'max_versions'      => 50,              // 0 = без лимита
        'overflow_strategy' => 'delete_oldest',  // или 'prevent'
    ],

    'rollback' => [
        // Валидировать данные снапшота по правилам перед восстановлением.
        'validate'      => true,

        // true: rollback без правил валидации запрещён.
        // false (по умолчанию): rollback без правил проходит без валидации.
        'require_rules' => false,
    ],

    'pruning' => [
        'enabled'        => true,
        'retention_days' => 90,
        'schedule'       => 'daily',
    ],

    'ui' => [
        'per_page'                 => 20,
        'date_format'              => 'd.m.Y H:i:s',
        'warn_if_tailwind_missing' => true,
        'hidden_fields'            => ['password', 'remember_token', 'two_factor_secret'],
        'masked_fields'            => ['password', 'remember_token', 'two_factor_secret', 'api_key', 'secret', 'token'],
        'warn_on_expensive_distinct_values' => true,
        'distinct_values_warn_threshold' => 50000,
    ],

    'resource' => [
        'class'     => \MoonShine\MoonTrail\Resources\MoonTrailResource::class,
        'in_menu'   => true,
        'menu_icon' => 'clock',
    ],

    // Отслеживать модели без добавления trait HasMoonTrail.
    'auto_track_models' => [
        // \MoonShine\Laravel\Models\MoonshineUser::class,
    ],

    // Пишут ли auto-tracked модели также строки активности (а не только версии).
    'auto_track' => [
        'log_to_activity' => true,
    ],

    // Модели, показываемые подпунктами в группе меню журнала активности.
    'tracked_models' => [
        // \App\Models\Post::class,
        // \App\Models\User::class,
    ],

    'menu' => [
        // false — полностью скрывает пункт меню.
        'enabled'        => true,
        // Переопределяет подпись группы/пункта меню по умолчанию.
        'label'          => null,
        // Ссылка «Все» (без фильтра); false + нет tracked models скрывает пункт целиком.
        'show_all_item'  => true,
        // false — свернуть подпункты в один пункт верхнего уровня.
        'show_children'  => true,
        // Открыта ли группа меню по умолчанию.
        'default_open'   => false,
        // Модели, скрытые из подпунктов (даже если есть в tracked_models).
        'exclude_models' => [],
    ],

    // Дефолты для мастера moontrail:install.
    'installer' => [
        'safe_mode_default' => true,
        'default_models'    => [/* ... */],
        'non_interactive'   => [/* ... */],
    ],
];
```

> Полный аннотированный конфиг со всеми опциями — в `config/moontrail.php` пакета;
> пример выше перечисляет ключи, наиболее важные для интеграции.

### Отдельные журналы

`isolated_log_names` исключает точные имена журналов из общего списка, фильтров и KPI. Серверный Livewire `onlyLogName` и прямой просмотр активности требуют отдельного Gate `viewMoonTrailIsolatedLog` на объект и имя. Произвольные поля JSON, описания и авторы в пользовательском списке не предоставляются. При любой непустой настройке изолированных журналов вся пользовательская история **версий** и rollback недоступны, даже при полном доступе к отдельному журналу: номера/пробелы могут раскрыть другую историю. Доверенные записи и API сохраняются. См. [границы безопасности](docs/security-record-boundary.md).

### Выбор логгера активности

MoonTrail поддерживает несколько бэкендов логирования. Задайте опцию `activity_logger` в `config/moontrail.php`:

```php
'activity_logger' => env('MOONTRAIL_LOGGER', 'auto'),
```

### Режимы логирования

| Драйвер | Описание |
|---|---|
| `spatie` | Логирование на Spatie (по умолчанию, когда Spatie установлен) |
| `database` | Нативная таблица MoonTrail (`moontrail_activity_log`) |
| `custom` | Свои реализации логгера/запросов |
| `none` | Отключить логирование активности (версионирование работает) |
| `auto` | Рантайм-переключатель: `spatie`, если доступен, иначе `database` |

### Матрица режимов и требований

| Режим | Жёсткие требования | Пишет в | Читает из | Если требование не выполнено |
|---|---|---|---|---|
| `auto` | Ничего. Резолвится в `spatie`, если установлен `spatie/laravel-activitylog`, иначе в `database` | Spatie `activity_log` или `moontrail_activity_log` | Та же таблица, что и для записи | — |
| `spatie` | Установлен `spatie/laravel-activitylog` + накатлена его таблица `activity_log` | Spatie `activity_log` | Spatie `activity_log` | Ошибка рантайма при резолве логгера или запроса |
| `database` | Накатлены миграции MoonTrail (включая `moontrail_activity_log`) | `moontrail_activity_log` | `moontrail_activity_log` | `no such table: moontrail_activity_log` в рантайме |
| `custom` | Биндинги в контейнере `ActivityLoggerContract` **и** `ActivityQueryContract` | Ваша реализация | Ваша реализация | Boot-исключение с перечислением недостающего биндинга |
| `none` | Ничего | Ничего (версионирование работает) | Пустые выборки | — |

> Симптомы несоответствия: `spatie`/`auto` без Spatie → ошибка trait'а
> `HasMoonTrailActivity requires spatie/laravel-activitylog` (см.
> [Troubleshooting](#troubleshooting)); `database` без миграций → отсутствующая таблица.

### Гайд по выбору

- `auto` — если хотите поведение по умолчанию и можете установить/использовать Spatie.
- `spatie` — если проект уже стандартизирован на `spatie/laravel-activitylog`.
- `database` — если нужен MoonTrail без зависимости от Spatie.
- `custom` — если журналы живут во внешнем хранилище или кастомной схеме, и вы предоставляете все нужные контракты.
- `none` — если нужны только версионирование/rollback и ноль записей активности.

> ⚠️ При `custom`-режиме вы ОБЯЗАНЫ забиндить:
> - `ActivityLoggerContract`
> - `ActivityQueryContract`
>
> Legacy-биндинги совместимости опциональны (устарели):
> - `ActivityQueryUiContract`
> - `ModelBackedActivityQueryContract`

**Использование режима `database`:**

```bash
php artisan migrate
```

Задайте `MOONTRAIL_LOGGER=database` в `.env` или обновите конфиг **до миграции**; после смены логгера перезапустите воркеры. В этом режиме UI/Resource/Diff MoonTrail читают из `moontrail_activity_log`.

⚠️ Database-логгер требует поддержку activity-ресурса MoonTrail (v2+).

**Custom-режим (`custom`):**

```php
// В вашем ServiceProvider
$this->app->bind(ActivityLoggerContract::class, MyCustomLogger::class);
$this->app->bind(ActivityQueryContract::class, MyCustomActivityQuery::class);
$this->app->bind(ActivityQueryUiContract::class, MyCustomActivityQuery::class);
$this->app->bind(ModelBackedActivityQueryContract::class, MyCustomActivityQuery::class);
```

Задайте `activity_logger` = `custom`. Если биндингов нет, MoonTrail теперь бросает понятное рантайм-исключение вместо рекурсивного резолва контейнера.

Замечание о read-пути: реализации запросов намеренно держат прямой Eloquent-доступ внутри реализаций `ActivityQueryContract` (`SpatieActivityQuery`, `DatabaseActivityQuery`, кастомные). UI и страницы потребляют только контракт.

### Silent Failures

По умолчанию исключения observer'а сообщаются через безопасную диагностику. Установите `silent_failures` в `true`, чтобы глотать их молча:

```php
'silent_failures' => false, // по умолчанию: репортить ошибки
```

### Rollback и $fillable

Восстанавливаются только допустимые fillable-поля по текущим правилам защиты. Отсутствие безопасного payload — явный отказ.

### Ключевые опции

| Опция | По умолчанию | Описание |
|---|---|---|
| `ui_adapter` | `headless` | Какой UI-слой загружать: `headless`, `moonshine` или `livewire` |
| `activity_logger` | `auto` | Бэкенд активности: `auto`, `spatie`, `database`, `none`, `custom` |
| `versioning.max_versions` | `50` | Максимум снапшотов на экземпляр модели. `0` = без лимита |
| `versioning.overflow_strategy` | `delete_oldest` | Что делать при достижении лимита: `delete_oldest` или `prevent` |
| `rollback.validate` | `true` | Валидировать снапшот по правилам перед восстановлением |
| `rollback.require_rules` | `false` | `true`: rollback без явных правил запрещён |
| `pruning.retention_days` | `90` | Порог возраста по умолчанию для `moontrail:prune`, если `--days` не передан |
| `silent_failures` | `false` | `true`: исключения observer'а глотаются; `false`: безопасная диагностика |
| `ui.warn_if_tailwind_missing` | `true` | Предупреждение в лог, если в Tailwind-конфиге host'а нет `content`-путей пакета |
| `ui.hidden_fields` | `[password, ...]` | Поля, скрытые из diff глобально (вырезаются до записи) |
| `ui.masked_fields` | `[password, ..., token]` | Защищённые поля, исключаемые из хранения и представления |
| `isolated_log_names` | `[]` | Значения `log_name`, исключённые из общей истории, фильтра и итогов KPI |
| `filter_options.cache.enabled` | `false` | Кешировать сырые distinct-опции (только доверенный API и `database_distinct`) |
| `filter_options.cache.ttl` | `3600` | TTL кеша опций фильтров в секундах |
| `auto_track_models` | `[]` | Модели, отслеживаемые автоматически без trait |
| `auto_track.log_to_activity` | `true` | `false`: auto-tracked модели пишут только версии, без строк активности |
| `tracked_models` | `[]` | Модели-подпункты меню журнала активности (также auto-tracked) |
| `menu.enabled` / `menu.default_open` | `true` / `false` | Видимость пункта меню и начальное состояние группы |

---

## Настройка модели

### Отслеживать только выбранные поля

```php
class Post extends Model
{
    use HasMoonTrail;

    protected static array $logAttributes = ['title', 'body', 'status'];
    protected static bool $logOnlyDirty = true;
}
```

### Исключить поля из снапшотов версий

```php
public function getVersionExcludedFields(): array
{
    return ['cached_data', 'temp_token'];
}
```

---

## Auto-Tracking (без trait)

Для сторонних моделей, которые нельзя менять (например `MoonshineUser`), используйте конфиг:

```php
'auto_track_models' => [
    \MoonShine\Laravel\Models\MoonshineUser::class,
],
```

Пакет подключает observer при boot — без trait и правок кода.

Модели из `tracked_models` тоже получают observer (слитно с `auto_track_models`) **и**
появляются подпунктами в группе меню журнала активности — каждая с отфильтрованным
представлением только по активности этой модели.

Модели, уже использующие `HasMoonTrail`, auto-tracking'ом пропускаются: trait
подключает observer сам.

---

## Настройка меню

Пункт/группа меню журнала активности управляется блоком `menu` в `config/moontrail.php`
(см. [Конфигурация](#конфигурация)). Сам пункт добавляется `MoonTrailMenuItem::make()`
в меню вашего `MoonShineLayout`:

| Опция | По умолчанию | Эффект |
|---|---|---|
| `menu.enabled` | `true` | `false` полностью скрывает пункт меню |
| `menu.label` | `null` | Переопределяет подпись группы/пункта по умолчанию |
| `menu.show_all_item` | `true` | Ссылка «Все» без фильтра; `false` + нет tracked models скрывает пункт целиком |
| `menu.show_children` | `true` | `false` сворачивает подпункты в один пункт верхнего уровня |
| `menu.default_open` | `false` | Открыта ли группа по умолчанию (состояние сохраняется в `localStorage`) |
| `menu.exclude_models` | `[]` | Модели, скрытые из подпунктов, даже если есть в `tracked_models` |

Подпункты берутся из `auto_track_models` + `tracked_models`. Класс ресурса, иконка и
регистрация в меню — из блока `resource` (`class`, `menu_icon`, `in_menu`).

---

## Программный API

Примеры ниже предназначены для доверенного серверного кода или локального Tinker. Для пользовательской выдачи нужны отдельная авторизация записи и безопасное представление, не сырые DTO/ORM.

Guarded-отношения `versions`, `latestVersion` и обратное `versionable` поддерживают прямое чтение и ограниченный eager-load (до 40 конкретных полностью загруженных объектов на пакет). Последняя версия выбирается до фильтрации. Коррелированные `withCount`, `whereHas`, `has` и аналогичные проверки не могут доказать поколение объекта и явно отклоняются. Используйте `versions()->count()` или `exists()` у конкретного проверенного объекта. Не обходите проверки сырым builder и не исключайте поля идентичности. См. [границы безопасности](docs/security-record-boundary.md).

### Diff Viewer

```php
use MoonShine\MoonTrail\Diff\DiffComputer;

// Из двух массивов атрибутов
$changes = DiffComputer::compute(
    before: ['name' => 'Old', 'status' => 'draft'],
    after:  ['name' => 'New', 'status' => 'draft'],
    hiddenFields: ['password'],
);

// Только доверенный код: $activity — ранее полученная stock Activity,
// $post — проверенный конкретный объект.
// Адаптируем модель к ActivityRecordContract.
$record = app(\MoonShine\MoonTrail\Support\ActivityRecordFactory::class)->fromModel($activity);
$changes = DiffComputer::fromActivity($record, $post);

// Рендер в HTML
$html = app(\MoonShine\MoonTrail\Contracts\DiffRendererContract::class)->render($changes);
```

Каждый `FieldChange` содержит: `field`, `oldValue`, `newValue` и `type` (`Added`, `Modified`, `Removed`, `Unchanged`).

### VersionManager

```php
use MoonShine\MoonTrail\Contracts\VersionManagerContract;

$manager = app(VersionManagerContract::class);

// $post — конкретная существующая модель, обычные события уже создали версии.
$v1 = $manager->getVersion($post, 1);
$v2 = $manager->getVersion($post, 2);
if ($v1 !== null && $v2 !== null) {
    $diff = $manager->diff($v1, $v2);
    $currentDiff = $manager->diffWithCurrent($v1, $post);
}
```

### RollbackService

`RollbackService::rollback()` и сырые отношения версий — доверенный внутренний API, не пользовательский endpoint. Для собственного headless UI используйте [подтверждённый API](docs/security-record-boundary.md#v1b-confirmed-rollback-and-transaction-boundary), с авторизованным ID, объектом, доверенным серверным контекстом и `RollbackRulesProvider`. Не принимайте контекст/правила от клиента и не подменяйте подтверждение номером версии. Для MoonShine и Livewire применяется встроенный поток подтверждения.

---

## События

`ModelRollingBack` — синхронное событие veto внутри транзакции. `ActivityLogged`, `VersionCreated` и `ModelRolledBack` для встроенного хранилища отправляются только после внешнего успешного commit, не при отмене. Ссылки на модели в событиях предназначены для доверенного кода, не сериализуйте их клиенту. Уведомления не гарантируют доставку после аварии процесса; при необходимости используйте собственный outbox.

---

## Artisan-команды

```bash
# Очистка записей старше config('moontrail.pruning.retention_days')
php artisan moontrail:prune

# Свой период хранения
php artisan moontrail:prune --days=30

# Выборочная очистка
php artisan moontrail:prune --versions-only
php artisan moontrail:prune --activity-only

# Очистка по конкретной модели
php artisan moontrail:prune --model="App\Models\Post"

# Интерактивный установщик
php artisan moontrail:install
```

Расписание в `routes/console.php`:

```php
Schedule::command('moontrail:prune')->daily();
```

Конфигурация очистки:

```php
'pruning' => [
    'enabled' => true,
    'retention_days' => 30,
    'schedule' => 'daily',
],
```

CLI `--days` переопределяет настроенный срок хранения только при явном указании положительного десятичного целого числа (например, `--days=30`). Отсутствующее значение, дроби, экспоненциальная запись, некорректный текст, переполнение целого числа и выход даты за переносимый календарный диапазон 1000–9999 приводят к отказу до удаления любых записей. Если опция не передана, используется настройка срока хранения. При явном указании `--model` требуется непустое сохранённое значение morph type; отсутствующее значение или одни пробелы приводят к отказу до удаления записей. Отсутствие самой опции означает очистку без фильтра типа. При очистке пользовательской модели активности сохраняется её поведение массового удаления Eloquent, включая soft delete и глобальные области видимости. Для очистки по возрасту без фильтра необходим физический столбец `created_at`; при `--model` дополнительно требуется точный физический `subject_type`, иначе очистка пользовательской активности пропускается без расширения области удаления.

---

## Контракты и расширяемость

Каждый основной сервис забинжен через интерфейс и может быть подменён:

| Контракт | По умолчанию | Назначение |
|---|---|---|
| `ActivityLoggerContract` | `SpatieActivityLogger` | Пишет записи журнала активности (подменяемый бэкенд) |
| `DiffRendererContract` | `HtmlDiffRenderer` | Рендерит `FieldChange[]` → HTML |
| `VersionManagerContract` | `VersionManager` | Создаёт / получает / сравнивает версии |
| `RollbackStrategyContract` | `RollbackService` | Выполняет транзакционный rollback |
| `ActivityFormatterContract` | `DefaultActivityFormatter` | Форматирует подписи / иконки / цвета событий |

```php
// В ServiceProvider
$this->app->bind(DiffRendererContract::class, MyCustomDiffRenderer::class);
```

---

## Временное отключение трекинга (Octane / Сидеры / Массовые операции)

Чтобы выполнить операции без записи журнала активности и снапшотов версий (например в миграциях, сидерах или фоновых задачах):

```php
use MoonShine\MoonTrail\MoonTrailObserver;

$user = MoonTrailObserver::withoutTracking(function () {
    return User::create([
        'name' => 'System Worker',
        'email' => 'worker@internal.local',
    ]);
});
```

`withoutTracking()` гарантирует восстановление состояния даже при исключении — безопасно для долго живущих воркеров (Laravel Octane, Swoole, queue-воркеры).

---

## Безопасность

Обязательны явное доверенное физическое подключение, настоящий guard, разрешённые типы и per-record view; глобальный scope отдельно. Автоматической многопользовательской/tenant-изоляции нет. Скрытые/маскируемые поля, Eloquent hidden и исключения версий вырезаются рекурсивно; старые сырые записи, резервные копии и внешние записи не очищаются автоматически. Хранимые правила защиты не удаляйте до отдельной проверки. Пользовательский поиск ограничен разрешённой метаинформацией, а общие кеши сырых API не используются в защищённом UI. Подробный контракт: [границы безопасности](docs/security-record-boundary.md).

---

## Разработка

```bash
composer test           # тесты (Pest)
composer test:coverage  # тесты с покрытием
composer test:types     # PHPStan level 9
composer lint           # правка стиля кода (Pint)
composer lint:test      # только проверка стиля
composer refactor       # применить Rector
composer ci             # полный CI: rector + pint + phpstan + tests
```

### OpenCode

Репозиторий уже подготовлен для работы с OpenCode.

- `AGENTS.md` — основной файл с правилами проекта.
- В `.opencode/commands/` добавлены `/ci`, `/test`, `/types`, `/lint`, `/fix` и `/review` для типовых сценариев работы с пакетом.
- `.opencode/agents/package-reviewer.md` добавляет read-only reviewer-агента для проверки BC и release safety.

Быстрый старт:

```bash
opencode
```

Полезные команды внутри OpenCode:

- `/ci`
- `/test`
- `/test tests/Unit/DiffComputerTest.php`
- `/types`
- `/lint`
- `/fix`
- `/review`

Личные хоткеи и UI-настройки лучше хранить в глобальном OpenCode-конфиге или в локальном некоммитимом `tui.json`.

### Troubleshooting

1. **Не видны кнопки rollback**
   - **Чаще всего:** `isRollbackAllowed()` возвращает `false` (значение по умолчанию) и policy не зарегистрирована. См. [Включение rollback](#включение-rollback).
   - Если у пользователя нет прав, показывается приглушённая read-only подсказка вместо кнопки. Если подсказку видно, значит rollback доступен функционально, но заблокирован авторизацией.
   - Если вы публиковали views через `--tag=moontrail-views`, после обновления пакета выполните повторную публикацию шаблонов.

2. **UI пакета без стилей (не применяются классы Tailwind)**
   - Убедитесь, что в `tailwind.config.*` host-приложения добавлены пути пакета в `content`.
   - Убедитесь, что в layout host-приложения подключён Alpine.js (нужен для rollback-модалки и JSON-контролов).

3. **`composer test:coverage` падает с `No code coverage driver available`**
   - Установите и включите драйвер: **PCOV** или **Xdebug**.
   - Пример (PCOV):

```bash
php -d pcov.enabled=1 ./vendor/bin/pest -c phpunit.xml.dist --coverage --min=80
```

4. **`no such table: moontrail_activity_log` / `no such table: model_versions`**
   - Миграции не выполнены. Пакет грузит миграции через `loadMigrationsFrom`, поэтому
     достаточно обычного `php artisan migrate`; либо опубликуйте их сначала
     (`vendor:publish --tag=moontrail-versions`) и выполните migrate —
     см. [Миграции](#миграции).
   - `moontrail_activity_log` нужна только когда резолвнутый логгер — `database`;
     `model_versions` требуется всегда.

5. **`HasMoonTrailActivity requires spatie/laravel-activitylog`**
   - Модель использует `HasMoonTrail` (или `HasMoonTrailActivity`), который жёстко зависит
     от Spatie-трейта `LogsActivity`, но Spatie не установлен. Либо установите
     `spatie/laravel-activitylog`, либо смените trait на `HasMoonTrailVersioning`.
     См. [Быстрый старт (подробный)](#шаг-1-добавьте-trait-в-модель) и
     [Матрицу режимов и требований](#матрица-режимов-и-требований).

6. **Не удалось загрузить diff**
   - Проверьте адаптер, фактический guard, право view и точное подключение. 404 намеренно одинаков для отсутствующей и запрещённой записи; 403/redirect может выдавать middleware.
   - Для activity-связанной версии проверьте доказанную неизменяемую связь, не только activity_id. Старые/непроверенные связи не восстанавливаются автоматически. При настроенном isolated log версия недоступна.
   - При новом сохранении проверьте результат собственного логгера и версию на изолированной копии. Не меняйте старые связи вручную.

7. **Модалка rollback за пределами экрана или кнопка подтверждения «не работает»**
   - Устаревший опубликованный ассет. Перепубликуйте CSS пакета и жёстко обновите браузер:
     ```bash
     php artisan vendor:publish --tag=moontrail-assets --force
     ```
     затем перезагрузите с отключённым кешем (Ctrl/Cmd+Shift+R). Ссылка на CSS страницы
     содержит cache-buster `?v=<mtime>`, вычисляемый по времени изменения опубликованного
     файла — перепубликация меняет mtime и, соответственно, URL; жёсткое обновление всё
     равно нужно, если браузер закешировал старый URL.

8. **Изменения пакета (path-репозиторий) не применяются**
   - Когда пакет подключён как path-репозиторий (`"tikhomirov/moontrail": "@dev"` →
     `../moontrail`), правки его конфига, ассетов и вьюх кешируются Laravel. После
     изменения ассетов/конфига/вьюх пакета выполните:
     ```bash
     php artisan optimize:clear
     ```
     Также `composer dump-autoload` после переименования/добавления классов пакета.

9. **UI загружается, но роуты/меню/ресурс ведут себя неожиданно (или наоборот)**
   - Проверьте эффективный `ui_adapter`. Опубликованные конфиги до разделения на адаптеры
     не содержат ключа `ui_adapter`; `moonshine` автоматически включается только при подтверждённой поддерживаемой версии. Новая/неподдерживаемая установка остаётся `headless`; явный неподдерживаемый выбор отклоняется. Задайте ключ явно. См.
     [UI-адаптеры](#ui-адаптеры).

10. **Пункт меню отсутствует или подпункты не те**
   - Поведение меню управляется блоком `menu` конфига и `tracked_models` /
     `auto_track_models` — см. [Настройка меню](#настройка-меню).

11. **Опубликованный конфиг выглядит корректно, но приложение ведёт себя по дефолтам пакета**
   - `php artisan config:show moontrail` показывает **эффективные** значения: ваш
     опубликованный `config/moontrail.php`, замёрженный поверх дефолтов пакета.
     Устаревшая опубликованная копия может не содержать новых ключей (`ui_adapter`,
     `activity_logger`, `isolated_log_names`, `filter_options`, `menu`, …), а дефолты
     их заполняют.
   - Сравните опубликованный файл с пакетным и обновите его (это перезапишет ваши
     правки — сначала посмотрите diff):
     ```bash
     php artisan optimize:clear
     ```

---

## Changelog

См. [CHANGELOG.md](CHANGELOG.md).

## Дополнительные материалы

- [CONTRIBUTING.md](https://github.com/tikhomirov/moontrail/blob/master/CONTRIBUTING.md)
- [ABOUT.md](ABOUT.md)

## Лицензия

MIT — см. [LICENSE.md](LICENSE.md).
