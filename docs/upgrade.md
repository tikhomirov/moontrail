# Upgrade and recovery

These instructions apply to the stabilization candidate. Do not treat them as a production-readiness claim before the release acceptance evidence is published.

## Before any upgrade

- Freeze all application, queue, audit/version, external database and retention writers. Record the exact old package version, application code, Composer lock, configuration and installed/published migration filenames and checksums.
- Take a consistent backup of the complete database and migration state plus the matching application code/lock/configuration. Test restoration into an isolated copy before making changes. Never overwrite the only backup or use production records in a public test artifact.
- For a store already using the durable version ledger, capture the independently verified latest restore manifest (store UUID/epoch, ledger high-water/generation and permanent activity claim digest). A 1.3.2 store has no such ledger; do not fabricate one. Legacy snapshots and links are retained but are not automatically proved to belong to a current identity.
- Review exact Laravel/PHP/dependency requirements and the [security record boundary](security-record-boundary.md). Configure explicitly trusted legacy subject mappings only where the owner can attest the original stable morph type/class/table. Unverified or ambiguous histories remain quarantined. Authorization and rollback policy are not inferred from previous permissive configuration.

## Upgrade in a disposable copy first

Update MoonTrail and only unavoidable dependency changes with Composer. Keep the host's published migration files and configuration; do not overwrite, rename, delete or replay installed migration basenames. Review unrun migrations before execution. Select the intended logger before boot/migration. Run `php artisan migrate` on the isolated copy. For a late native backend or stock Spatie provisioning, use the [documented explicit preparation](../GUIDE.md#migrations), specifying the actual connection. The external Spatie table remains host-owned. Do not run maintenance or alter unrelated tables to force a successful migration.

Verify the expected schema, retained records and migration markers, monotonic version allocation, exact authorized reads, new sanitized activity/version writes and confirmation/rollback behavior. Restart application workers and repeat migrations to verify idempotence; verify caches and actual application health. Where isolated log names are configured, user-facing version history and rollback remain unavailable by design, even when individual activities have valid provenance. Never bypass these safeguards or manually force readiness after an interrupted verification.

## Recovery

If an upgrade fails, keep writers frozen. Investigate the exact failure; resume only where the package's frozen maintenance marker and preflight evidence still agree. If data changed or verification fails, restore a separately verified complete backup. A downgrade means restoring the matching old application code, Composer lock, configuration and **complete old database state** into an isolated environment, proving it works, then following the owner's deployment/restore procedure. Do not run destructive `migrate:rollback` to attempt downgrade. For a ledger-enabled candidate restore, verify the independently recorded latest manifest before restoring; a stale manifest must fail closed. The supported restore operation rotates the restore epoch, invalidating stale confirmation tokens. Permanent non-payload spent correlation receipts must not be deleted or rebuilt from guesses.

See the [guide](../GUIDE.md) and [security boundary](security-record-boundary.md) for precise limitations, legacy handling, backend setup and sensitive-field policy.

## Ledger recovery example (trusted maintenance only)

Use the exact original configured physical store identity (driver, database/catalog, host/port/socket, table prefix and schema); in an isolated recovery environment arrange equivalent identity without connecting to the live database. A different origin is rejected. Take a consistent whole-database backup with writers frozen, including ledger, readiness, confirmation receipts and spent activity claims. SQLite: VACUUM INTO to a new file; MySQL: consistent dump with `--single-transaction`; PostgreSQL: `pg_dump`. Keep application and migration state alongside the backup. Verify database contents independently: the manifest checks ledger and claims, not all application rows.

In a trusted maintenance process (for example Tinker under the application's correct configuration, never an HTTP endpoint), capture the **latest** manifest from the frozen source after the last write/retention. Store it separately in a protected owner-controlled backup location. Use a new unique filename for every checkpoint in an owner-only directory, and separately retain a verified reference to the latest file. Do not overwrite or purge old backups. The timestamped filename below is an illustrative unique placeholder; substitute the same exact independent latest filename when restoring.

```php
$store = new \MoonShine\MoonTrail\Versioning\VersionStore;
$connection = \Illuminate\Support\Facades\DB::connection('mysql'); // actual Laravel name
$manifest = $store->restoreManifest($connection);
$path = '/secure-backups/moontrail-manifest-20270101T001500Z.json';
$handle = fopen($path, 'x');
if ($handle === false) {
    throw new \RuntimeException('Manifest destination already exists or is unavailable.');
}
chmod($path, 0600);
try {
    $json = json_encode($manifest, JSON_THROW_ON_ERROR);
    if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
        throw new \RuntimeException('Manifest write failed.');
    }
} finally {
    fclose($handle);
}
```

Set a restrictive process umask before creating files; verify the independent file and backup are durable and protected, and retain the most recent manifest separately from older backups. Do not generate the comparison manifest from the restored database. Use the actual named connection, not necessarily mysql. A 1.3.2 database does not have this API/store.

On the separately restored, frozen recovery copy, with the matching package/configuration and matching physical origin, independently verify all backup data before rotation:

```php
$store = new \MoonShine\MoonTrail\Versioning\VersionStore;
$connection = \Illuminate\Support\Facades\DB::connection('mysql');
$latest = json_decode(file_get_contents('/secure-backups/moontrail-manifest-20270101T001500Z.json'), true, flags: JSON_THROW_ON_ERROR);
if ($store->restoreManifest($connection) !== $latest) {
    throw new \RuntimeException('Backup version manifest mismatch; writes must remain frozen.');
}
$epoch = $store->rotateRestoredEpoch($connection, $latest);
if ($epoch === $latest['epoch'] || $store->restoreManifest($connection)['epoch'] !== $epoch) {
    throw new \RuntimeException('Restore epoch not rotated.');
}
```

The method also compares the latest manifest under transaction/locking reads before rotating. On failure keep writers frozen; never force readiness or rewrite manifests. After successful rotation, verify expected row hashes/health, perform a synthetic new write in the isolated copy and test old confirmation rejection. Record the new independently verified latest manifest as part of the recovery checkpoint. Only then follow the owner's reviewed cutover/restart process. There is no separate Artisan restore command.

## Обновление и восстановление

1. Остановите все записи приложения, очередей, журнала, внешнего SQL и retention. Зафиксируйте версию пакета, исходники приложения, Composer lock, настройки, имена и контрольные суммы установленных/опубликованных миграций.
2. Создайте согласованный полный бэкап БД и состояния миграций вместе с кодом и настройками. SQLite — VACUUM INTO в новый файл; MySQL — согласованный dump с `--single-transaction`; PostgreSQL — `pg_dump`. Проверьте восстановление в изолированной копии. Не перезаписывайте единственный бэкап.
3. Проверьте совместимость в [руководстве](../GUIDE.ru.md#требования) и [границы безопасности](security-record-boundary.md). Настройте только подтверждённые владельцем legacy-сопоставления; неизвестные истории остаются в карантине.
4. Обновите пакет и необходимые зависимости через Composer. Не перезаписывайте, не переименовывайте и не запускайте повторно уже установленные миграции. Выберите логгер, проверьте ожидающие миграции, выполните обычный `php artisan migrate` в изолированной копии. Для позднего native или stock Spatie используйте [явную подготовку](../GUIDE.ru.md#миграции) на фактическом подключении; таблица Spatie принадлежит host-приложению.
5. Проверьте сохранность строк/хэшей, ledger, новые версии, авторизованные диффы и одноразовый rollback. Перезапустите тестовые воркеры и повторите migrate для проверки идемпотентности. При любом isolated log история версий/откат недоступны.
6. При ошибке сохраняйте freeze. Продолжайте только если доказано соответствие неизменённого состояния маркеру подготовки. Иначе восстановите проверенную копию. Downgrade — полное восстановление совместимого старого кода, lock, настроек и БД, а не destructive `migrate:rollback`.

### Восстановление ledger

Для БД с ledger (не 1.3.2) используйте полный [практический PHP-пример выше](#ledger-recovery-example-trusted-maintenance-only). Выполните его в доверенной локальной maintenance-сессии под правильной конфигурацией, без HTTP и с закрытыми внешними записями. На исходной замороженной БД сохраните **последний** `VersionStore::restoreManifest($connection)` после всех записей и очистки отдельно от бэкапа в защищённом файле. Для каждого checkpoint выбирайте новое уникальное имя файла, независимо храните проверенную ссылку на самый свежий manifest. Не перезаписывайте старые копии. В примере имя с отметкой времени условное; используйте точное имя актуального независимого файла и проверьте его сохранность. На восстановленной копии обеспечьте совпадение исходной физической идентичности хранилища без подключения к рабочей БД; несовпадающий origin отклоняется. Сверьте полный бэкап и сравните manifest из копии с ранее сохранённым независимым последним manifest (не формируйте эталон из старой копии). Вызовите:

```php
$store = new \MoonShine\MoonTrail\Versioning\VersionStore;
$connection = \Illuminate\Support\Facades\DB::connection('mysql');
$latest = json_decode(file_get_contents('/secure-backups/moontrail-manifest-20270101T001500Z.json'), true, flags: JSON_THROW_ON_ERROR);
if ($store->restoreManifest($connection) !== $latest) {
    throw new \RuntimeException('Backup version manifest mismatch; writes must remain frozen.');
}
$epoch = $store->rotateRestoredEpoch($connection, $latest);
if ($epoch === $latest['epoch'] || $store->restoreManifest($connection)['epoch'] !== $epoch) {
    throw new \RuntimeException('Restore epoch not rotated.');
}
```

Метод проверяет manifest под блокировкой и меняет epoch; прежние токены подтверждения становятся недействительны. Manifest не заменяет проверку всех строк БД. Не удаляйте постоянные spent receipts и не подменяйте manifest или readiness. При несовпадении оставьте записи выключенными. После успешной ротации проверьте health, тестовую запись в изоляции и отказ старого подтверждения; сохраните новый независимый последний manifest для следующего checkpoint. Только после проверки возобновляйте работу по согласованному регламенту владельца. Отдельной Artisan-команды восстановления нет.
