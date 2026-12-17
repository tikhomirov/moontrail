# MoonTrail

<p align="center">
  <img src="resources/assets/moontrail-logo.svg" alt="MoonTrail logo" width="220" height="220"/>
</p>

<p align="center">
  Language: <strong>English</strong> · <a href="README.ru.md">Russian translation</a>
</p>

<p align="center">
  Package: <code>tikhomirov/moontrail</code>
</p>

<p align="center">
  <a href="https://php.net"><img src="https://img.shields.io/badge/PHP-8.2%2B-blue" alt="PHP 8.2+" /></a>
  <a href="https://laravel.com"><img src="https://img.shields.io/badge/Laravel-11%2B-red" alt="Laravel 11+" /></a>
  <a href="https://moonshine-laravel.com"><img src="https://img.shields.io/badge/MoonShine-4.8%2B%20%7C%205.x-purple" alt="MoonShine 4.8+ or 5.x" /></a>
  <a href="https://phpstan.org/"><img src="https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg?style=flat" alt="PHPStan Level 9" /></a>
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-MIT-green" alt="MIT License" /></a>
</p>

**Short description:** Advanced logging for Laravel apps with change history, visual diff, model versioning, and safe rollback — MoonShine, Livewire, or headless UI.

**Full description:** MoonTrail is a complete logging and audit layer for Laravel applications with first-class MoonShine admin integration. It provides structured activity history, side-by-side field diff, snapshot-based model versioning, and transactional rollback with audit traceability. Three UI adapters: MoonShine admin panel, standalone Livewire components, or headless (programmatic API only). Supports hybrid logging: Spatie Activity Log, native database logger, or a custom implementation via contract.

> This release uses **strict breaking rename**:
> use only `MoonShine\\MoonTrail\\*`, `moontrail` config key/file, and `moontrail:*` commands.

---

## Quick Start

1. Install package and migrate:

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

2. Pick a UI adapter in `config/moontrail.php` (`ui_adapter`: `headless`, `moonshine` or `livewire`) — see [UI Adapters](#ui-adapters).

3. Add trait to model:

```php
use MoonShine\MoonTrail\Traits\HasMoonTrail;
```

4. Add history tab to resource (MoonShine adapter only):

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;
```

5. Optional installer (publishes config + migrations, asks for UI/logger):

```bash
php artisan moontrail:install
```

See the full step-by-step section in [Quick Start (Expanded)](#quick-start-expanded).

---

## Detailed Setup

1. Install:

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

2. Choose UI adapter in `config/moontrail.php`:

- `headless` — no UI, programmatic API only (default)
- `moonshine` — MoonShine admin UI, pages, routes, rollback controls
- `livewire` — standalone Livewire components

See [UI Adapters](#ui-adapters).

3. Choose trait:

- `HasMoonTrail` (requires Spatie)
- `HasMoonTrailVersioning` (Spatie not required)

4. Add history tab to your MoonShine resource (MoonShine adapter only):

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;
```

5. Optional installer (publishes config and migrations only):

```bash
php artisan moontrail:install
```

---

## Features

| Feature | Description |
|---|---|
| **Visual Diff Viewer** | Color-coded side-by-side comparison of field changes (added / modified / removed) |
| **Model Versioning** | Automatic full-attribute snapshots on every create, update, delete, and restore |
| **Transactional Rollback** | Restore any model to a previous version with row-level locking and validation |
| **IDOR & Policy Protection** | Secure access: Gate & policy checks (`view`, `viewAny`, `update`) on subject models before serving diffs or details |
| **Storage-Level Masking** | Sensitive data configured in `moontrail.ui.hidden_fields` / `moontrail.ui.masked_fields` masked pre-storage in both activity logs and version snapshots |
| **Octane & Worker Safe** | `MoonTrailObserver::withoutTracking()` for leak-free, scoped execution in long-running processes |
| **Timeline Component** | Chronological history with dates, authors, event badges, and inline diff |
| **Rollback Confirmation** | Alpine.js modal with snapshot timestamp and warnings before destructive actions |
| **Rollback Authorization** | Secure-by-default: rollback requires explicit opt-in via model method or Laravel policy |
| **Activity Log Resource** | Global MoonShine resource with filters, search, and paginated log browsing |
| **Auto-Tracking** | Track third-party models (e.g. `MoonshineUser`) via config — no trait needed |
| **Menu Integration** | `MoonTrailMenuItem::make()` with customizable default state (`menu.default_open`) and `localStorage` persistence |
| **Safe Chunked Pruning** | `moontrail:prune` deletes records in batches of 1,000 to prevent database table locks on large datasets |
| **Extensible** | Swap DiffRenderer, VersionManager, RollbackStrategy, ActivityFormatter via IoC |
| **Localized** | English and Russian translations included |
| **Dark Mode** | Full dark mode support in all UI components |

---

## When NOT to Use MoonTrail

Do not use MoonTrail when:
- you only need basic CRUD history and do not need snapshot versioning/rollback;
- you cannot guarantee Eloquent model consistency (custom storage without model-level invariants);
- rollback operations must be domain-orchestrated through business workflows only;
- strict audit retention is forbidden by policy and no pruning window is allowed.

MoonTrail is optimized for admin auditability with explicit version snapshots and rollback safety checks.

---

## Driver Decision Guide

Choose backend by operational needs:

- `spatie`:
  - best when you already use `spatie/laravel-activitylog`;
  - rich ecosystem compatibility;
  - default choice for most Laravel apps.

- `database`:
  - no Spatie dependency;
  - predictable schema under MoonTrail control;
  - good for minimal deployments and package portability.

- `custom`:
  - use when your read/write path must integrate with existing enterprise audit storage;
  - required minimal bindings: `ActivityLoggerContract`, `ActivityQueryContract`;
  - optional legacy compatibility bindings remain available but are deprecated.

- `none`:
  - disables activity log writes;
  - keeps versioning/rollback paths where applicable.

- `auto`:
  - resolves to `spatie` when installed, otherwise `database`;
  - boot log makes the final resolution explicit.

---

## UI Adapters

MoonTrail ships three interchangeable UI adapters configured via the `ui_adapter` key in `config/moontrail.php`:

| Adapter | Value | Provides | Requires |
|---|---|---|---|
| Headless | `headless` | Nothing visual — versioning, logging, rollback and programmatic API only. Default. | — |
| MoonShine | `moonshine` | Activity Log resource and pages, history tab (`WithMoonTrailTab`), rollback UI, HTTP endpoints, menu item | `moonshine/moonshine` |
| Livewire | `livewire` | Standalone Livewire components: `moontrail-index`, `moontrail-timeline`, `moontrail-timeline-modal`, `moontrail-diff-modal`, `moontrail-detail-modal` | `livewire/livewire` |

Behavior per adapter:

- **Routes and rollback/diff endpoints are registered only in the `moonshine` adapter** (they depend on `moonshine.*` config for prefix and middleware). See [HTTP Endpoints](#http-endpoints).
- The `WithMoonTrailTab` trait and `ActivityTimeline` MoonShine component only make sense in the `moonshine` adapter — they push MoonShine components to a MoonShine resource detail page.
- `headless` is for API-only usage: keep `HasMoonTrailVersioning`/`HasMoonTrail` on models and use the [Programmatic API](#programmatic-api).
- In `livewire` mode, mount the registered components in your own Blade views. The Livewire index supports `showKpi`, `onlyLogName` and `attributeColumns` — see [Isolated logs](#isolated-logs).

### Choosing an adapter

```bash
php artisan moontrail:install            # asks for UI adapter and logger
php artisan moontrail:install --ui=moonshine --logger=database
```

Or set it directly in `config/moontrail.php`:

```php
'ui_adapter' => 'moonshine', // headless | moonshine | livewire
```

> **Legacy published configs:** configs published before the adapter split have no `ui_adapter` key.
> If MoonShine is installed, MoonTrail keeps the old behaviour and runs as `moonshine`;
> otherwise it falls back to `headless`. Add the `ui_adapter` key explicitly to control this.

> **Changing `ui_adapter`** affects which views and routes are registered. Clear caches after changing it:
> `php artisan optimize:clear`.

---

## Environment Behavior Matrix

| Context | Behavior |
|---|---|
| HTTP | rollback/prune failures are explicit exceptions (no silent no-op), conflict and validation are mapped to HTTP status codes |
| CLI | `moontrail:prune` is fail-fast (`--days > 0`, no conflicting flags), exits with failure on invalid input |
| Queue/Jobs | service-level exceptions propagate from VersionManager/RollbackService unless caught by job code |
| Local | runtime resolution and lifecycle logs are emitted with structured context for debugging |
| Production | same fail-fast rules; logs remain structured and concise (runtime/observer/rollback/prune lifecycle) |

---

## Filter Options Strategy

`config/moontrail.php` now includes `filter_options.strategy`:

- `database_distinct` (default): options are loaded via distinct queries;
- `static`: options are loaded from static arrays, and no distinct query is executed.

Static values config:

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

Optional cache for distinct strategy:

```php
'filter_options' => [
    'strategy' => 'database_distinct',
    'cache' => [
        'enabled' => true,
        'ttl' => 60, // seconds
    ],
],
```

Deprecated warning keys remain as fallback for database strategy:
- `ui.warn_on_expensive_distinct_values`
- `ui.distinct_values_warn_threshold`

---

## Performance on Large Tables

MoonTrail ships out-of-the-box caches for the three queries that get slow on
multi-million-row `activity_log` tables, plus a PostgreSQL guard and an
index helper.

### Caches (enabled by default)

| Key | Default | What it protects |
|---|---|---|
| `ui.stats_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 300 / 86400 | KPI `GROUP BY event` aggregate |
| `ui.count_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 60 / 21600 | pagination `COUNT(*)` |
| `filter_options.cache.enabled` / `ttl` / `stale_ttl` | `false` / 3600 / 86400 | distinct filter values |

- Both stats and count caches use `Cache::flexible` (stale-while-revalidate)
  when the host supports it (Laravel ≥ 11.16); older versions fall back to
  `Cache::remember`.
- Cache keys are namespaced per activity driver, model class, isolated log
  names and active filters (excluding `page`), so configuration changes
  invalidate stale numbers.
- Graceful degradation: if the stats aggregate or the count fails
  (timeout, DB error), MoonTrail logs a warning and degrades instead of
  returning a 500 — KPI cards are hidden and pagination falls back to
  `simplePaginate` (no total). Failed results are never cached.

### statement_timeout (PostgreSQL)

Heavy uncached queries are wrapped in a guard that sets
`SET statement_timeout = '<N>s'` before the query and resets it to `0`
afterwards. Only works on PostgreSQL; if the database user lacks rights to
`SET`, queries run without the guard. Configure with:

```php
'ui' => [
    'statement_timeout' => 30, // seconds, 0 = off
],
```

### Index helper

Run once on production (and after switching drivers):

```bash
# Report existing/missing indexes without changes
php artisan moontrail:optimize-activity-indexes --check

# Create missing indexes (idempotent)
php artisan moontrail:optimize-activity-indexes
```

Creates btree indexes `(event, id)`, `(created_at)`, `(log_name, id)` and
GIN trigram indexes on `description`, `event`, `subject_type`, `log_name`
(requires the `pg_trgm` extension, which the command creates automatically).
On PostgreSQL every index is built with `CREATE INDEX CONCURRENTLY` — the
command refuses to run inside a transaction, so call it from artisan, not
from migrations. On sqlite only plain btree indexes are created.

### Search in filters

Filter selects (`event`, `log name`, `subject type`) are searchable when the
host bootstrap exposes `window.initSlimSelect` (see the global SlimSelect
integration); otherwise they stay native and fully functional.
Control with `moontrail.ui.searchable_filters` (default `true`).

### Search without JSON

The global search no longer runs `LIKE` over the `properties` (JSON) column
by default — on large tables that forces a seq scan. Enable it explicitly
when you need to find rows by attribute values:

```php
'ui' => [
    'search_in_json' => false, // default
],
```

---

## Custom Mode (Minimal Required Bindings)

For `activity_logger=custom`, MoonTrail requires only:
- `ActivityLoggerContract`
- `ActivityQueryContract`

Legacy compatibility contracts:
- `ActivityQueryUiContract`
- `ModelBackedActivityQueryContract`

These are deprecated compatibility layers and are no longer required by package boot validation.

### Custom Logger Example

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
        // Write to your audit storage and return activity id if you have one.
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

MoonTrail resolves these bindings at runtime and uses them for observer writes and UI/read-path queries.

---

## Behavior Guarantees and Breaking Semantics

Current guarantees:
- `overflow_strategy=prevent` checks limit **before insert** and throws `VersionLimitExceededException`;
- rollback with empty effective payload throws `NoChangesToRollbackException` (no fake success);
- prune is strict fail-fast on invalid input;
- runtime backend resolution is logged with configured/resolved driver and activity model;
- `activity_model` runtime metadata is the source of truth for resource/prune/model-version activity resolution.

Breaking behavior changes to account for:
- custom mode no longer requires deprecated UI/model-backed query bindings;
- prevent strategy now throws instead of warning-and-continue;
- guarded/no-fillable rollback now fails explicitly instead of silently doing nothing.

---

## Requirements

- **PHP** 8.2+ (MoonShine 5 requires PHP 8.4)
- **Laravel** 11+
- **MoonShine** 4.8+ or 5.x, optional
- **spatie/laravel-activitylog** 4.7+ (optional; used by default when installed)
- **Tailwind CSS** configured in the host app (required for package UI styles)
- **Alpine.js** in the host app (required for rollback modal and JSON expand/copy controls)

### Host Frontend Requirements (Important)

This package follows the common Laravel package approach:
- Blade views use inline Tailwind classes
- There is no frontend builder inside the package (`package.json`, Vite, Tailwind build pipeline)
- CSS compilation is the responsibility of the host application

Add package paths to `content` in your host app `tailwind.config.*`:

```js
content: [
    './resources/**/*.blade.php',
    './app/**/*.php',
    './vendor/tikhomirov/moontrail/resources/**/*.blade.php',
    './vendor/tikhomirov/moontrail/src/**/*.php',
]
```

If these paths are missing, UI elements (badges, sections, timeline, diff table) may render without proper styling.

> With a path repository (`"tikhomirov/moontrail": "@dev"` → `../moontrail`), Composer
> symlinks the package into `vendor/tikhomirov/moontrail`, so the same `content` paths
> apply unchanged.

---

## Installation

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

The package auto-discovers via Laravel's package discovery. No manual provider registration needed.

### Migrations

`php artisan migrate` is enough: the package registers its migrations via `loadMigrationsFrom`, so they run straight from the package `database/migrations` directory. Two tables are involved:

| Table | Created by | Needed when |
|---|---|---|
| `model_versions` | `2024_01_01_000001_create_model_versions_table.php` | Always (versioning/rollback) |
| `moontrail_activity_log` | `2024_01_01_000002_create_moontrail_activity_log_table.php` + two follow-up migrations (schema alignment, index optimization) | Only for the `database` logger (`activity_logger=database`) |

Key `model_versions` columns (useful when debugging the history/diff chain): `versionable_type`/`versionable_id` (polymorphic link to the model), `version` (per-record number), `snapshot` (full attribute JSON), `activity_id` (nullable link to the matching activity row — initial versions may have none), `event`, `is_rollback`, `rollback_to_version`, `author` morphs.

If you prefer to keep migrations in your app's `database/migrations` (for review or custom edits), publish them instead:

```bash
php artisan vendor:publish --tag=moontrail-versions
php artisan migrate
```

> **Note:** package migrations run from the package directory until you publish copies with the same file names; published copies then take precedence. Do not publish and modify copies unless you intend to own them — after publishing, upgrades of migration files must be merged manually.

## Rebranding Migration Notes

If you are upgrading from the original `tikhomirov/moon-trail` coordinates:

- Update `composer.json` to use `tikhomirov/moontrail`;
- Use namespace `MoonShine\\MoonTrail\\...`;
- Use config file/key `moontrail`.

See the CHANGELOG for migration details.

### Installation Wizard

```bash
php artisan moontrail:install
```

The wizard asks for a UI adapter and an activity logger, then:

- publishes `config/moontrail.php` (skips it if the file already exists — in that case it prints a reminder to set `ui_adapter` and `activity_logger` manually);
- copies package migrations to `database/migrations/`: `model_versions` always, the `moontrail_activity_log` migrations only when you pick the `database` logger.

What the wizard deliberately does **not** do:

- it does **not** run migrations (run `php artisan migrate` yourself as a separate deployment step);
- it does **not** modify application code (no model/resource patching);
- it does **not** publish views, lang files or assets (use `vendor:publish` tags below).

Flags:

```bash
php artisan moontrail:install --ui=moonshine   # headless | moonshine | livewire
php artisan moontrail:install --logger=database # spatie | database | none
```

Preconditions enforced by the installer: `moonshine/moonshine` must be installed before choosing the `moonshine` UI, `livewire/livewire` before the `livewire` UI, and `spatie/laravel-activitylog` before the `spatie` logger.

### Publish Assets (optional)

```bash
# Configuration
php artisan vendor:publish --tag=moontrail-config

# Blade views (for customization)
php artisan vendor:publish --tag=moontrail-views

# Translations
php artisan vendor:publish --tag=moontrail-lang

# Package CSS assets (stylesheet linked by the MoonShine adapter pages)
php artisan vendor:publish --tag=moontrail-assets
```

> The `moontrail-views` tag publishes two view namespaces: `moontrail` (adapter-agnostic
> views and Livewire UI) into `resources/views/vendor/moontrail`, and `moontrail-moonshine`
> (MoonShine UI, requires `moonshine/moonshine`) into
> `resources/views/vendor/moontrail-moonshine`.

> **Note:** If you publish views with `--tag=moontrail-views`, you must re-publish after
> upgrading the package to pick up any changes to the bundled templates.
> Alternatively, delete the published copies to fall back to the package originals.
> The same applies to published CSS assets (`--tag=moontrail-assets --force` to overwrite).

> The `moontrail-assets` tag copies `moontrail.css` and the logo to `public/vendor/moontrail`.
> The MoonShine adapter pages always link this stylesheet — publish the assets (or serve
> the file yourself), otherwise those pages render unstyled.

> **After publishing config or views in production**, clear the application cache:
> ```bash
> php artisan optimize:clear
> ```

---

## Quick Start (Expanded)

### Step 1: Add Trait to Your Model

```php
use MoonShine\MoonTrail\Traits\HasMoonTrail;

class Post extends Model
{
    use HasMoonTrail;

    protected $fillable = ['title', 'body', 'status'];
}
```

This enables:
- Activity logging: `HasMoonTrail` wires Spatie's `LogsActivity` options (below) and MoonTrail's own observer, which writes activity through the configured backend — see [Choosing Activity Logger](#choosing-activity-logger)
- Version snapshots on every model event
- Rollback support (disabled by default — see [Enabling Rollback](#enabling-rollback))

**Trait choice rule:** `HasMoonTrail` composes `HasMoonTrailActivity`, which hard-depends
on the `spatie/laravel-activitylog` package and throws at boot when it is missing —
independently of the `activity_logger` value. If Spatie is not installed, use
`HasMoonTrailVersioning`: it registers the same observer and works with every logging
backend, including `database`.

```php
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;

class Post extends Model
{
    use HasMoonTrailVersioning;
}
```

### Step 2: Add History Tab to Your MoonShine Resource

```php
use MoonShine\MoonTrail\Traits\WithMoonTrailTab;

class PostResource extends ModelResource
{
    use WithMoonTrailTab;
    // History tab is added automatically to the detail page
}
```

> This trait pushes a MoonShine `Tabs` component to the resource detail page, so it only
> works in the `moonshine` UI adapter. In `headless`/`livewire` adapters use the
> Livewire components instead — see [UI Adapters](#ui-adapters).
> Customize the tab via `activityTabLabel()`, `activityTabLimit()`, `activityTabShowRollback()`.

### Step 3: Add Activity Log to the Menu

In your `MoonShineLayout`:

```php
use MoonShine\MoonTrail\Support\MoonTrailMenuItem;

protected function menu(): array
{
    return [
        // ...your menu items...
        MoonTrailMenuItem::make(),
    ];
}
```

The `MoonTrailMenuItem` reads the icon and resource class from config automatically.

**That's it.** Every create, update, and delete on your model is now tracked with full versioning, visual diff, and rollback.

### Verify the Installation

1. `php artisan route:list --name=moontrail` — the two `admin/moontrail/*` routes exist (MoonShine adapter).
2. Open the Activity Log page via the admin menu (`MoonTrailMenuItem`).
3. Create or update a tracked model, then confirm a `model_versions` row appears (`versionable_type`, `snapshot`) and the history tab shows the entry.
4. Nothing logged? Check the trait is on the model, `versioning.enabled`, and the resolved logger — see [Mode → Requirements Matrix](#mode--requirements-matrix) and the log line about resolved driver.

---

## Enabling Rollback

Rollback is **disabled by default** (secure-by-default). The rollback button is only shown when the current user is explicitly authorized.

There are two ways to enable it:

### Option A — `isRollbackAllowed()` in the model (simple)

```php
class Post extends Model
{
    use HasMoonTrail;

    public function isRollbackAllowed(): bool
    {
        return true;
        // or: return auth()->user()?->isAdmin() ?? false;
    }
}
```

### Option B — Laravel Policy (recommended for fine-grained control)

Create a policy with a `rollback` method:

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

Register it in `AppServiceProvider` or `AuthServiceProvider`:

```php
use Illuminate\Support\Facades\Gate;

Gate::policy(Post::class, PostPolicy::class);
```

### Authorization matrix (secure-by-default)

| Condition | Result |
|---|---|
| MoonShine guard not authenticated | Deny |
| Policy registered with `rollback` method | Delegate to policy |
| No policy, model has `isRollbackAllowed()` | Use model method |
| Otherwise | Deny |

### When rollback is not allowed

When `showRollback` is enabled but the user does not have permission, the timeline shows a
muted read-only chip with a tooltip `"Rollback is not available: insufficient permissions."`
instead of silently hiding the control. This helps administrators understand that the feature
exists and why it is unavailable.

To hide the control entirely instead of showing the hint, call `->withoutRollback()` on the component:

```php
ActivityTimeline::make('History', $this)->withoutRollback()
```

---

## Rollback Mechanics

### What happens during rollback

1. **Pre-event** `ModelRollingBack` is fired (cancellable — see below).
2. A database transaction is opened with `lockForUpdate()` on the target row.
3. If the model is soft-deleted, it is restored.
4. The snapshot fields are written back to the model.
5. A new version is created with `is_rollback = true` and `rollback_to_version = N`,
   preserving the full audit trail.
6. The transaction is committed.
7. **Post-event** `ModelRolledBack` is fired with `fromVersion`, `toVersion`, and `newVersion`.

### Cancelling a rollback

Any listener that returns `false` from `ModelRollingBack` will cancel the rollback before any
database writes occur:

```php
use MoonShine\MoonTrail\Events\ModelRollingBack;

Event::listen(ModelRollingBack::class, function (ModelRollingBack $event): bool {
    if ($event->model instanceof Post && someCondition($event->model)) {
        return false; // cancel
    }
});
```

When cancelled, `RollbackCancelledException` is thrown and the controller returns HTTP 422.

### HTTP response codes

| Situation | HTTP Status |
|---|---|
| Not authenticated / policy / model denies | 403 |
| Version not found / validation fails / rollback cancelled | 422 |
| DB constraint / concurrent write conflict | 409 |
| Unexpected error | 500 |

### Rollback button visibility rule

The rollback button is shown for all versions **except the earliest** (the first snapshot
of the record). This is because rolling back to the very first version is equivalent to
restoring the initial create state, which is always available.

---

## HTTP Endpoints

Two package routes exist, registered **only in the `moonshine` UI adapter**. The prefix
follows your MoonShine prefix (default `admin`) and both routes inherit MoonShine
middleware + auth middleware:

| Method | URL (default prefix) | Purpose |
|---|---|---|
| `POST` | `/admin/moontrail/rollback` | Executes rollback (route name `moonshine.moontrail.rollback`) |
| `GET` | `/admin/moontrail/{activity}/diff` | Returns JSON `{html, event}` with rendered diff for an activity record (route name `moonshine.moontrail.diff`) |

These URLs are used by the timeline UI (diff fetch and rollback form). A 404 here usually
means the routes were not registered — check `ui_adapter` (see
[UI Adapters](#ui-adapters)) and run `php artisan route:list --name=moontrail`.

---

## Configuration

After publishing (`vendor:publish --tag=moontrail-config`):

```php
// config/moontrail.php

return [
    // Which UI to load: 'headless' | 'moonshine' | 'livewire' — see UI Adapters.
    'ui_adapter' => 'headless',

    // Activity backend: 'auto' | 'spatie' | 'database' | 'none' | 'custom'
    // (env var MOONTRAIL_LOGGER) — see Choosing Activity Logger.
    'activity_logger' => env('MOONTRAIL_LOGGER', 'auto'),

    // log_name values kept out of the general history, its filter and KPI totals.
    'isolated_log_names' => [],

    // Eloquent model used by the read-path when activity_logger is 'custom'.
    'activity_model' => \MoonShine\MoonTrail\Models\MoonTrailActivity::class,

    // true: observer exceptions are swallowed; false (default): reported via report().
    'silent_failures' => false,

    'versioning' => [
        'enabled'           => true,
        'max_versions'      => 50,              // 0 = unlimited
        'overflow_strategy' => 'delete_oldest',  // or 'prevent'
    ],

    'rollback' => [
        // Validate snapshot data against rules before restoring.
        'validate'      => true,

        // When true, rollback without any validation rules is denied.
        // When false (default), rollback without rules proceeds without validation.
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

    // Track models without adding the HasMoonTrail trait.
    'auto_track_models' => [
        // \MoonShine\Laravel\Models\MoonshineUser::class,
    ],

    // Whether auto-tracked models also write activity rows (not only versions).
    'auto_track' => [
        'log_to_activity' => true,
    ],

    // Models shown as sub-items in the Activity Log menu group.
    'tracked_models' => [
        // \App\Models\Post::class,
        // \App\Models\User::class,
    ],

    'menu' => [
        // false — completely hides the menu item.
        'enabled'        => true,
        // Override the default menu group/item label.
        'label'          => null,
        // Show the "All" link (unfiltered view); false + no tracked models hides the item.
        'show_all_item'  => true,
        // false — collapse sub-items into a single top-level item.
        'show_children'  => true,
        // Whether the menu group is open by default.
        'default_open'   => false,
        // Models to hide from sub-items (even if listed in tracked_models).
        'exclude_models' => [],
    ],

    // Defaults for the moontrail:install wizard.
    'installer' => [
        'safe_mode_default' => true,
        'default_models'    => [/* ... */],
        'non_interactive'   => [/* ... */],
    ],
];
```

> The full annotated config with every option lives in `config/moontrail.php` of the
> package; the sample above lists the keys that matter most for integration.

### Isolated logs

`isolated_log_names` lists `log_name` values that stay out of the general history, its log filter and the KPI totals. The rows remain in the same activity table. Mount the Livewire index with `onlyLogName` to show exactly one of those logs. `attributeColumns` replaces the log column with scalar values from `properties.attributes`.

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

### Choosing Activity Logger

MoonTrail supports multiple logging backends. Set the `activity_logger` option in `config/moontrail.php`:

```php
'activity_logger' => env('MOONTRAIL_LOGGER', 'auto'),
```

### Logging Modes

| Driver | Description |
|---|---|
| `spatie` | Spatie-backed logging (default when Spatie is installed) |
| `database` | MoonTrail native table (`moontrail_activity_log`) |
| `custom` | Bring your own logger/query implementations |
| `none` | Disable activity logging (versioning still works) |
| `auto` | Runtime switch: `spatie` if available, otherwise `database` |

### Mode → Requirements Matrix

| Mode | Hard requirements | Writes to | Reads from | If requirement is missing |
|---|---|---|---|---|
| `auto` | Nothing required. Resolves to `spatie` if `spatie/laravel-activitylog` is installed, otherwise `database` | Spatie `activity_log` or `moontrail_activity_log` | Same table as writes | — |
| `spatie` | `spatie/laravel-activitylog` installed + its `activity_log` table migrated | Spatie `activity_log` | Spatie `activity_log` | Runtime error when the logger or query is resolved |
| `database` | MoonTrail migrations (incl. `moontrail_activity_log`) migrated | `moontrail_activity_log` | `moontrail_activity_log` | `no such table: moontrail_activity_log` at runtime |
| `custom` | Container bindings for `ActivityLoggerContract` **and** `ActivityQueryContract` | Your implementation | Your implementation | Boot-time exception listing the missing binding |
| `none` | Nothing | Nothing (versioning still works) | Empty result sets | — |

> Mismatch symptoms: `spatie`/`auto` with Spatie absent → trait error
> `HasMoonTrailActivity requires spatie/laravel-activitylog` (see
> [Troubleshooting](#troubleshooting)); `database` without migrations → missing table.

### Decision Guide

- Choose `auto` if you want default behavior and can install/use Spatie.
- Choose `spatie` if your project already standardizes on `spatie/laravel-activitylog`.
- Choose `database` if you need MoonTrail without Spatie dependency.
- Choose `custom` if logs live in external storage or custom schema and you provide all required contracts.
- Choose `none` if you need only versioning/rollback and want zero activity writes.

> ⚠️ If using `custom` mode, you MUST bind:
> - `ActivityLoggerContract`
> - `ActivityQueryContract`
>
> Legacy compatibility bindings are optional (deprecated):
> - `ActivityQueryUiContract`
> - `ModelBackedActivityQueryContract`

**Using `database` mode:**

```bash
php artisan migrate
```

Then set `MOONTRAIL_LOGGER=database` in `.env` or update config. MoonTrail UI/Resource/Diff read from `moontrail_activity_log` in this mode.

⚠️ Database logger requires MoonTrail activity resource support (v2+).

**Custom mode (`custom`):**

```php
// In your ServiceProvider
$this->app->bind(ActivityLoggerContract::class, MyCustomLogger::class);
$this->app->bind(ActivityQueryContract::class, MyCustomActivityQuery::class);
$this->app->bind(ActivityQueryUiContract::class, MyCustomActivityQuery::class);
$this->app->bind(ModelBackedActivityQueryContract::class, MyCustomActivityQuery::class);
```

Set `activity_logger` to `custom`. If bindings are missing, MoonTrail now throws a clear runtime exception instead of recursive container resolution.

Read-path note: query implementations intentionally keep direct Eloquent access inside `ActivityQueryContract` implementations (`SpatieActivityQuery`, `DatabaseActivityQuery`, custom implementations). UI and pages consume only the contract.

### Silent Failures

By default, observer exceptions are reported via `report()`. Set `silent_failures` to `true` to swallow exceptions silently:

```php
'silent_failures' => false, // default: report errors
```

### Rollback and $fillable

Rollback restores only fields listed in the model's `$fillable` array. If `$fillable` is empty (fully guarded model), rollback will succeed but no fields will be restored. Make sure your model declares the appropriate `$fillable` fields for rollback to work correctly.

### Key Options

| Option | Default | Description |
|---|---|---|
| `ui_adapter` | `headless` | UI layer to load: `headless`, `moonshine` or `livewire` |
| `activity_logger` | `auto` | Activity backend: `auto`, `spatie`, `database`, `none`, `custom` |
| `versioning.max_versions` | `50` | Max snapshots per model instance. `0` = unlimited |
| `versioning.overflow_strategy` | `delete_oldest` | What to do when limit reached: `delete_oldest` or `prevent` |
| `rollback.validate` | `true` | Validate snapshot against rules before restoring |
| `rollback.require_rules` | `false` | When `true`, rollback without explicit rules is denied |
| `pruning.retention_days` | `90` | Default age threshold for `moontrail:prune` when `--days` is not passed |
| `silent_failures` | `false` | `true`: observer exceptions swallowed; `false`: reported via `report()` |
| `ui.warn_if_tailwind_missing` | `true` | Logs a warning if host Tailwind config is missing package `content` paths |
| `ui.hidden_fields` | `[password, ...]` | Fields hidden from diff globally (stripped before storage) |
| `ui.masked_fields` | `[password, ..., token]` | Fields shown in diff as masked placeholders |
| `isolated_log_names` | `[]` | `log_name` values excluded from general history, filter and KPI totals |
| `filter_options.cache.enabled` | `false` | Cache distinct-based filter options (`database_distinct` only) |
| `filter_options.cache.ttl` | `3600` | Cache TTL in seconds for filter options |
| `filter_options.cache.stale_ttl` | `86400` | Stale-while-revalidate window for filter options |
| `ui.stats_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 300 / 86400 | Cache for KPI stats aggregate |
| `ui.count_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 60 / 21600 | Cache for pagination COUNT |
| `ui.statement_timeout` | `30` | PostgreSQL statement_timeout for heavy uncached queries (0 = off) |
| `ui.searchable_filters` | `true` | Searchable filter selects (needs host SlimSelect bootstrap) |
| `ui.search_in_json` | `false` | Include `properties` (JSON) in the global search |
| `auto_track_models` | `[]` | Models tracked automatically without the trait |
| `auto_track.log_to_activity` | `true` | `false`: auto-tracked models write versions only, no activity rows |
| `tracked_models` | `[]` | Models shown as Activity Log menu sub-items (also auto-tracked) |
| `menu.enabled` / `menu.default_open` | `true` / `false` | Menu item visibility and initial group state |

---

## Model Configuration

### Track Only Specific Fields

```php
class Post extends Model
{
    use HasMoonTrail;

    protected static array $logAttributes = ['title', 'body', 'status'];
    protected static bool $logOnlyDirty = true;
}
```

### Exclude Fields from Version Snapshots

```php
public function getVersionExcludedFields(): array
{
    return ['cached_data', 'temp_token'];
}
```

---

## Auto-Tracking (No Trait Required)

For third-party models you cannot modify (e.g. `MoonshineUser`), use the config:

```php
'auto_track_models' => [
    \MoonShine\Laravel\Models\MoonshineUser::class,
],
```

The package attaches its observer at boot time — no trait or code changes needed.

Models listed in `tracked_models` also get the observer attached (merged with
`auto_track_models`) **and** appear as sub-items of the Activity Log menu group, each with
a filtered view showing only that model's activity.

Models that already use `HasMoonTrail` are skipped by auto-tracking, because the trait
attaches the observer itself.

---

## Menu Configuration

The Activity Log menu item/group is controlled by the `menu` block in `config/moontrail.php`
(see [Configuration](#configuration)). The menu item itself is added with
`MoonTrailMenuItem::make()` in your `MoonShineLayout` menu:

| Option | Default | Effect |
|---|---|---|
| `menu.enabled` | `true` | `false` hides the menu item completely |
| `menu.label` | `null` | Overrides the default group/item label |
| `menu.show_all_item` | `true` | Shows the unfiltered "All" link; `false` + no tracked models hides the item entirely |
| `menu.show_children` | `true` | `false` collapses sub-items into a single top-level item |
| `menu.default_open` | `false` | Whether the group is open by default (state persists in `localStorage`) |
| `menu.exclude_models` | `[]` | Models hidden from sub-items even if listed in `tracked_models` |

Sub-items come from `auto_track_models` + `tracked_models`. The resource class, icon and
menu registration come from the `resource` block (`class`, `menu_icon`, `in_menu`).

---

## Programmatic API

### Diff Viewer

```php
use MoonShine\MoonTrail\Diff\DiffComputer;

// From two attribute arrays
$changes = DiffComputer::compute(
    before: ['name' => 'Old', 'status' => 'draft'],
    after:  ['name' => 'New', 'status' => 'draft'],
    hiddenFields: ['password'],
);

// From a Spatie Activity record
$changes = DiffComputer::fromActivity($activity);

// Render to HTML
$html = app(\MoonShine\MoonTrail\Contracts\DiffRendererContract::class)->render($changes);
```

Each `FieldChange` contains: `field`, `oldValue`, `newValue`, and `type` (`Added`, `Modified`, `Removed`, `Unchanged`).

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

// Simple rollback (no validation)
$model = $service->rollback($post, targetVersion: 3);

// Rollback with validation rules
$model = $service->rollback($post, targetVersion: 3, rules: [
    'title' => 'required|min:3',
]);
```

Rollback is wrapped in a database transaction with `lockForUpdate()`. The observer is
automatically suspended during rollback to prevent duplicate version creation.

Possible exceptions:

| Exception | When |
|---|---|
| `ModelVersionNotFoundException` | Target version does not exist |
| `RollbackDeniedException` | Authorization denied (no policy, model denies) |
| `RollbackCancelledException` | A `ModelRollingBack` listener returned `false` |
| `RollbackConflictException` | DB constraint or concurrent write conflict (has `->reason` field) |
| `ValidationException` | Snapshot data failed validation rules |

---

## Events

| Event | Payload | Fired When |
|---|---|---|
| `ActivityLogged` | `$activity`, `$event`, `$subject`, `$causer` | Dispatched immediately after an activity log entry is written |
| `VersionCreated` | `$model`, `$version` | A new version snapshot is stored |
| `ModelRollingBack` | `$model`, `$targetVersion`, `$version` | Before rollback — **cancellable** (return `false` to abort) |
| `ModelRolledBack` | `$model`, `$fromVersion`, `$toVersion`, `$newVersion` | After successful rollback and transaction commit |

### Event lifecycle and transaction boundaries

```
event(ModelRollingBack)   ← fired BEFORE the transaction; return false to cancel
  └─ DB::transaction
       ├─ lockForUpdate
       ├─ restore (if soft-deleted)
       ├─ fill + save
       └─ createVersion (is_rollback=true)
event(ModelRolledBack)    ← fired AFTER commit; guaranteed data in payload
```

---

## Artisan Commands

```bash
# Prune records older than config('moontrail.pruning.retention_days')
php artisan moontrail:prune

# Custom retention period
php artisan moontrail:prune --days=30

# Selective pruning
php artisan moontrail:prune --versions-only
php artisan moontrail:prune --activity-only

# Prune specific model type
php artisan moontrail:prune --model="App\Models\Post"

# Create performance indexes for the activity table (idempotent)
php artisan moontrail:optimize-activity-indexes --check
php artisan moontrail:optimize-activity-indexes

# Interactive installer
php artisan moontrail:install
```

Schedule in `routes/console.php`:

```php
Schedule::command('moontrail:prune')->daily();
```

Pruning config:

```php
'pruning' => [
    'enabled' => true,
    'retention_days' => 30,
    'schedule' => 'daily',
],
```

CLI `--days` always overrides configured retention for one-off runs.

---

## Contracts & Extensibility

Every core service is bound via an interface and can be swapped:

| Contract | Default | Purpose |
|---|---|---|
| `ActivityLoggerContract` | `SpatieActivityLogger` | Writes activity log entries (swappable backend) |
| `DiffRendererContract` | `HtmlDiffRenderer` | Renders `FieldChange[]` → HTML |
| `VersionManagerContract` | `VersionManager` | Creates / retrieves / compares versions |
| `RollbackStrategyContract` | `RollbackService` | Executes transactional rollback |
| `ActivityFormatterContract` | `DefaultActivityFormatter` | Formats event labels / icons / colors |

```php
// In a ServiceProvider
$this->app->bind(DiffRendererContract::class, MyCustomDiffRenderer::class);
```

---

## Disabling Tracking Temporarily (Octane / Seeders / Bulk Ops)

To execute operations without recording activity logs or version snapshots (e.g. during migrations, seeders, or background jobs):

```php
use MoonShine\MoonTrail\MoonTrailObserver;

$user = MoonTrailObserver::withoutTracking(function () {
    return User::create([
        'name' => 'System Worker',
        'email' => 'worker@internal.local',
    ]);
});
```

`withoutTracking()` guarantees state restoration even if an exception occurs, making it safe for long-running workers (Laravel Octane, Swoole, Queue workers).

---

## Security

- All package routes are protected by MoonShine's authentication and session middleware.
- IDOR protection: diff endpoints and activity views check Laravel Gates/Policies (`view`, `viewAny`) for the underlying model.
- Storage-level sanitization: sensitive fields configured in `moontrail.ui.hidden_fields` are stripped before persistence.
- Rollback is **secure-by-default**: the button is hidden unless explicitly allowed.
- Authorization uses a single `RollbackAuthorizationResolver` shared by both the controller and the UI component.
- Rollback actions require confirmation via an Alpine.js modal that displays the snapshot timestamp and version number.
- DB conflicts during rollback return HTTP 409 (not 500), so the client can distinguish a conflict from an unexpected server error.

---

## Development

```bash
composer test           # run tests (Pest)
composer test:coverage  # tests with coverage
composer test:types     # PHPStan level 9
composer lint           # fix code style (Pint)
composer lint:test      # check code style only
composer refactor       # apply Rector
composer ci             # full CI: rector + pint + phpstan + tests
```

### Troubleshooting

1. **Rollback buttons not visible**
   - **Most likely cause:** `isRollbackAllowed()` returns `false` (the default) and no policy is registered. See [Enabling Rollback](#enabling-rollback).
   - When a user has no permission, a muted read-only hint is shown instead of the button. If you see the hint, rollback is reachable but blocked by authorization.
   - If you published views with `--tag=moontrail-views`, re-publish after upgrading to pick up template changes.

2. **Package UI looks unstyled (Tailwind classes missing)**
   - Ensure your host app includes package paths in `tailwind.config.*` `content`.
   - Ensure Alpine.js is loaded in the host app layout (required for rollback modal and JSON controls).

3. **`composer test:coverage` fails with `No code coverage driver available`**
   - Install and enable one driver: **PCOV** or **Xdebug**.
   - Example (PCOV):

```bash
php -d pcov.enabled=1 ./vendor/bin/pest -c phpunit.xml.dist --coverage --min=80
```

4. **`no such table: moontrail_activity_log` / `no such table: model_versions`**
   - Migrations have not been run. The package loads its migrations via
     `loadMigrationsFrom`, so plain `php artisan migrate` is enough; alternatively
     publish them first (`vendor:publish --tag=moontrail-versions`) and migrate —
     see [Migrations](#migrations).
   - `moontrail_activity_log` is only needed when the resolved logger is `database`;
     `model_versions` is always required.

5. **`HasMoonTrailActivity requires spatie/laravel-activitylog`**
   - The model uses `HasMoonTrail` (or `HasMoonTrailActivity`), which hard-depends on
     Spatie's `LogsActivity` trait, but Spatie is not installed. Either install
     `spatie/laravel-activitylog`, or switch the model to `HasMoonTrailVersioning`.
     See [Quick Start (Expanded)](#step-1-add-trait-to-your-model) and the
     [Mode → Requirements Matrix](#mode--requirements-matrix).

6. **"Failed to load diff. Please try again."** in the timeline
   - The timeline fetches `GET {moonshine-prefix}/moontrail/{activityId}/diff`. Check in order:
     1. Check `storage/logs/laravel.log` around the time of the click — a logged exception
        means the endpoint returned 500, and the cause is in the log, not in this chain.
     2. The version row's `activity_id` points to an existing activity record. Versions
        created while the activity write failed (e.g. the table was missing — look for
        `MoonTrail: activity_log_write_failed` in the log) get `activity_id = null` and
        can never load a diff.
     3. The activity table (Spatie `activity_log` or `moontrail_activity_log`) actually
        contains a row with that id (a `none` logger writes no rows — diff cannot work).
     4. Call `GET /admin/moontrail/{id}/diff` directly (browser/curl) to see the raw
        response: `404` = no activity record for that id (or routes missing), `403` =
        viewing denied.
     5. Routes registered only in the `moonshine` adapter — see
        [HTTP Endpoints](#http-endpoints) and [UI Adapters](#ui-adapters).
   - **Repair:** versions with a broken/null `activity_id` cannot be repaired retroactively.
     Re-saving the model creates a fresh consistent version+activity pair; old broken
     versions can be pruned (`moontrail:prune`) or ignored.
   - **Diff authorization semantics (403):** the endpoint requires an authenticated
     MoonShine user and, when the subject model has a policy, `view` on the subject
     (`viewAny` on the class if the subject row is gone). `isRollbackAllowed()` and
     rollback policies are **not** involved in diff loading — see
     [Enabling Rollback](#enabling-rollback) for rollback-only authorization.

7. **Rollback modal appears off-screen or the confirm button does nothing**
   - A stale published asset. Re-publish the package CSS and hard-refresh the browser:
     ```bash
     php artisan vendor:publish --tag=moontrail-assets --force
     ```
     then reload with disabled cache (Ctrl/Cmd+Shift+R). The page CSS link carries a
     `?v=<mtime>` cache-buster derived from the published file's modification time —
     re-publishing changes the mtime and thus the URL; a hard refresh is still needed
     if the browser cached the old URL.

8. **Changes to the package (path repository) have no effect**
   - When the package is connected as a path repository (`"tikhomirov/moontrail": "@dev"` →
     `../moontrail`), edits to its config, assets or views are cached by Laravel. After
     changing package assets/config/views run:
     ```bash
     php artisan optimize:clear
     ```
     Also run `composer dump-autoload` after renaming/adding package classes.

9. **UI loads but routes/menu/resource behave unexpectedly (or vice versa)**
   - Check the effective `ui_adapter`. Published configs predating the adapter split have
     no `ui_adapter` key; with MoonShine installed MoonTrail then silently runs as
     `moonshine`, without MoonShine — as `headless`. Set the key explicitly. See
     [UI Adapters](#ui-adapters).

10. **Menu item missing or sub-items wrong**
   - Menu behaviour is controlled by the `menu` config block and `tracked_models` /
     `auto_track_models` — see [Menu Configuration](#menu-configuration).

11. **Published config looks fine, but the app behaves per package defaults**
   - `php artisan config:show moontrail` shows the **effective** values: your published
     `config/moontrail.php` merged over the package defaults. A stale published copy may
     be missing newer keys (`ui_adapter`, `activity_logger`, `isolated_log_names`,
     `filter_options`, `menu`, …) while defaults still fill them in.
   - Compare the published file with the package one and refresh it (this overwrites your
     customizations — review the diff first):
     ```bash
     php artisan vendor:publish --tag=moontrail-config --force
     php artisan optimize:clear
     ```

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Additional Docs

- [CONTRIBUTING.md](CONTRIBUTING.md)
- [ABOUT.md](ABOUT.md)

## License

MIT — see [LICENSE.md](LICENSE.md).
