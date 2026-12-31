## MoonTrail

Use the moontrail-integration skill when adding Eloquent history, activity logs or rollback. Check the installed version and existing observers first.

- Run `php artisan migrate:status` to inspect the schema. MoonTrail loads migrations automatically.
- Default to headless. Add `MoonShine\MoonTrail\Traits\HasMoonTrailVersioning` for snapshots. To also log activity, implement `public function shouldMoonTrailLogActivity(): bool { return true; }` only if no other observer logs the same events.
- Keep secrets out of both stored snapshots and activity properties. Authorize reads and restores separately, including tenant scope. Pass the version seen at confirmation as `expectedCurrentVersion` to the built-in RollbackService.
