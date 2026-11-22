# MoonTrail

<p align="center">
  <img src="resources/assets/moontrail-logo.svg" alt="Логотип MoonTrail" width="220" height="220"/>
</p>

<p align="center">
  Язык: <a href="README.md">English</a> · <strong>Русский</strong>
</p>

<p align="center">
  Пакет: <code>tikhomirov/moontrail</code>
</p>

<p align="center">
  <a href="https://php.net"><img src="https://img.shields.io/badge/PHP-8.2%2B-blue" alt="PHP 8.2+" /></a>
  <a href="https://laravel.com"><img src="https://img.shields.io/badge/Laravel-11%2B-red" alt="Laravel 11+" /></a>
  <a href="https://moonshine-laravel.com"><img src="https://img.shields.io/badge/MoonShine-4.8%2B%20%7C%205.x-purple" alt="MoonShine 4.8+ или 5.x" /></a>
  <a href="https://phpstan.org/"><img src="https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg?style=flat" alt="PHPStan Level 9" /></a>
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-MIT-green" alt="Лицензия MIT" /></a>
</p>

**Кратко:** расширенное логирование для Laravel-приложений: история изменений, визуальный diff, версионирование моделей и безопасный rollback — MoonShine, Livewire или headless UI.

**Полное описание:** MoonTrail — это полноценный слой аудита для Laravel-приложений с глубокой интеграцией в админ-панель MoonShine. Пакет предоставляет структурированную историю активности, построчный side-by-side diff, снапшоты версий на основе полных атрибутов и транзакционный rollback с полной трассируемостью аудита. Три UI-адаптера: админ-панель MoonShine, автономные Livewire-компоненты или headless (только программный API). Поддерживает гибридное логирование: Spatie Activity Log, нативный database-логгер или кастомная реализация через контракт.

> Этот релиз использует **строгое ломающее переименование**:
> используйте только `MoonShine\\MoonTrail\\*`, ключ/файл конфигурации `moontrail` и команды `moontrail:*`.

---

## Зачем этот пакет?

MoonShine даёт сильный UI для админки, а Spatie Activity Log фиксирует события моделей.
**MoonTrail закрывает разрыв** — даёт администраторам наглядную и интерактивную историю изменений с возможностью сравнивать версии и откатывать ошибки.

Для команд и корпоративной разработки это означает:
- Полный **audit trail** с визуальными diff для комплаенса и ответственности
- **Откат в один клик** с подтверждением и транзакционной безопасностью
- **Timeline UI** прямо на detail-странице ресурса MoonShine
- **Минимальная настройка** — добавили trait, и всё работает

---

## Быстрый старт

1. Установите пакет и выполните миграции:

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

2. Выберите UI-адаптер в `config/moontrail.php` (`ui_adapter`: `headless`, `moonshine` или `livewire`) — см. [UI-адаптеры](#ui-адаптеры).

3. Добавьте trait в модель:

```php
use MoonShine\MoonTrail\Traits\HasMoonTrail;
```

4. Добавьте вкладку истории в ресурс (только для moonshine-адаптера):

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;
```

5. Опциональный установщик (публикует конфиг + миграции, спрашивает UI/логгер):

```bash
php artisan moontrail:install
```

Пошаговый раздел: [Быстрый старт (подробный)](#быстрый-старт-подробный).

---

## Подробная настройка

1. Установка:

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

2. Выберите UI-адаптер в `config/moontrail.php`:

- `headless` — без UI, только программный API (по умолчанию)
- `moonshine` — UI админки MoonShine, страницы, роуты, rollback-контролы
- `livewire` — автономные Livewire-компоненты

См. [UI-адаптеры](#ui-адаптеры).

3. Выберите trait:

- `HasMoonTrail` (требует Spatie)
- `HasMoonTrailVersioning` (Spatie не требуется)

4. Добавьте вкладку истории в ресурс MoonShine (только для moonshine-адаптера):

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;
```

5. Опциональный установщик (публикует только конфиг и миграции):

```bash
php artisan moontrail:install
```

---

## Возможности

| Возможность | Описание |
|---|---|
| **Visual Diff Viewer** | Цветное side-by-side сравнение изменений полей (добавлено / изменено / удалено) |
| **Model Versioning** | Автосоздание полных снапшотов атрибутов при create, update, delete и restore |
| **Transactional Rollback** | Восстановление модели к любой версии с row-level locking и валидацией |
| **IDOR & Policy Protection** | Безопасный доступ: проверки Gate/policy (`view`, `viewAny`, `update`) на subject-моделях перед отдачей diff и деталей |
| **Storage-Level Masking** | Чувствительные данные из `moontrail.ui.hidden_fields` / `moontrail.ui.masked_fields` маскируются до записи и в журнале активности, и в снапшотах версий |
| **Octane & Worker Safe** | `MoonTrailObserver::withoutTracking()` — безопасное scoped-выполнение без утечек в долго живущих процессах |
| **Timeline Component** | Хронологическая история с датами, авторами, бейджами событий и inline diff |
| **Rollback Confirmation** | Alpine.js модалка с временем снапшота и предупреждениями перед деструктивным действием |
| **Rollback Authorization** | Secure-by-default: rollback требует явного включения через метод модели или Laravel policy |
| **Activity Log Resource** | Глобальный ресурс MoonShine с фильтрами, поиском и пагинацией |
| **Auto-Tracking** | Отслеживание сторонних моделей (например `MoonshineUser`) через config — без trait |
| **Menu Integration** | `MoonTrailMenuItem::make()` с настраиваемым состоянием по умолчанию (`menu.default_open`) и сохранением в `localStorage` |
| **Safe Chunked Pruning** | `moontrail:prune` удаляет записи пачками по 1 000, чтобы не блокировать таблицы больших БД |
| **Extensible** | Подмена DiffRenderer, VersionManager, RollbackStrategy, ActivityFormatter через IoC |
| **Localized** | Включены переводы EN и RU |
| **Dark Mode** | Полная поддержка тёмной темы во всех UI-компонентах |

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
- В режиме `livewire` монтируйте зарегистрированные компоненты в своих Blade-вьюхах. Индекс поддерживает `showKpi`, `onlyLogName` и `attributeColumns` — см. [Отдельные журналы](#отдельные-журналы).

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
> не содержат ключа `ui_adapter`. Если MoonShine установлен, MoonTrail сохраняет старое
> поведение и работает как `moonshine`; иначе откатывается в `headless`. Задайте ключ
> `ui_adapter` явно, чтобы контролировать это.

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

- **PHP** 8.2+ (MoonShine 5 требует PHP 8.4)
- **Laravel** 11+
- **MoonShine** 4.8+ или 5.x, опционально
- **spatie/laravel-activitylog** 4.7+ (опционально; используется по умолчанию, если установлен)
- **Tailwind CSS**, настроенный в host-приложении (нужен для стилей UI пакета)
- **Alpine.js** в host-приложении (нужен для rollback-модалки и JSON-контролов expand/copy)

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

Достаточно `php artisan migrate`: пакет регистрирует миграции через `loadMigrationsFrom`, и они выполняются прямо из каталога `database/migrations` пакета. Задействованы две таблицы:

| Таблица | Создаётся | Когда нужна |
|---|---|---|
| `model_versions` | `2024_01_01_000001_create_model_versions_table.php` | Всегда (версионирование/rollback) |
| `moontrail_activity_log` | `2024_01_01_000002_create_moontrail_activity_log_table.php` + две последующие миграции (выравнивание схемы, оптимизация индексов) | Только для логгера `database` (`activity_logger=database`) |

Ключевые колонки `model_versions` (пригодятся при отладке цепочки история/diff): `versionable_type`/`versionable_id` (полиморфная связь с моделью), `version` (номер в рамках записи), `snapshot` (полный JSON атрибутов), `activity_id` (nullable-ссылка на соответствующую строку активности — у начальных версий может отсутствовать), `event`, `is_rollback`, `rollback_to_version`, `author` morphs.

Если предпочитаете держать миграции в `database/migrations` своего приложения (для ревью или правок), опубликуйте их:

```bash
php artisan vendor:publish --tag=moontrail-versions
php artisan migrate
```

> **Примечание:** пока вы не опубликовали копии с теми же именами файлов, миграции выполняются из каталога пакета; опубликованные копии получают приоритет. Не публикуйте и не правьте копии без намерения владеть ими — после публикации обновления файлов миграций придётся мержить вручную.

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
- Снапшоты версий на каждое событие модели
- Поддержку rollback (выключена по умолчанию — см. [Включение rollback](#включение-rollback))

**Правило выбора trait:** `HasMoonTrail` compose'ит `HasMoonTrailActivity`, который
жёстко зависит от пакета `spatie/laravel-activitylog` и падает на boot, если его нет —
независимо от значения `activity_logger`. Если Spatie не установлен, используйте
`HasMoonTrailVersioning`: он регистрирует того же observer'а и работает с любым
логирующим бэкендом, включая `database`.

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
> работает только в `moonshine` UI-адаптере. В адаптерах `headless`/`livewire`
> используйте Livewire-компоненты — см. [UI-адаптеры](#ui-адаптеры).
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

**Готово.** Каждый create, update и delete на модели теперь фиксируется с полным версионированием, визуальным diff и rollback.

### Проверка установки

1. `php artisan route:list --name=moontrail` — есть два роута `admin/moontrail/*` (moonshine-адаптер).
2. Откройте страницу журнала через меню админки (`MoonTrailMenuItem`).
3. Создайте или обновите отслеживаемую модель и убедитесь, что появилась строка в `model_versions` (`versionable_type`, `snapshot`) и запись видна во вкладке истории.
4. Ничего не пишется? Проверьте наличие trait на модели, `versioning.enabled` и резолв логгера — см. [Матрица режимов и требований](#матрица-режимов-и-требований) и лог-строку о resolved-драйвере.

---

## Включение rollback

Rollback **выключен по умолчанию** (secure-by-default). Кнопка отката показывается только явно авторизованному пользователю.

Есть два способа включить:

### Вариант A — `isRollbackAllowed()` в модели (простой)

```php
class Post extends Model
{
    use HasMoonTrail;

    public function isRollbackAllowed(): bool
    {
        return true;
        // или: return auth()->user()?->isAdmin() ?? false;
    }
}
```

### Вариант B — Laravel Policy (рекомендуется для гибкого контроля)

Создайте policy с методом `rollback`:

```php
// app/Policies/PostPolicy.php
class PostPolicy
{
    public function rollback(User $user, Post $post): bool
    {
        return $user->hasRole('admin');
    }
}
```

Зарегистрируйте её в `AppServiceProvider` или `AuthServiceProvider`:

```php
use Illuminate\Support\Facades\Gate;

Gate::policy(Post::class, PostPolicy::class);
```

### Матрица авторизации (secure-by-default)

| Условие | Результат |
|---|---|
| Guard MoonShine не аутентифицирован | Отказ |
| Policy с методом `rollback` зарегистрирована | Делегирование policy |
| Нет policy, у модели есть `isRollbackAllowed()` | Метод модели |
| Иначе | Отказ |

### Когда rollback недоступен

Когда `showRollback` включён, но у пользователя нет прав, таймлайн показывает приглушённый read-only чип с тултипом `"Rollback is not available: insufficient permissions."` вместо тихого скрытия контрола. Так администратор понимает, что функциональность существует и почему она недоступна.

Чтобы полностью скрыть контрол вместо подсказки, вызовите `->withoutRollback()` на компоненте:

```php
ActivityTimeline::make('History', $this)->withoutRollback()
```

---

## Механика rollback

### Что происходит при rollback

1. **Pre-event** `ModelRollingBack` диспатчится (отменяемое — см. ниже).
2. Открывается транзакция БД с `lockForUpdate()` на целевой строке.
3. Если модель мягко удалена — восстанавливается.
4. Поля снапшота записываются обратно в модель.
5. Создаётся новая версия с `is_rollback = true` и `rollback_to_version = N`,
   сохраняя полный audit trail.
6. Транзакция коммитится.
7. **Post-event** `ModelRolledBack` диспатчится с `fromVersion`, `toVersion` и `newVersion`.

### Отмена rollback

Любой слушатель, вернувший `false` из `ModelRollingBack`, отменит rollback до любых
записей в БД:

```php
use MoonShine\MoonTrail\Events\ModelRollingBack;

Event::listen(ModelRollingBack::class, function (ModelRollingBack $event): bool {
    if ($event->model instanceof Post && someCondition($event->model)) {
        return false; // отмена
    }
});
```

При отмене бросается `RollbackCancelledException`, контроллер возвращает HTTP 422.

### HTTP-коды ответов

| Ситуация | HTTP-код |
|---|---|
| Не аутентифицирован / policy / модель отказали | 403 |
| Версия не найдена / валидация не прошла / rollback отменён | 422 |
| Ограничение БД / конфликт конкурентной записи | 409 |
| Неожиданная ошибка | 500 |

### Правило видимости кнопки rollback

Кнопка rollback показывается для всех версий, **кроме самой ранней** (первого снапшота
записи): откат к самой первой версии эквивалентен восстановлению начального состояния
create, которое и так всегда доступно.

---

## HTTP-эндпоинты

У пакета два роута, зарегистрированные **только в `moonshine` UI-адаптере**. Префикс
следует вашему префиксу MoonShine (по умолчанию `admin`), оба роута наследуют
middleware + auth middleware MoonShine:

| Метод | URL (префикс по умолчанию) | Назначение |
|---|---|---|
| `POST` | `/admin/moontrail/rollback` | Выполняет rollback (имя роута `moonshine.moontrail.rollback`) |
| `GET` | `/admin/moontrail/{activity}/diff` | Возвращает JSON `{html, event}` с отрендеренным diff записи активности (имя роута `moonshine.moontrail.diff`) |

Эти URL использует UI таймлайна (загрузка diff и форма rollback). 404 здесь обычно
означает, что роуты не зарегистрированы — проверьте `ui_adapter` (см.
[UI-адаптеры](#ui-адаптеры)) и выполните `php artisan route:list --name=moontrail`.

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

    // true: исключения observer'а глотаются; false (по умолчанию): report().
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

`isolated_log_names` перечисляет значения `log_name`, которые не попадают в общую историю, её фильтр по журналу и итоги KPI. Строки остаются в той же таблице активности. Смонтируйте Livewire-индекс с `onlyLogName`, чтобы показать ровно один такой журнал. `attributeColumns` заменяет колонку журнала на скалярные значения из `properties.attributes`.

```php
'isolated_log_names' => ['secrets'],
```

```blade
<livewire:moontrail-index
    :only-log-name="'secrets'"
    :show-kpi="false"
    :attribute-columns="[
        ['key' => 'serial_num', 'label' => 'S/N'],
        ['key' => 'login', 'label' => 'Login'],
    ]"
/>
```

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

Затем задайте `MOONTRAIL_LOGGER=database` в `.env` или обновите конфиг. В этом режиме UI/Resource/Diff MoonTrail читают из `moontrail_activity_log`.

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

По умолчанию исключения observer'а репортятся через `report()`. Установите `silent_failures` в `true`, чтобы глотать их молча:

```php
'silent_failures' => false, // по умолчанию: репортить ошибки
```

### Rollback и $fillable

Rollback восстанавливает только поля из массива `$fillable` модели. Если `$fillable` пуст (полностью guarded модель), rollback пройдёт успешно, но ни одно поле не будет восстановлено. Убедитесь, что модель объявляет подходящие `$fillable`-поля.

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
| `silent_failures` | `false` | `true`: исключения observer'а глотаются; `false`: репорт через `report()` |
| `ui.warn_if_tailwind_missing` | `true` | Предупреждение в лог, если в Tailwind-конфиге host'а нет `content`-путей пакета |
| `ui.hidden_fields` | `[password, ...]` | Поля, скрытые из diff глобально (вырезаются до записи) |
| `ui.masked_fields` | `[password, ..., token]` | Поля, показываемые в diff как маскированные плейсхолдеры |
| `isolated_log_names` | `[]` | Значения `log_name`, исключённые из общей истории, фильтра и итогов KPI |
| `filter_options.cache.enabled` | `false` | Кешировать distinct-опции фильтров (только `database_distinct`) |
| `filter_options.cache.ttl` | `60` | TTL кеша опций фильтров в секундах |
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

### Diff Viewer

```php
use MoonShine\MoonTrail\Diff\DiffComputer;

// Из двух массивов атрибутов
$changes = DiffComputer::compute(
    before: ['name' => 'Old', 'status' => 'draft'],
    after:  ['name' => 'New', 'status' => 'draft'],
    hiddenFields: ['password'],
);

// Из записи Spatie Activity
$changes = DiffComputer::fromActivity($activity);

// Рендер в HTML
$html = app(\MoonShine\MoonTrail\Contracts\DiffRendererContract::class)->render($changes);
```

Каждый `FieldChange` содержит: `field`, `oldValue`, `newValue` и `type` (`Added`, `Modified`, `Removed`, `Unchanged`).

### VersionManager

```php
use MoonShine\MoonTrail\Contracts\VersionManagerContract;

$manager = app(VersionManagerContract::class);

$version = $manager->createVersion($post, 'updated');
$v1      = $manager->getVersion($post, 1);
$diff    = $manager->diff($v1, $v2);         // FieldChange[]
$diff    = $manager->diffWithCurrent($v1, $post);
```

### RollbackService

```php
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;

$service = app(RollbackStrategyContract::class);

// Простой rollback (без валидации)
$model = $service->rollback($post, targetVersion: 3);

// Rollback с правилами валидации
$model = $service->rollback($post, targetVersion: 3, rules: [
    'title' => 'required|min:3',
]);
```

Rollback обёрнут в транзакцию БД с `lockForUpdate()`. Observer автоматически
приостанавливается на время rollback, чтобы не создавать дубли версий.

Возможные исключения:

| Исключение | Когда |
|---|---|
| `ModelVersionNotFoundException` | Целевая версия не существует |
| `RollbackDeniedException` | В авторизации отказано (нет policy, модель отказала) |
| `RollbackCancelledException` | Слушатель `ModelRollingBack` вернул `false` |
| `RollbackConflictException` | Ограничение БД или конфликт конкурентной записи (есть поле `->reason`) |
| `ValidationException` | Данные снапшота не прошли правила валидации |

---

## События

| Событие | Payload | Когда диспатчится |
|---|---|---|
| `ActivityLogged` | `$activity`, `$event`, `$subject`, `$causer` | Сразу после записи строки журнала активности |
| `VersionCreated` | `$model`, `$version` | Сохранён новый снапшот версии |
| `ModelRollingBack` | `$model`, `$targetVersion`, `$version` | Перед rollback — **отменяемое** (верните `false` для прерывания) |
| `ModelRolledBack` | `$model`, `$fromVersion`, `$toVersion`, `$newVersion` | После успешного rollback и коммита транзакции |

### Жизненный цикл событий и границы транзакции

```
event(ModelRollingBack)   ← ДО транзакции; верните false для отмены
  └─ DB::transaction
       ├─ lockForUpdate
       ├─ restore (если soft-deleted)
       ├─ fill + save
       └─ createVersion (is_rollback=true)
event(ModelRolledBack)    ← ПОСЛЕ коммита; данные в payload гарантированно записаны
```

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

CLI `--days` всегда переопределяет настроенный retention для разового запуска.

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

- Все роуты пакета защищены аутентификацией и session middleware MoonShine.
- IDOR-защита: diff-эндпоинты и просмотр активности проверяют Laravel Gates/Policies (`view`, `viewAny`) для исходной модели.
- Санитизация на уровне хранилища: чувствительные поля из `moontrail.ui.hidden_fields` вырезаются до записи.
- Rollback **secure-by-default**: кнопка скрыта, пока явно не разрешено.
- Авторизация использует единый `RollbackAuthorizationResolver`, общий для контроллера и UI-компонента.
- Действия rollback требуют подтверждения через Alpine.js-модалку с временем снапшота и номером версии.
- Конфликты БД при rollback возвращают HTTP 409 (не 500), чтобы клиент отличал конфликт от неожиданной серверной ошибки.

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

6. **«Failed to load diff. Please try again.»** в таймлайне
   - Таймлайн запрашивает `GET {префикс-moonshine}/moontrail/{activityId}/diff`. Проверяйте по порядку:
     1. Проверьте `storage/logs/laravel.log` вокруг момента клика — записанное исключение
        означает, что эндпоинт вернул 500, и причина в логе, а не в этой цепочке.
     2. `activity_id` строки версии указывает на существующую запись активности. Версии,
        созданные при упавшей записи активности (например таблица отсутствовала — ищите
        в логе `MoonTrail: activity_log_write_failed`), получают `activity_id = null`
        и никогда не смогут загрузить diff.
     3. Таблица активности (Spatie `activity_log` или `moontrail_activity_log`) реально
        содержит строку с этим id (логгер `none` не пишет строк — diff работать не может).
     4. Вызовите `GET /admin/moontrail/{id}/diff` напрямую (браузер/curl), чтобы увидеть
        сырой ответ: `404` = нет записи активности с таким id (или роуты не зарегистрированы),
        `403` = просмотр запрещён.
     5. Роуты регистрируются только в `moonshine`-адаптере — см.
        [HTTP-эндпоинты](#http-эндпоинты) и [UI-адаптеры](#ui-адаптеры).
   - **Ремонт:** версии со сломанным/нулевым `activity_id` ретроспективно не чинятся.
     Повторное сохранение модели создаёт свежую согласованную пару версия+активность;
     старые сломанные версии можно почистить (`moontrail:prune`) или игнорировать.
   - **Семантика авторизации diff (403):** эндпоинт требует аутентифицированного
     пользователя MoonShine и, если у subject-модели есть policy, `view` на subject
     (`viewAny` на класс, если строки subject уже нет). `isRollbackAllowed()` и
     rollback-policy в загрузке diff **не** участвуют — см.
     [Включение rollback](#включение-rollback) для авторизации только rollback'а.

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
     не содержат ключа `ui_adapter`; при установленном MoonShine MoonTrail молча работает
     как `moonshine`, без MoonShine — как `headless`. Задайте ключ явно. См.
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
     php artisan vendor:publish --tag=moontrail-config --force
     php artisan optimize:clear
     ```

---

## Почему «MoonTrail»?

> *«Луна — солнце мёртвых, её след ведёт туда, где нет теней.»*

Нет, это не цитата из печенья с предсказанием. Это сакральный космогонический концепт ненцев — одного из коренных народов российской Арктики.

В ненецкой мифологии вселенная делится на три слоя: Верхний (светлый), Средний (наш) и Нижний — мир теней, *Хылы*. Миры зеркальны: когда здесь светит Солнце (*Хаэр*), внизу царит тьма. Когда у нас наступает ночь и восходит Луна (*Ири*), для духов мёртвых она становится ослепительным солнцем. То, что для нас тусклый свет — для них сияние. А в мире, залитом светом собственного «солнца», вторичных теней не существует — ведь духи сами *являются* тенями, и лунный свет делает видимым абсолютно всё.

Автор глубоко увлечён Севером и его эпосами — ненецкой, нганасанской мифологией — и этот образ идеально лёг на аудит-лог. **MoonTrail** видит всё: удалённые записи, перезаписанные поля, откаченные изменения. От лунного следа не скрыться.

И да — *MoonShine* буквально означает «лунный свет», но также и «самогон». Так что если MoonShine — это тот самый добрый продукт, который вы гоните в своей админке, то **MoonTrail** — это утренний протокол, который расскажет, что именно произошло и кто виноват. 🥃

Визуальная айдентика построена на палитре [Polaris темы для MoonShine](https://github.com/tikhomirov/moonshine-polaris-theme) — холодной северной эстетике, вдохновлённой той же Арктикой.

---

## Changelog

См. [CHANGELOG.md](CHANGELOG.md).

## Дополнительные материалы

- [CONTRIBUTING.md](CONTRIBUTING.md)
- [ABOUT.md](ABOUT.md)

## Лицензия

MIT — см. [LICENSE.md](LICENSE.md).
