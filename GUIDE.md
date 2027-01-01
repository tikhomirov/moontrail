# MoonTrail · Reference

[← MoonTrail](README.md)

## Features

MoonTrail is a Laravel/Eloquent package, not just a MoonShine extension. Headless is the default; MoonShine and Livewire are optional adapters.

| Feature | Contract |
|---|---|
| Versioning | Snapshots of supported safe attributes on Eloquent events; bulk SQL writes bypass events |
| Comparison | Authorized comparison of safe fields; protected fields, raw authors and arbitrary legacy descriptions are withheld |
| Rollback | Transactional restore of permitted fields with fresh state verification, validation and one-time confirmation |
| Activity | Native database, stock Spatie, none or explicitly integrated custom storage; UI requires a trusted discovery scope and per-record access |
| Storage | Durable ledger, monotonic version numbers, immutable owned activity association, retention without identity reuse |
| UI | English/Russian timeline and diff, optional MoonShine or Livewire, headless without admin dependencies |

See the [security record boundary](docs/security-record-boundary.md) and [upgrade and recovery](docs/upgrade.md).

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
- In `livewire` mode, mount the registered components in your own Blade views. The Livewire index supports `showKpi`, `onlyLogName` — see [Isolated logs](#isolated-logs).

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
> Only an existing legacy config array without this key activates `moonshine` automatically when the installed Composer version is supported (^4.18.2 or ^5.0). A fresh install or an unsupported/unknown version stays `headless`. Explicitly choosing an unsupported MoonShine adapter fails with upgrade/headless instructions before its UI registrations. Set `ui_adapter` explicitly to control this; headless does not depend on MoonShine.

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

In authorized UI, options derive only from the authorized discovery scope; shared raw caches are bypassed. Static options are intersected with observed authorized values.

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

### Caches (trusted raw queries only)

Stats, count and distinct caches apply to trusted raw activity queries, not security-scoped UI. Raw shared caching requires a trusted `ActivityCacheNamespace` binding. Keys incorporate actual connection and scope; Redis supports fenced stale-while-revalidate, and unsupported stores bypass unsafe publication. Failed refreshes never extend freshness. When unavailable, raw count can fall back to simple pagination. See [cache contract](docs/security-record-boundary.md#raw-activity-aggregate-and-filter-cache).

### statement_timeout (PostgreSQL)

`ui.statement_timeout` bounds raw heavy reads on the actual PostgreSQL query PDO, preserving the previous timeout and host transaction semantics. A lost connection is not silently retried on an unguarded PDO. Zero disables the guard. Scoped UI does not share raw cache/timeout diagnostics.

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

Authorized UI search accepts only canonical subject identity and approved event/log labels. `ui.search_in_json` is a trusted raw query option and cannot enable JSON search in scoped UI.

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

- **PHP** 8.2+ for Laravel 12; 8.3+ for Laravel 13 (MoonShine 5 requires PHP 8.4).
- **Laravel framework** 12 or 13. Laravel 11 (PHP 8.2+) is EOL and retained only for legacy compatibility testing, not recommended for production. Standalone Illuminate components are not supported.
- **Brick Math** is a required runtime dependency and is resolved by Composer alongside the installed Laravel version; no admin UI, external activity logger or development packages are needed for headless use.
- **MoonShine** 4.18.2+ or 5.x, optional. Earlier 4.x releases are not supported: the upstream [security advisory GHSA-54q6-6rhc-7gc4](https://github.com/moonshine-software/moonshine/security/advisories/GHSA-54q6-6rhc-7gc4) is fixed in 4.18.2.
- **spatie/laravel-activitylog** 4.7+ (optional; used by default when installed)
- **Tailwind CSS** configured in the host app (required for package UI styles)
- **Alpine.js** in the host app (required for rollback modal and JSON expand/copy controls)

### Verified candidate compatibility

Physical PHP versions: 8.2.37, 8.3.38, 8.4.29. Tested Laravel 11.57.2 (legacy/EOL only), 12.78.0, 13.50.0 (PHP 8.3+); Livewire 3.8.15; MoonShine 4.18.2 and 4.21.1; MoonShine 5.0.0 and 5.1.0 on PHP 8.4 with Laravel 12/13 and also Laravel 11 (legacy/EOL test only); stock Spatie 4.12.3. These are tested points, not every Cartesian combination. MoonShine 4.8 was security-blocked; Laravel 13 with PHP 8.2 is upstream incompatible.

| Gate | Accepted PR #5 results |
|---|---|
| Actual no-dev ZIP installation | 38 PASS, 3 security exclusions, 1 upstream incompatibility |
| Browser/server authorization | 18 lanes, 36 cold/cached phases |
| Upgrade from 1.3.2 and recovery | 6 lanes native/stock Spatie × SQLite 3.40.1, MySQL 8.0.46, PostgreSQL 19.0 |
| Fresh installed roundtrip | 7 lanes, including PostgreSQL+Redis 7.4.12 (PhpRedis 6.2.0) |
| Source | 614 tests, 2497 assertions on the locked quality lane; 12 additional stable development environments |
| Hosted CI | 24/24 jobs successful, including the required exact acceptance gate |

Physical DB lanes used PHP 8.3.38 (native Laravel 12.78.0, stock Spatie Laravel 13.50.0). [PR #5](https://github.com/tikhomirov/moontrail/pull/5), accepted candidate `8f8daa12961ccc360c46a8befad01e6f28acddaa`, passed independent Astra High review and [hosted GitHub CI](https://github.com/tikhomirov/moontrail/actions/runs/53064101426). Across the installed acceptance cohort: 69 actual successful scenarios, 3 security exclusions and 1 upstream incompatibility; exclusions are not passes. These results apply to the pinned accepted candidate and tested points only, not a guarantee of CVE-free behavior or readiness of every host configuration. No customer production deployment is claimed. Laravel 11 is EOL and not recommended for production.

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

Choose the backend in configuration before running `php artisan migrate`. Core migrations are automatically registered; native activity migrations are registered only when the effective backend is `database`. Core migration also prepares the durable ledger, confirmations and mixed identity schema. The main record tables are:

| Table | Created by | Needed when |
|---|---|---|
| `model_versions` | `2024_01_01_000001_create_model_versions_table.php` | Always (versioning/rollback) |
| `moontrail_activity_log` | `2024_01_01_000002_create_moontrail_activity_log_table.php` + additive alignment, indexes, identity widening and provenance preparation | Only for the `database` logger (`activity_logger=database`) |

Key `model_versions` columns (useful when debugging the history/diff chain): `versionable_type`/`versionable_id` (polymorphic link to the model), `version` (per-record number), `snapshot` (sanitized attribute JSON), `activity_id` (nullable link to the matching activity row — initial versions may have none), `event`, `is_rollback`, `rollback_to_version`, `author` morphs.

If you prefer to keep migrations in your app's `database/migrations` (for review or custom edits), publish them instead:

```bash
php artisan vendor:publish --tag=moontrail-versions
php artisan migrate
```

> **Note:** package migrations run from the package directory until you publish copies with the same file names; published copies then take precedence. Do not publish and modify copies unless you intend to own them — after publishing, upgrades of migration files must be merged manually.

For a selected stock Spatie backend, first install and migrate the host's own activity table. The package does not automatically prepare external storage on fresh installs. In a frozen maintenance window with a verified backup, explicitly run:

```bash
php artisan moontrail:prepare-activity --logger=spatie --database=<actual-connection>
```

The command adds only nullable correlation and binding columns and the correlation unique index. It refuses the wrong connection, absent/non-stock table, incompatible ID schema or missing subject/causer indexes. It never widens external Spatie keys. Choose the host key schema appropriate to its models (a mixed varchar ID schema supports decimal, UUID and ULID), then prepare again. Package-owned writes fail closed until the storage is compatible and prepared. For a late native backend, select `database`, restart/configure the app and migrate first; if a prior migration was recorded with the backend absent, run `moontrail:prepare-activity --logger=database --database=<actual-connection>` to repair the existing native table without replaying old basenames. The `moontrail-native-activity` publication tag is also available for explicitly publishing native migrations.

The historical combined migration `2026_12_31_000007_add_activity_provenance.php` is preserved byte-for-byte, but no longer automatically registered or published for fresh installations. Its existing migration-ledger entry and already-published host file remain untouched; new core/native preparation is additive. On an upgrade, review any **unrun** legacy host-published migration before applying it, as that historical file also prepared an existing same-connection Spatie table. Never overwrite, rename or replay installed migration files.

Freeze all writers (including queue workers, external DB writers and retention) and verify a full compatible backup before applying the identity widening migrations. Keep the independently captured latest version-store manifest. The migration preserves store UUID, ledger generation/high-water, numeric version/activity IDs and original V1 claims, with durable pre-DDL row/index/ledger hashes and native proof attestations. Migration 000011 preserves permanent non-payload spent receipts and includes their retired state in the latest backup manifest; never prune these receipts. It rotates the restore epoch only after successful verification; interrupted preparation remains unavailable until exact resume. If verification fails or the stored data changed during the freeze, restore the verified backup rather than rebuilding claims or forcing readiness. Downgrade requires full backup restore, not destructive migration rollback. See [security record boundary](docs/security-record-boundary.md) for identity and provenance limitations.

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
- Safe attribute snapshots on supported tracked Eloquent events
- Rollback support (disabled by default — see [Enabling Rollback](#enabling-rollback))

**Trait choice rule:** `HasMoonTrail` composes `HasMoonTrailActivity`, which hard-depends
on the `spatie/laravel-activitylog` package and throws at boot when it is missing —
independently of the `activity_logger` value. If Spatie is not installed, use
`HasMoonTrailVersioning`. This trait creates snapshots only by default. To write activities too, see the [model example](README.md#quick-start).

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
> works in the explicitly selected `moonshine` UI adapter. For standalone Livewire components select `livewire`; headless registers no UI and requires your own authorized integration — see [UI Adapters](#ui-adapters).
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

The selected model can now produce safe version snapshots on supported Eloquent events. User-facing history and rollback remain denied until you configure the record authorization below; global browsing additionally requires a trusted discovery scope.

### Verify the Installation

1. `php artisan route:list --name=moontrail` — the four `admin/moontrail/*` routes exist (MoonShine adapter).
2. After configuring the record authorization and discovery provider below, open the Activity Log page via the admin menu (`MoonTrailMenuItem`).
3. Create or update a tracked model, then confirm a `model_versions` row appears (`versionable_type`, `snapshot`) and, after authorization, the history tab shows the entry. Also test denied access.
4. Nothing logged? Check the trait is on the model, `versioning.enabled`, and the resolved logger — see [Mode → Requirements Matrix](#mode--requirements-matrix) and the log line about resolved driver.

---

## Enabling Rollback

History and rollback deny by default. First attest the physically isolated connection in `moontrail.authorization.isolated_connection`, configure the actual guard, trusted subject type and per-record `view`. Soft-deleted subjects also require `viewMoonTrailArchive`; hard-deleted subjects are denied. Global browsing requires a separate `ActivityScopeProvider` (see [security boundary](docs/security-record-boundary.md)); `viewAny` cannot substitute for per-record access.

### Option A — `isRollbackAllowed()` in the model (simple)

MoonShine only, when Gate/policy has no decision. Explicit Gate denial wins. Model opt-in never replaces view or other required checks.

### Option B — Laravel Policy (recommended for fine-grained control)

Implement `view(User $user, Post $post)` and `rollback(User $user, Post $post)` using your application's actual rules; register the policy with Laravel Gate. Headless and Livewire require Gate/policy rather than model opt-in.

### Authorization matrix (secure-by-default)

| Condition | Result |
|---|---|
| Missing actor, isolated connection, trusted type or view | Deny |
| Any isolated log configured | Version history and rollback unavailable |
| Missing separate rollback permission or verified target | Deny |
| Stale/replayed/missing confirmation | Deny |

### When rollback is not allowed

The UI omits the action for the current version; unavailable history is explicitly indicated, not shown as an empty history. Never bypass these checks through direct POST or raw ORM relations.

## Rollback Mechanics

### What happens during rollback

The built-in `ConfirmedRollbackContract` issues an opaque five-minute token bound to the exact target, actor, trusted session/context, current subject state and store epoch. Confirmation rechecks current access and state. Locks, server validation of the actual safe payload, source save, new version allocation, retention and receipt share one transaction. Protected values remain current; ambiguous nested changes are skipped. An unverified or damaged activity link does not become a rollback target via its legacy activity ID.

### Cancelling a rollback

A synchronous `ModelRollingBack` listener can return false inside the transaction. A vetoed save also cancels the operation; do not make irreversible external changes in veto/validation callbacks. `ModelRolledBack` fires after outermost commit.

### HTTP response codes

Hidden/missing records receive the same 404 from the controller; conflict/stale confirmation 409; validation, veto or no safe change 422. Application middleware may redirect guests or reject CSRF first.

### Rollback button visibility rule

Only an eligible historical version, not the current version, with permission and verified target. UI visibility is not the server authorization boundary.

## HTTP Endpoints

MoonShine adapter only, under the configured panel prefix (normally `admin`). Livewire uses its components; headless registers no UI routes.

| Method | URL | Purpose |
|---|---|---|
| POST | /admin/moontrail/rollback/preview | `modelVersion` → `confirmation` (no-store) |
| POST | /admin/moontrail/rollback | Same version ID and confirmation token, session/CSRF |
| GET | /admin/moontrail/versions/{version}/diff | Authorized version comparison |
| GET | /admin/moontrail/{activity}/diff | Authorized activity comparison |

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

    // true: observer exceptions are swallowed; false (default): reported with sanitized diagnostics.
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

`isolated_log_names` excludes exact log names from general listing, filters and KPI. Server-mounted Livewire `onlyLogName` and direct activity views require the separate `viewMoonTrailIsolatedLog` Gate for each subject and log name. Arbitrary JSON columns, descriptions and authors are withheld from user listings. With any isolated names configured, all user-facing **version** history and rollback are unavailable, even to an authorized isolated-log viewer: ordinals/gaps could reveal other history. Trusted writes and raw APIs remain available. See [security boundary](docs/security-record-boundary.md).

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

Set `MOONTRAIL_LOGGER=database` in `.env` or update config **before** migration; restart workers after switching. MoonTrail UI/Resource/Diff read from `moontrail_activity_log` in this mode.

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

By default, observer exceptions are reported with sanitized diagnostics. Set `silent_failures` to `true` to swallow exceptions silently:

```php
'silent_failures' => false, // default: report errors
```

### Rollback and $fillable

Rollback restores only permitted fillable fields under the current privacy policy; no safe payload is an explicit failure.

### Key Options

| Option | Default | Description |
|---|---|---|
| `ui_adapter` | `headless` | UI layer to load: `headless`, `moonshine` or `livewire` |
| `activity_logger` | `auto` | Activity backend: `auto`, `spatie`, `database`, `none`, `custom` |
| `versioning.max_versions` | `50` | Max snapshots per model instance. `0` = unlimited |
| `versioning.overflow_strategy` | `delete_oldest` | What to do when limit reached: `delete_oldest` or `prevent` |
| `rollback.validate` | `true` | Validate safe merged payload against rules before restoring |
| `rollback.require_rules` | `false` | When `true`, rollback without explicit rules is denied |
| `pruning.retention_days` | `90` | Default age threshold for `moontrail:prune` when `--days` is not passed |
| `silent_failures` | `false` | `true`: observer exceptions swallowed; `false`: reported with sanitized diagnostics |
| `ui.warn_if_tailwind_missing` | `true` | Logs a warning if host Tailwind config is missing package `content` paths |
| `ui.hidden_fields` | `[password, ...]` | Fields hidden from diff globally (stripped before storage) |
| `ui.masked_fields` | `[password, ..., token]` | Protected fields omitted from storage and presentation |
| `isolated_log_names` | `[]` | `log_name` values excluded from general history, filter and KPI totals |
| `filter_options.cache.enabled` | `false` | Cache distinct-based filter options (`database_distinct` only) |
| `filter_options.cache.ttl` | `3600` | Cache TTL in seconds for filter options |
| `filter_options.cache.stale_ttl` | `86400` | Stale-while-revalidate window for filter options |
| `ui.stats_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 300 / 86400 | Trusted raw API KPI stats aggregate |
| `ui.count_cache.enabled` / `fresh_ttl` / `stale_ttl` | `true` / 60 / 21600 | Trusted raw API pagination COUNT |
| `ui.statement_timeout` | `30` | PostgreSQL statement_timeout for heavy uncached queries (0 = off) |
| `ui.searchable_filters` | `true` | Searchable filter selects (needs host SlimSelect bootstrap) |
| `ui.search_in_json` | `false` | Trusted raw API only; ignored in scoped UI |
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

The examples below are trusted server code or local Tinker only. User-facing output requires record authorization and safe presentation, not raw DTOs/ORM.

Guarded `versions`, `latestVersion` and inverse `versionable` support verified direct reads and bounded concrete eager loads (up to 40 fully hydrated parents per batch); latest is selected before filters. Correlated `withCount`, `whereHas`, `has` and equivalent existence operations cannot verify the incarnation and throw explicitly. Use a verified concrete subject's `versions()->count()` or `exists()` instead. Do not bypass proof through the raw builder or omit identity columns; see [identity boundaries](docs/security-record-boundary.md).

### Diff Viewer

```php
use MoonShine\MoonTrail\Diff\DiffComputer;

// From two attribute arrays
$changes = DiffComputer::compute(
    before: ['name' => 'Old', 'status' => 'draft'],
    after:  ['name' => 'New', 'status' => 'draft'],
    hiddenFields: ['password'],
);

// Trusted code only: $activity is a previously retrieved stock Activity,
// $post is the verified concrete subject. Adapt the Eloquent model to the contract.
$record = app(\MoonShine\MoonTrail\Support\ActivityRecordFactory::class)->fromModel($activity);
$changes = DiffComputer::fromActivity($record, $post);

// Render to HTML
$html = app(\MoonShine\MoonTrail\Contracts\DiffRendererContract::class)->render($changes);
```

Each `FieldChange` contains: `field`, `oldValue`, `newValue`, and `type` (`Added`, `Modified`, `Removed`, `Unchanged`).

### VersionManager

```php
use MoonShine\MoonTrail\Contracts\VersionManagerContract;

$manager = app(VersionManagerContract::class);

// $post is the persisted concrete model; normal events already created versions.
$v1 = $manager->getVersion($post, 1);
$v2 = $manager->getVersion($post, 2);
if ($v1 !== null && $v2 !== null) {
    $diff = $manager->diff($v1, $v2);
    $currentDiff = $manager->diffWithCurrent($v1, $post);
}
```

### RollbackService

`RollbackService::rollback()` and raw version relations are trusted internal APIs, not user-facing endpoints. For a custom headless UI use the [confirmed API](docs/security-record-boundary.md#v1b-confirmed-rollback-and-transaction-boundary) with an authorized version ID, subject, trusted server context and `RollbackRulesProvider`. Never accept client context/rules, or substitute a version number for confirmation. MoonShine and Livewire use the built-in confirmation flow.

---

## Events

`ModelRollingBack` is a synchronous veto inside the transaction. Built-in `ActivityLogged`, `VersionCreated`, `ModelRolledBack` notifications wait for the outermost successful commit and never fire for a rolled-back owned write. Model references in events are trusted host data; don't serialize them for untrusted clients. Notifications are not durable delivery across process crashes; use a host outbox if required.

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

CLI `--days` overrides configured retention only when supplied with a positive decimal integer (for example `--days=30`). Missing values, fractions, scientific notation, malformed text, integer overflow and cutoffs outside the portable calendar range 1000–9999 fail before any records are pruned. Omitting the option uses the configured retention. An explicitly supplied `--model` must be a nonempty stored morph type, not a missing or whitespace-only value; an invalid scope fails before any records are pruned. Omitting `--model` is intentionally unscoped. Custom activity models use their Eloquent bulk deletion behavior, including host soft deletes and global scopes. Unfiltered custom age pruning requires a physical `created_at`; a scoped `--model` additionally requires an exact physical `subject_type` and otherwise skips custom activity pruning without widening the scope.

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

Explicit trusted physical connection, actual guard, permitted types and per-record view are mandatory; discovery scope is separate. There is no automatic tenant isolation. Hidden/masked fields, Eloquent hidden and version exclusions are recursively omitted; old raw records, backups and external writes are not retroactively cleaned. Retain historical protection rules until separately reviewed. User-facing search is limited to approved metadata; shared raw API caches are bypassed for authorized UI. See the [security record boundary](docs/security-record-boundary.md).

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

6. **Failed to load diff**
   - Check the adapter, actual guard, view permission and exact connection. 404 deliberately treats missing and hidden records alike; middleware may return 403/redirect.
   - For an activity-linked version check its verified immutable association, not just activity_id. Legacy/unverified links are not reconstructed automatically. Isolated-log configuration disables version history.
   - On a new save verify the owned logger outcome and version in an isolated copy. Do not repair old links by guessing.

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
     no `ui_adapter` key; only a verified supported MoonShine installation activates
     `moonshine` automatically. Fresh or unsupported installs stay `headless`. Explicit unsupported selection fails closed. Set the key explicitly. See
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
     php artisan optimize:clear
     ```

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Additional Docs

- [CONTRIBUTING.md](https://github.com/tikhomirov/moontrail/blob/master/CONTRIBUTING.md)
- [ABOUT.md](ABOUT.md)

## License

MIT — see [LICENSE.md](LICENSE.md).
