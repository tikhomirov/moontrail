<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Enums\ActivityEvent;
use MoonShine\MoonTrail\Events\ModelRolledBack;
use MoonShine\MoonTrail\Events\ModelRollingBack;
use MoonShine\MoonTrail\Exceptions\ModelVersionNotFoundException;
use MoonShine\MoonTrail\Exceptions\NoChangesToRollbackException;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Exceptions\RollbackDeniedException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Support\CommittedEvent;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\RollbackPayloadBuilder;
use Throwable;

final readonly class RollbackService implements RollbackStrategyContract
{
    public function __construct(
        private VersionManagerContract $versionManager,
        private MoonTrailLogger $logger,
    ) {}

    /** Trusted host API; not a user-facing permission or confirmation boundary. */
    public function rollback(Model $model, int $targetVersion, ?array $rules = null, ?int $expectedCurrentVersion = null): Model
    {
        return $this->execute($model, $targetVersion, $rules, $expectedCurrentVersion);
    }

    /**
     * Internal confirmed capability. The verifier runs on freshly locked state both before and after the trusted veto.
     *
     * @param Closure(Model, ModelVersion, array{digest:string,generation:string,high_water:int}, RollbackConfirmationPhase): (array<string,mixed>|null) $verify
     */
    public function confirmed(Model $model, int $targetVersion, Closure $verify): Model
    {
        if (! $this->versionManager instanceof VersionManager) {
            throw new RollbackConflictException('Confirmed rollback capability is unavailable.');
        }

        return $this->execute($model, $targetVersion, null, null, $verify);
    }

    public function reserveWriter(Connection $connection): void
    {
        if ($connection->getDriverName() === 'sqlite') {
            $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
        }
    }

    public function lockedSubject(Model $model): Model
    {
        $query = $model->newQuery()->withoutEagerLoads();

        if ($this->usesSoftDeletes($model)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }
        $fresh = $query->whereKey($model->getKey())->lockForUpdate()->firstOrFail();

        if (VersionIdentity::for($fresh) != VersionIdentity::for($model)) {
            throw new RollbackConflictException('The model changed after confirmation. Reload its history.');
        }

        return $fresh;
    }

    /**
     * @param array<string,mixed>|null $rules
     * @param (Closure(Model, ModelVersion, array{digest:string,generation:string,high_water:int}, RollbackConfirmationPhase): (array<string,mixed>|null))|null $verify
     */
    private function execute(Model $model, int $targetVersion, ?array $rules, ?int $expectedCurrentVersion, ?Closure $verify = null): Model
    {
        $store = new VersionStore;

        try {
            $connection = $store->connection($model);
            $result = $connection->transaction(function () use ($store, $connection, $model, $targetVersion, $rules, $expectedCurrentVersion, $verify): array {
                $this->reserveWriter($connection);
                $fresh = $this->lockedSubject($model);
                $identity = VersionIdentity::for($fresh);
                $ledger = $store->lockLedger($connection, $identity, true);
                $query = $store->lockedQuery($connection, $identity, $ledger);
                $version = (clone $query)->where('version', $targetVersion)->lockForUpdate()->first();

                if (! $version instanceof ModelVersion) {
                    throw new ModelVersionNotFoundException('The version is unavailable.');
                }

                if ($expectedCurrentVersion !== null && ($ledger['high_water'] !== $expectedCurrentVersion || $fresh->getRawOriginal() !== $model->getRawOriginal())) {
                    throw new RollbackConflictException('The model changed after confirmation. Reload its history.');
                }
                $verify?->__invoke($fresh, $version, $ledger, RollbackConfirmationPhase::BeforeVeto);
                $before = $fresh->getRawOriginal();
                $targetBefore = $version->getRawOriginal();

                $this->assertNotVetoed(new ModelRollingBack($fresh, $targetVersion, $version));

                // A trusted veto listener may run SQL, change permission or mutate the supplied models.
                // Reread the actual locked records; never restore a modified target or stale source.
                $fresh = $this->lockedSubject($model);
                $currentLedger = $store->lockLedger($connection, $identity, true);
                $version = $store->lockedQuery($connection, $identity, $currentLedger)->where('version', $targetVersion)->lockForUpdate()->first();

                if (! $version instanceof ModelVersion || (($verify instanceof Closure || $expectedCurrentVersion !== null) && $fresh->getRawOriginal() !== $before) || $version->getRawOriginal() !== $targetBefore || $currentLedger !== $ledger) {
                    throw new RollbackConflictException('The model changed after confirmation. Reload its history.');
                }

                if ($verify instanceof Closure) {
                    $rules = $verify($fresh, $version, $ledger, RollbackConfirmationPhase::ResolveRules);
                }
                $payload = (new RollbackPayloadBuilder)->build($fresh, $version->snapshot);

                if ($payload === []) {
                    throw new NoChangesToRollbackException('No safe changes to restore.');
                }
                $this->validate($payload, $rules);

                if ($verify instanceof Closure) {
                    // Rule providers and validators are trusted but may have changed persisted state or permission.
                    // Consume only after all such callbacks, while the same subject/ledger/target locks remain held.
                    $fresh = $this->lockedSubject($model);
                    $currentLedger = $store->lockLedger($connection, $identity, true);
                    $version = $store->lockedQuery($connection, $identity, $currentLedger)->where('version', $targetVersion)->lockForUpdate()->first();

                    if (! $version instanceof ModelVersion || $fresh->getRawOriginal() !== $before || $version->getRawOriginal() !== $targetBefore || $currentLedger !== $ledger) {
                        throw new RollbackConflictException('The model changed after confirmation. Reload its history.');
                    }
                    $verify($fresh, $version, $ledger, RollbackConfirmationPhase::Consume);
                }
                $rollbackVersion = MoonTrailObserver::withoutTrackingFor($fresh, function () use ($fresh, $payload, $targetVersion, $connection): ModelVersion {
                    $fresh->fill($payload);
                    $restoring = $this->usesSoftDeletes($fresh) && method_exists($fresh, 'trashed') && $fresh->trashed() && method_exists($fresh, 'restore');

                    if (! ($restoring && method_exists($fresh, 'restore') ? $fresh->restore() : $fresh->save())) {
                        throw new RollbackCancelledException('Saving the restored model was cancelled.');
                    }

                    if ($this->versionManager instanceof VersionManager) {
                        $rollbackVersion = $this->versionManager->createRollbackVersion($fresh, $targetVersion);
                    } else {
                        $rollbackVersion = $this->versionManager->createVersion($fresh, ActivityEvent::RolledBack->value);

                        if ($rollbackVersion->getConnection() !== $connection || ! $rollbackVersion->forceFill(['is_rollback' => true, 'rollback_to_version' => $targetVersion])->save()) {
                            throw new RollbackCancelledException('Rollback version was cancelled.');
                        }
                    }

                    return $rollbackVersion;
                });
                CommittedEvent::dispatch($connection, new ModelRolledBack($fresh, $ledger['high_water'], $targetVersion, $rollbackVersion));

                return [$fresh, $rollbackVersion];
            });
        } catch (AuthorizationException|RollbackDeniedException) {
            $this->deny();
        } catch (ValidationException|ModelVersionNotFoundException|RollbackCancelledException|NoChangesToRollbackException|RollbackConflictException $e) {
            $this->logger->warning('rollback_failed', $this->logger->withException($e));

            throw match (true) {
                $e instanceof ValidationException           => ValidationException::withMessages(['rollback' => (string) __('moontrail::ui.rollback_error_validation')]),
                $e instanceof NoChangesToRollbackException  => new NoChangesToRollbackException('No safe changes to restore.'),
                $e instanceof RollbackCancelledException    => new RollbackCancelledException('Rollback was cancelled.'),
                $e instanceof ModelVersionNotFoundException => new ModelVersionNotFoundException('The version is unavailable.'),
                default                                     => RollbackConflictClassifier::classify($e),
            };
        } catch (Throwable $e) {
            $this->logger->error('rollback_conflict', $this->logger->withException($e));

            throw RollbackConflictClassifier::classify($e);
        }

        return $result[0];
    }

    private function deny(): never
    {
        throw new AuthorizationException('Rollback is denied.');
    }

    /** All synchronous veto listeners run until one explicitly returns false. */
    private function assertNotVetoed(ModelRollingBack $event): void
    {
        foreach (Event::getListeners(ModelRollingBack::class) as $listener) {
            if ($listener(ModelRollingBack::class, [$event]) === false) {
                throw new RollbackCancelledException('Rollback was cancelled.');
            }
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $rules
     */
    private function validate(array $payload, ?array $rules): void
    {
        $mode = MoonTrailConfig::rollbackValidation();

        if ($mode === 'required' && ($rules === null || $rules === [])) {
            throw ValidationException::withMessages(['rollback' => (string) __('moontrail::ui.rollback_error_validation')]);
        }

        if ($mode !== 'none' && $rules !== null && $rules !== []) {
            Validator::make($payload, $rules)->validate();
        }
    }

    private function usesSoftDeletes(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model::class), true);
    }
}
