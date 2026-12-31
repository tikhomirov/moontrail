---
name: moontrail-integration
description: Integrate or review MoonTrail in an existing Laravel application when adding Eloquent version history, audit logging, diffs or rollback with optional MoonShine or Livewire.
---

# Integrate MoonTrail into a Laravel application

Work in the host application. Follow its AGENTS.md, test conventions, Dandy-style concise code and deployment process. Change application files only. Treat vendor files as read-only.

## Inspect before editing

1. Read composer.json, composer.lock, config/moontrail.php if present, the installed package config and relevant migrations. Check PHP, Laravel, MoonShine, Livewire and Spatie versions. Read configuration keys without printing secrets.
2. Identify the requested models and how writes happen. Inspect primary key types against the migrations, connections, tenant scopes, soft deletes, casts, hidden attributes, fillable fields, policies and existing observers. Query builder bulk updates bypass model events.
3. Identify who can read history and who can restore it. If scope is unclear, ask which models to track. Keep access closed until the authorization boundary is defined. Never enable tracking globally by scanning model directories.

## Choose the smallest integration

- If absent, run `composer require tikhomirov/moontrail` using the host's runtime. Review the dependency diff. Reuse existing config. To customize missing config, run `php artisan vendor:publish --tag=moontrail-config` once. Never force overwrite. Review `php artisan migrate:status` and pending changes before migrating a local test database. Leave production migrations for the deployment process.
- Default to headless. The auto logger selects Spatie when installed and the native database otherwise. Verify the selected table exists and is prepared: for stock Spatie use its host-owned migrations, then moontrail:prepare-activity --logger=spatie --database=<actual-connection> in a frozen backed-up maintenance window. Set MOONTRAIL_LOGGER=database in the host's configuration if native logging is required. Check cached config. Preserve existing custom bindings.
- For snapshots add the following trait inside the selected model. Include the method only when activity rows are also requested and existing Spatie or custom observers do not already write them.

```php
use \MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;

public function shouldMoonTrailLogActivity(): bool
{
    return true;
}
```

- Avoid duplicate registration in auto_track_models. The HasMoonTrail convenience trait requires Spatie. Review sensitive fields separately for snapshots, activity payloads and rendered diffs. Check the host model's hidden fields and moontrail.ui.hidden_fields and moontrail.sensitive_hide settings. Protected fields are recursively omitted; keep historical rules for legacy read protection, not retroactive deletion.
- For an existing MoonShine panel select ui_adapter=moonshine and follow the installed WithMoonTrailTab trait and resource conventions. For Livewire 3 select livewire and mount components only inside authorized views. Attest a truly physically isolated connection; configure the actual guard, trusted types, per-record view/archive and separate rollback permissions. Global lists require ActivityScopeProvider. No automatic multi-tenant guarantee; leave shared or unknown origin denied. MoonShine ^4.18.2 or ^5.0 only (5 requires PHP 8.4); Laravel 11 EOL legacy only. Never expose raw relation/DTO reads. Skip optional dependencies unless the requested UI requires them.
- For restores, authorize the specific model first. Use ConfirmedRollbackContract issue/confirm for the same authorized target with trusted server session/context; bind RollbackRulesProvider with server validation rules. Never treat a raw RollbackService call as a user-facing endpoint. Any isolated log configuration disables version history and rollback. Validate allowed fields; protected current values must remain intact. On conflict, refresh the preview and request confirmation again. Never retry with a silently updated version.

## Verify and report

Run focused application tests on an isolated database. Create and update a fixture through Eloquent. Assert two snapshots, correct changed values, expected activity count and absence of sensitive values in both stores. Exercise denied access and cross-tenant access where applicable. If rollback is enabled test a permitted restore, stale confirmation and rejection. Check view caching and routes for the selected UI.

Report changed files, tracked models, logger, UI, permissions, tests run and pending deployment steps. Distinguish unverified assumptions from observed results.
