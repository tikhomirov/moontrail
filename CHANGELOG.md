# Changelog

## 1.4.0 — 2027-01-01

- Cancel a rollback when an Eloquent listener vetoes saving the restored model.
- Add Laravel Boost guidelines and an integration skill for existing applications.
- Add English and Russian Livewire screenshots, updated quick starts and reference guides.
- Localize the current version label and align the rollback overlay with the viewport.
- Refresh development dependencies and verify MoonShine 5 locally.

### Security and compatibility

- Preserve host Eloquent custom activity retention (including soft deletes and unfiltered age pruning on custom physical schemas). Reject invalid explicit retention days and model scope before either owned or custom records can be pruned.

- Verify concrete eager version and inverse subject relationships; reject unprovable correlated SQL explicitly. Select the newest verified version before filtering, preserve host scopes, and age-prune known retired payloads without releasing durable identity or claims.

- Default-deny record authorization with exact isolated origin, guard and subject policy; separately scoped discovery, isolated activity permissions and explicit unavailable mixed-log version history.
- Recursively omit protected data from built-in activity/version writes and safe legacy rendering; safe rollback merges current protected values. No retroactive raw-data cleanup or automatic tenant isolation.
- Durable monotonic version ledger, exact mixed decimal/UUID/ULID identity and legacy quarantine; additive migrations, immutable owned activity provenance, permanent retired correlation receipts and backup manifest/epoch recovery.
- Transaction-bound rollback and confirmation, one-time encrypted five-minute token, locked reauthorization, safe validation and post-commit notifications. External storage and custom raw APIs remain trusted.
- Explicit Laravel/Brick Math runtime dependencies, headless default, supported MoonShine 4.18.2–4.x / 5.x (PHP 8.4+ for 5.x), safe stock Spatie preparation and observer lifecycle; protected raw-query cache fencing and PostgreSQL query guard.
- Portable pinned CI and installed ZIP acceptance across measured Laravel/PHP/UI/database combinations; real 1.3.2 upgrade/recovery, browser and Redis lanes. Laravel 11 legacy/EOL only; unsafe historical MoonShine excluded. [PR #5](https://github.com/tikhomirov/moontrail/pull/5) passed independent Astra High review and [hosted CI (24/24 jobs)](https://github.com/tikhomirov/moontrail/actions/runs/53064101426): 69 successful installed scenarios, 3 security exclusions and 1 upstream incompatibility. No production deployment is claimed.
- Updated [upgrade and recovery instructions](docs/upgrade.md), [record boundary](docs/security-record-boundary.md) and English/Russian reference guides.

## 1.3.2 - 2026-12-18

### Added

- **Stale-while-revalidate для distinct-значений фильтров** — при истечении
  fresh-TTL (`filter_options.cache.ttl`) значение отдаётся из кэша, пересчёт
  идёт в фоне: часовой TTL больше не «ставит» страницу на холодный
  seq-scan по 28 млн строк. `filter_options.cache.stale_ttl` (по умолчанию
  86400; нужен кэш-стор с поддержкой `Cache::flexible`).
- **Координация холодных пересчётов** — при полном промахе тяжёлое
  вычисление выполняет один процесс под атомарным локом
  (`FlexibleCache::rememberWithLock`); остальные процессы читают кэш или
  дожидаются его. Без Redis-локов — деградация к обычному `remember`.
- **Probe-запрос предупреждения о дорогих distinct** кэшируется на 24 часа
  вместо прогона на каждый вызов.

## 1.3.1 - 2026-12-18

### Fixed

- **TypeError на Redis-кэше счётчика пагинации** — `RedisStore` хранит числовые
  значения без сериализации и возвращает их строкой
  (`RedisStore::unserialize` не приводит тип), из-за чего
  `SpatieActivityQuery::resolveTotal(): ?int` падал с `TypeError` и страница
  индекса отдавала 500. Счётчик нормализуется к `int` в обоих драйверах
  (`SpatieActivityQuery`, `DatabaseActivityQuery`); добавлен регрессионный тест
  со строковым значением в кэше.

## 1.3.0 - 2026-12-17

### Added

- **Кэш агрегата `stats()`** — `Cache::flexible` (stale-while-revalidate):
  `ui.stats_cache` (fresh 300 с / stale 24 ч). При сбое запроса — `Log::warning`
  и пустой массив: KPI-карточки скрываются, страница не падает.
- **Кэш счётчика пагинации** — по хэшу фильтров: `ui.count_cache`
  (fresh 60 с / stale 6 ч). `LengthAwarePaginator` собирается вручную; при
  провале счёта страница деградирует до `simplePaginate` — контракт
  `ActivityQueryContract::paginate()` расширен до `LengthAwarePaginator|Paginator`.
- **`ui.statement_timeout`** (сек, по умолчанию 30, только pgsql) — гвард
  `QueryGuard` ограничивает тяжёлые незакэшированные вычисления
  (stats/count/distinct) и сбрасывает таймаут после.
- **Команда `moontrail:optimize-activity-indexes`** — идемпотентно создаёт
  недостающие индексы activity-таблицы: btree `(event, id)`, `(created_at)`,
  `(log_name, id)`; GIN trigram по `description`, `event`, `subject_type`,
  `log_name`. На pgsql — `CREATE INDEX CONCURRENTLY IF NOT EXISTS` (вне
  транзакции); `--check` — только отчёт.
- **`ui.searchable_filters`** (по умолчанию `true`) — селекты фильтров получают
  SlimSelect хоста (`window.initSlimSelect`, класс `moontrail-filter-select`,
  `wire:ignore`, синхронизация через событие `refreshSlimSelect`); без
  SlimSelect в хосте селекты остаются нативными.

### Changed

- **Поиск без JSON** — `ui.search_in_json` (по умолчанию `false`): колонка
  `properties` исключена из LIKE-поиска — на больших таблицах LIKE по JSON
  даёт seq scan.
- **TTL кэша distinct-значений** — по умолчанию 300 с → 3600 с
  (`filter_options.cache.ttl`).

## 1.2.7 - 2026-11-22

### Changed

- **Документация синхронизирована с кодом** — README (EN и RU) приведены к
  актуальному состоянию пакета: новые разделы «UI-адаптеры» (`ui_adapter`:
  headless/moonshine/livewire, legacy-fallback), «Миграции» (`loadMigrationsFrom`,
  тег `moontrail-versions`, схема `model_versions`), «HTTP-эндпоинты», «Настройка
  меню», матрица «режим логгера → требования», «Проверка установки»; пример конфига
  дополнен (`activity_logger`, `isolated_log_names`, `silent_failures`, `pruning`,
  `menu`, `tracked_models`, `auto_track`); установщик описан по фактической команде
  (`--ui`/`--logger`, без несуществующих флагов); Troubleshooting расширен с 3 до
  11 пунктов (отсутствующие таблицы, Spatie-трейт, цепочка «Failed to load diff»
  с семантикой 403 и ремонтом `activity_id`, устаревшие ассеты, path-репозиторий,
  legacy `ui_adapter`, устаревший опубликованный конфиг). RU-перевод переписан
  как полный аналог EN-версии.
- **Позиционирование** — пакет описан как аудит-слой для Laravel-приложений
  (MoonShine / Livewire / headless) вместо «только для MoonShine»; обновлены
  заголовки и описания в README (EN/RU) и `description` в composer.json
  (заодно убран устаревший бренд «MoonShine Logs»).
- **Служебная документация актуализирована** — AGENTS.md (обзор и цепочка
  зависимостей с опциональными Spatie/MoonShine/Livewire, фактический установщик,
  корректные payload'и событий, механизм отмены rollback через `return false`,
  свойства `FieldChange`, тег `moontrail-assets`), CLAUDE.md (координаты
  `tikhomirov/moontrail`, карта репозитория с moonshine-views/assets, привязка
  роутов к адаптеру, data flow через `ActivityLoggerContract`, актуальный пример
  теста), CONTRIBUTING.md (убран несуществующий `opencode.json`),
  HANDOFF.md и DEVELOPMENT_CHECKLIST.md получили статус-заголовки «план
  реализован / исторический документ».
- **`.gitattributes`** — удалены записи о несуществующих файлах
  (`REFINEMENT_REPORT.md`, `moontrail-logo-v2.svg`), дубль `/.phpunit.cache/`;
  добавлены `export-ignore` для `HANDOFF.md` и `CONTRIBUTING.md`.

## 1.2.6 - 2026-11-19

### Fixed

- **Фильтр объекта в отдельном журнале** — список типов берётся только из
  этого журнала. Чужие модели больше не попадают в выпадающий список.
- **Диапазон дат** — рядом с «Дата от» в таблице Livewire есть «Дата до».

## 1.2.5 - 2026-11-19

### Added

- **Изолированные журналы** — `isolated_log_names` убирает выбранные
  `log_name` из общего списка, фильтра журнала и счётчиков KPI. Записи
  остаются в той же таблице. Таблица Livewire с `onlyLogName` показывает
  ровно один такой журнал и не даёт с него уйти. `attributeColumns`
  заменяет колонку журнала на поля из `properties.attributes`.

### Fixed

- **Отступы индекса MoonShine** — KPI, фильтры и чипы собраны в один
  `Div::space-elements` вместо отдельных нижних полей.
- **PHP 8.2** — у `StylesheetAsset` убрана типизированная константа класса
  и поправлен `concat_space`, чтобы `composer ci` проходил на минимальной
  версии PHP.

## 1.2.4 - 2026-11-16

### Fixed

- **Браузер показывал старый CSS после обновления пакета** — ссылка на
  `vendor/moontrail/moontrail.css` не содержала версии, поэтому кеш оставался
  валидным между релизами. URL теперь получает `?v=<mtime>`
  (`Support\StylesheetAsset`), общий для страниц списка и деталей.

## 1.2.3 - 2026-11-16

### Fixed

- **Цвета страницы логов не совпадали с темой админки** — токены
  `--ms-al-*` использовали сине-серые оттенки Tailwind (`#111827`,
  `#1f2937`, `#374151`). Теперь фон, текст и рамки берутся из переменных
  темы Mushrooms (`--mushrooms-panel`, `--mushrooms-line` и т.д.) с
  нейтральными fallback-значениями.
- **Активная карточка KPI** — выделение опиралось на Tailwind-классы
  `ring-*`, которых нет в собранном CSS админки, а `--color-primary` в
  тёмной теме почти белый, поэтому пункт либо не выделялся, либо получал
  резкое белое кольцо. Состояние `ms-al-kpi-card--active` теперь задаётся
  в CSS пакета: приподнятая поверхность и приглушённая рамка.
- **Очистка устаревшего `localStorage`-ключа** — `x-init` содержал
  `try { ... } catch` как отдельный блок, а Alpine вычисляет его как
  выражение, поэтому ключ `moontrail_menu_open` не удалялся. Обёрнут в IIFE.

## 1.2.2 - 2026-11-15

### Fixed

- **Группа «Логи» оставалась раскрытой на других страницах** — состояние
  dropdown больше не пишется в `localStorage`. Меню открывается только когда
  текущая страница — логи (или включён `menu.default_open`). Устаревший ключ
  `moontrail_menu_open` удаляется при загрузке.

## 1.2.1 - 2026-11-15

### Fixed

- **Пункт меню «Логи» всегда активен** — `MenuItem::whenActive()` в MoonShine
  передаёт URL самого пункта меню, а не текущего запроса. Проверка
  `str_contains($path, 'moon-trail')` из‑за этого всегда проходила, и подпункт
  «Все» оставался active на любой странице админки. Теперь активность
  определяется по `request()->path()`.
- **Подсветка группы «Логи» при раскрытии** — класс `_is-active` больше не
  привязан к состоянию dropdown/`localStorage`; подсвечивается только когда
  реально открыта страница логов.

## 1.2.0 - 2026-11-11

### Added

- Поддержка MoonShine 5 при сохранении совместимости с MoonShine 4.8+:
  `moonshine/moonshine` `^4.8 || ^5.0`. В CI добавлена матрица MoonShine 5.x-dev
  на PHP 8.4 (Laravel 12 и 13).
- Фильтры индекса для MoonShine 5 перенесены в `MoonTrailIndexPage` (в MS5
  фильтры читаются со страницы, а не из ресурса).
- `ActivityLogFilterData` читает и `filters[...]`, и `filter[...]`, поэтому
  стандартная форма фильтров MoonShine снова работает.

### Fixed

- Кнопка «Откатить к версии #N» показывается у всех версий, кроме текущей.
  Раньше её не было у исходной версии, а на текущей она была бесполезной.
- Модалка подтверждения отката получила CSS-классы `ms-al-modal-*`: раньше она
  рисовалась за экраном, потому что в CSS MoonShine нет нужных Tailwind-утилит.
- Если в `config/moontrail.php` нет ключа `ui_adapter` и установлен MoonShine,
  подставляется `moonshine` (раньше подставлялся `headless` и админка со старым
  конфигом отдавала 500). Явное значение не меняется.
- `modifyQueryBuilder` не падает, если пришёл `Relation`.
- `MoonTrailConfig::sensitiveHide` использует строгую фильтрацию строк (PHPStan на MS5).
- CI: установка зависимостей для матрицы Laravel 11 использует `--no-blocking`,
  потому что Packagist помечает все релизы Laravel 11 security advisories
  (фреймворк EOL). Поддержка Laravel 11 в `composer.json` сохранена.


## 1.0.2 - 2026-10-26

### Fixed

- Убрано автоматическое логирование выбора драйвера при загрузке приложения:
  `MoonTrail: runtime_resolved` и `MoonTrail: auto resolved to ...` больше не
  засоряют лог даже при `LOG_LEVEL=debug`. Выбор драйвера, аудит действий,
  остальные диагностические сообщения и сообщения об ошибках не изменены.

## 1.0.1 - 2026-10-19

### Fixed

- **`artisan view:cache` в приложении без MoonShine** — MoonShine-шаблоны
  (`x-moonshine::*`, helper `moonshine()`) больше не лежат в общем namespace `moontrail`.
  Они вынесены в `resources/moonshine-views/` с namespace `moontrail-moonshine`,
  который регистрируется только при `ui_adapter=moonshine`.
  `view:cache` компилирует все зарегистрированные namespace'ы, поэтому при
  `ui_adapter=livewire`/`headless` без установленного moonshine команда падала с
  `Unable to locate a class or view for component [moonshine::icon]`, и деплой
  host-приложения вынужденно шёл с `php artisan optimize --except=views`.
- **Засорение лога на каждом запросе** — диагностика выбора драйвера
  (`MoonTrail: runtime_resolved`) писалась на уровне `info` при каждом boot
  приложения, то есть на каждый HTTP-запрос. Теперь она пишется на уровне
  `debug` (`MoonTrailLogger::runtimeResolution()`), поэтому в production-логе
  с обычным `LOG_LEVEL` её нет.

### Changed

- **Публикация шаблонов** — `vendor:publish --tag=moontrail-views` публикует теперь два
  каталога: `resources/views/vendor/moontrail` (общие views и Livewire UI) и
  `resources/views/vendor/moontrail-moonshine` (MoonShine UI).

### Migration

- Хост, переопределявший MoonShine-шаблоны через опубликованные копии, должен
  переопубликовать их: `moontrail::components.menu-group` →
  `moontrail-moonshine::components.menu-group` (то же для `activity-tab`,
  `activity-timeline`, `entity-link`, `relation-entry`, `rollback-confirm`,
  `section-header` и `moontrail::pages.*`).

## 1.1.0 - 2026-03-22

### Multiple Activity Logging Backends

- **ActivityLoggerContract** — new contract for swappable activity logging backends. Default implementation `SpatieActivityLogger` wraps Spatie, with fallback to native database logger when Spatie is not installed.
- **Config option `activity_logger`** — choose from:
  - `auto` (default) — uses Spatie if available, otherwise native database logger
  - `spatie` — requires `spatie/laravel-activitylog` via Composer
  - `database` — uses native `moontrail_activity_log` table, no Spatie dependency
  - `none` — disables activity logging (versioning still works)
  - `custom` — resolves `ActivityLoggerContract` from container for custom implementations
- **HasMoonTrailVersioning trait** — lightweight alternative to `HasMoonTrail` for users who don't need Spatie's `LogsActivity` trait. Enables versioning and rollback with native database logger.
- **Silent failures config** — new `silent_failures` option to suppress observer exceptions (default: `false`, exceptions reported via `report()`).

### Documentation

- Updated README with comprehensive logging backend configuration section.
- Added guidance for `$fillable` requirement during rollback.
- Synced Russian README translation with all new features.

## 1.0.0 - 2026-03-21

### First public release

- Declared the first stable public release of MoonTrail.
- Finalized the v3 UI boundary refactor:
  - query/filter orchestration moved to dedicated support classes
  - activity detail rendering extracted to presentation helpers
  - timeline change counting extracted to `ActivityTimelineDataBuilder`
- Added new Blade presentation partials for reusable activity detail elements.
- Expanded test coverage for filter parsing/URL building and timeline data preparation.
- Confirmed release quality gates: full Pest suite and PHPStan pass.

## 0.4.0

### Rollback finalisation

- **Conflict classification** — `RollbackConflictException` now carries a machine-readable `reason` field (`db_constraint`, `unknown`). A new `RollbackConflictClassifier` maps raw `Throwable`s from inside the transaction to the appropriate reason, so callers can handle them programmatically.
- **Cancellable pre-event** — `ModelRollingBack` is now fired via `event()` before the DB transaction. If any listener returns `false` the rollback is aborted and `RollbackCancelledException` is thrown without touching the database. `ModelRolledBack` is dispatched after commit.
- **HTTP 409 for conflicts** — `RollbackController` now returns HTTP 409 for `RollbackConflictException` (DB constraint / concurrent write conflicts), 422 for validation or not-found version, and 422 for cancelled rollbacks.
- **`rollback.require_rules` config flag** — when `true`, rollbacks that receive no validation rules still run the validator (with an empty rule set, which passes). Default is `false` (unchanged behaviour: no rules → no validation).
- **`RollbackAuthorizationResolver`** — single source of truth for rollback permission checks, used by both `RollbackController` and `ActivityTimeline`. Eliminates the previous duplication.
- **UI: no-rights hint** — when `showRollback=true` but the current user cannot roll back, non-earliest version rows now show a muted, read-only "Rollback" chip with a tooltip `rollback_denied_hint` instead of silently hiding the control.
- **UI: snapshot timestamp in modal** — the rollback confirmation modal now displays the snapshot timestamp of the selected version, making it clear exactly which point in time will be restored.
- **UI: rollback rule** — rollback button is rendered for all versions **except the earliest** (minimum version id in the loaded set). This replaces the previous `$loop->last` heuristic which was unreliable with paginated version sets.
- **New i18n keys** — `rollback_confirm_snapshot_note`, `rollback_error_conflict`, `rollback_error_cancelled`, `rollback_no_rights`, `rollback_denied_hint` (en + ru).

## 0.3.0

### UI Redesign (v3)

- **Stage 5**: Centralised SVG icon library (`src/Support/SvgIcons`) — all icons now managed in one place; callers pass size and extra-class parameters.
- **Stage 6 (P0-01)**: Auto-tracked models now write to Spatie `activity_log` when `auto_track.log_to_activity` is `true` (default). `activity_id` is populated in `model_versions` so Show Diff works out of the box.
- **Stage 7**: Active-filter chips rendered above the index table — each chip removes its own filter; a Clear All link removes all at once.
- **Stage 8**: Accessibility — `role="list"`, `role="listitem"`, `role="dialog"`, `aria-modal`, `aria-labelledby`, `aria-expanded`, `aria-live`, `aria-pressed`, `scope="col"`, `datetime` attribute on `<time>`, `aria-hidden` on decorative elements, `focus-visible` rings, `prefers-reduced-motion` support, and mobile-responsive padding/grid adjustments.
- **Stage 9**: Test coverage — 35 new tests covering `SvgIcons`, KPI block rendering, filter chip logic (`renderActiveFilterChips`, `resolveFilterValue`, `buildRemoveFilterUrl`, `buildClearAllFiltersUrl`), accessibility attributes in timeline/diff-viewer/rollback modal.

## 0.2.0

- Rebranded product positioning to **MoonShine Logs**.
- Updated package metadata and UI-facing product naming (menu/title/translations).
- Added upgrade guide for rebranding and migration paths.
- Strategy B (strict breaking rename): switched public API to `MoonShine\\MoonTrail\\*`, `moontrail` config key/file, `moontrail:*` artisan commands, and `moonshine.moontrail.*` routes.
- Removed legacy `MoonShine\\ActivityLog\\*` branding from package entry points and documentation examples.

## 0.1.0

- Added versioning layer over spatie activity log
- Added rollback service with transaction and validation hooks
- Added MoonShine UI components (timeline, diff viewer, activity tab)
- Added MoonTrailResource and package routes/controllers
- Added unit and feature tests
