<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Crypt;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Contracts\RollbackContextProvider;
use MoonShine\MoonTrail\Contracts\RollbackRulesProvider;
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\SensitiveDataPolicy;
use Throwable;

/** Encrypted confirmation and transactional single-use receipt; raw strategy is never called from a user boundary. */
final readonly class ConfirmedRollback implements ConfirmedRollbackContract
{
    private const TTL = 300;

    public function issue(int $versionId, ?Model $subject = null, ?string $trustedContext = null): string
    {
        [$model, $target] = $this->authorizedTarget($versionId, $subject);
        $service = $this->service();
        $store = new VersionStore;
        $connection = $store->connection($model);

        if (! $connection->getSchemaBuilder()->hasTable('moontrail_rollback_consumptions')) {
            throw new RollbackConflictException('Rollback confirmation is unavailable.');
        }

        return $connection->transaction(function () use ($service, $store, $connection, $model, $target, $trustedContext): string {
            $service->reserveWriter($connection);
            $fresh = $service->lockedSubject($model);
            $identity = VersionIdentity::for($fresh);
            $ledger = $store->lockLedger($connection, $identity, true, claimAnchor: false);
            $version = $store->lockedQuery($connection, $identity, $ledger)->whereKey($target->id)->lockForUpdate()->first();

            if (! $version instanceof ModelVersion) {
                throw new RollbackConflictException('Rollback confirmation is unavailable.');
            }
            $state = $this->state($fresh, $version, $ledger, $trustedContext);

            return Crypt::encryptString(json_encode(['nonce' => bin2hex(random_bytes(32)), 'expires' => now()->getTimestamp() + self::TTL, 'state' => $state], JSON_THROW_ON_ERROR));
        });
    }

    public function confirm(int $versionId, string $confirmation, ?Model $subject = null, ?string $trustedContext = null): Model
    {
        [$model, $target] = $this->authorizedTarget($versionId, $subject);
        $service = $this->service();
        $token = $this->token($confirmation);

        return $service->confirmed($model, $target->version, function (Model $fresh, ModelVersion $version, array $ledger, RollbackConfirmationPhase $phase) use ($versionId, $trustedContext, $token): ?array {
            if ($version->id !== $versionId || $token['expires'] <= now()->getTimestamp() || ! hash_equals($token['state'], $this->state($fresh, $version, $ledger, $trustedContext))) {
                throw new RollbackConflictException('Rollback confirmation is unavailable.');
            }
            $connection = $fresh->getConnection();

            if ($phase !== RollbackConfirmationPhase::Consume) {
                if ($connection->table('moontrail_rollback_consumptions')->where('nonce_digest', hash('sha256', $token['nonce']))->exists()) {
                    throw new RollbackConflictException('Rollback confirmation is unavailable.');
                }

                return $phase === RollbackConfirmationPhase::ResolveRules && app()->bound(RollbackRulesProvider::class)
                    ? app(RollbackRulesProvider::class)->rules($fresh)
                    : null;
            }
            $inserted = $connection->table('moontrail_rollback_consumptions')->insertOrIgnore(['nonce_digest' => hash('sha256', $token['nonce']), 'expires_at' => $token['expires']]);

            if ($inserted !== 1) {
                throw new RollbackConflictException('Rollback confirmation is unavailable.');
            }

            return null;
        });
    }

    /** @return array{Model,ModelVersion} */
    private function authorizedTarget(int $id, ?Model $subject): array
    {
        $records = app(RecordAuthorizationResolver::class);
        $version = $records->version($id, $subject);
        $model = $records->subject($version->versionable_type, $version->versionable_id, current: true);
        app(RollbackAuthorizationResolver::class)->authorize($model);
        $records->assertRollbackProvenance($version, $model);

        return [$model, $version];
    }

    private function service(): RollbackService
    {
        $service = app(RollbackStrategyContract::class);

        if (! $service instanceof RollbackService || ! app(VersionManagerContract::class) instanceof VersionManager) {
            throw new RollbackConflictException('Confirmed rollback capability is unavailable.');
        }

        return $service;
    }

    /** @param array{digest:string,generation:string,high_water:int} $ledger */
    private function state(Model $model, ModelVersion $version, array $ledger, ?string $trustedContext): string
    {
        $records = app(RecordAuthorizationResolver::class);
        $records->assertVersionHistoryAvailable();
        $records->assertConnection($model);
        $authorized = $records->subject($model->getMorphClass(), $model->getKey(), current: true);

        if (VersionIdentity::for($authorized) != VersionIdentity::for($model) || $authorized->getRawOriginal() !== $model->getRawOriginal()) {
            throw new AuthorizationException('Rollback is denied.');
        }
        app(RollbackAuthorizationResolver::class)->authorize($authorized);
        $records->assertRollbackProvenance($version, $authorized);

        try {
            SensitiveDataPolicy::for($authorized, version: true);
        } catch (Throwable) {
            $this->deny();
        }
        $auth = app(MoonTrailAuthResolver::class);
        $actor = $auth->resolveUser();
        $guard = $auth->guardName();
        $key = config('app.key');

        if (! $actor instanceof Model || $actor->getKey() === null || $guard === null || ! is_string($key) || $key === '') {
            throw new AuthorizationException('Rollback is denied.');
        }
        // Web callers bind the actual server session; a headless integration must supply its trusted authenticated context.
        $adapter = config('moontrail.ui_adapter');
        $session = $trustedContext;

        if ($adapter !== 'headless') {
            $sessionStore = app(SessionManager::class)->driver();
            $session = $sessionStore instanceof Session && $sessionStore->isStarted() ? $sessionStore->getId() : null;
        }

        if (! is_string($session) || $session === '') {
            throw new AuthorizationException('Rollback is denied.');
        }
        $context = app()->bound(RollbackContextProvider::class) ? app(RollbackContextProvider::class)->context($actor, $authorized) : null;

        if ($context === '') {
            throw new AuthorizationException('Rollback is denied.');
        }
        $connection = $model->getConnection();
        $marker = $connection->table('moontrail_version_store')->where('id', 1)->sharedLock()->first();

        if ($marker === null || ! is_string($marker->epoch)) {
            throw new RollbackConflictException('Rollback confirmation is unavailable.');
        }
        $rawModel = $model->getRawOriginal();
        $rawVersion = $version->getRawOriginal();
        ksort($rawModel);
        ksort($rawVersion);

        return hash_hmac('sha256', serialize([$adapter, $guard, $actor::class, VersionIdentity::modelKey($actor), VersionStore::origin($actor->getConnection()), $actor->getConnection()->getName(), $session, $context, $trustedContext, $marker->store_uuid, $marker->epoch, VersionStore::origin($connection), $ledger, VersionIdentity::for($model), $rawModel, $rawVersion]), $key);
    }

    private function deny(): never
    {
        throw new AuthorizationException('Rollback is denied.');
    }

    /** @return array{nonce:string,expires:int,state:string} */
    private function token(string $confirmation): array
    {
        try {
            if (mb_strlen($confirmation) > 4096 || $confirmation === '') {
                throw new RollbackConflictException('Rollback confirmation is unavailable.');
            }
            $value = json_decode(Crypt::decryptString($confirmation), true, 8, JSON_THROW_ON_ERROR);

            if (is_array($value) && isset($value['nonce'], $value['expires'], $value['state']) && is_string($value['nonce']) && preg_match('/^[a-f0-9]{64}$/D', $value['nonce']) === 1 && is_int($value['expires']) && is_string($value['state']) && preg_match('/^[a-f0-9]{64}$/D', $value['state']) === 1) {
                return ['nonce' => $value['nonce'], 'expires' => $value['expires'], 'state' => $value['state']];
            }
        } catch (Throwable) {
            // No parsing or key details cross the user boundary.
        }

        throw new RollbackConflictException('Rollback confirmation is unavailable.');
    }
}
