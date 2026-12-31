## MoonTrail

Use the moontrail-integration skill when adding Eloquent history, activity logs or rollback. Check the installed version and existing observers first.

- Run `php artisan migrate:status` to inspect the schema. MoonTrail loads migrations automatically.
- Default to headless. Add `MoonShine\MoonTrail\Traits\HasMoonTrailVersioning` for snapshots. To also log activity, implement `public function shouldMoonTrailLogActivity(): bool { return true; }` only if no other observer logs the same events.
- Keep secrets out of both stored snapshots and activity properties. Never assume automatic tenant isolation. Require trusted isolated connection, actual guard, per-record view, separate rollback permission and a scoped discovery provider. Use the confirmed rollback contract in user-facing integrations; raw version/rollback APIs are trusted-only. Version history/rollback is unavailable when any isolated log is configured.
