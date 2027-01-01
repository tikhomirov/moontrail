<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ProvenanceActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Enums\ActivityEvent;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\NullActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\AuditPayloadSanitizer;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\ObserverRegistrar;
use MoonShine\MoonTrail\Support\RestoreEvent;
use MoonShine\MoonTrail\Support\SensitiveDataPolicy;
use MoonShine\MoonTrail\Support\SpatieTraitLifecycle;
use MoonShine\MoonTrail\Support\TrackingSuppression;
use MoonShine\MoonTrail\Versioning\VersionManager;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;
use Spatie\Activitylog\Traits\LogsActivity;
use stdClass;
use Throwable;

use function class_uses_recursive;
use function in_array;
use function method_exists;

final readonly class MoonTrailObserver
{
    public function __construct(
        private VersionManagerContract $versionManager,
        private ActivityLoggerContract $activityLogger,
        private MoonTrailLogger $logger,
        private MoonTrailAuthResolver $authResolver = new MoonTrailAuthResolver,
    ) {}

    public static function suspend(): void
    {
        TrackingSuppression::state()->global = true;
    }

    public static function resume(): void
    {
        TrackingSuppression::state()->global = false;
    }

    public static function isSuspended(): bool
    {
        $state = TrackingSuppression::state();

        return $state->global || $state->subjects !== [];
    }

    /**
     * Run a callback with observer suspended, restoring previous state in finally block.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withoutTracking(callable $callback): mixed
    {
        $state = TrackingSuppression::state();
        $previous = $state->global;
        $state->global = true;

        try {
            return $callback();
        } finally {
            $state->global = $previous;
        }
    }

    /**
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withoutTrackingFor(Model $model, callable $callback): mixed
    {
        return TrackingSuppression::forModel($model, $callback);
    }

    public function created(Model $model): void
    {
        if (ObserverRegistrar::isInternal($model) || TrackingSuppression::suppresses($model)) {
            return;
        }

        $this->handle($model, ActivityEvent::Created, [], $model->getAttributes());
    }

    public function updated(Model $model): void
    {
        if (ObserverRegistrar::isInternal($model) || TrackingSuppression::suppresses($model) || RestoreEvent::internalUpdate($model)) {
            return;
        }

        /** @var array<string, mixed> $original */
        $original = $model->getRawOriginal();

        $this->handle($model, ActivityEvent::Updated, $original, $model->getAttributes());
    }

    public function deleted(Model $model): void
    {
        if (ObserverRegistrar::isInternal($model) || TrackingSuppression::suppresses($model)) {
            return;
        }

        /** @var array<string, mixed> $original */
        $original = $model->getRawOriginal();

        $this->handle($model, ActivityEvent::Deleted, $original, []);
    }

    public function restored(Model $model): void
    {
        if (ObserverRegistrar::isInternal($model) || TrackingSuppression::suppresses($model)) {
            return;
        }

        $this->handle($model, ActivityEvent::Restored, [], $model->getAttributes());
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $attributes
     */
    private function handle(Model $model, ActivityEvent $event, array $old, array $attributes): void
    {
        try {
            // Capture ownership from this dispatch before hydration can reattach flushed trait listeners.
            $ownsActivity = $this->shouldLogActivity($model, $event);

            if ($this->canVersion($model) && $this->versionManager instanceof VersionManager && $ownsActivity
                && MoonTrailConfig::autoTrackWriteActivity() && $this->ownedLogger()
                && $this->activityLogger instanceof ProvenanceActivityLoggerContract && $this->activityLogger->connection() === $model->getConnection()) {
                // The business model may already have committed; the package-owned activity and version/ledger are one unit.
                $connection = (new VersionStore)->connection($model);
                $connection->transaction(function () use ($model, $event, $old, $attributes, $connection, $ownsActivity): void {
                    if ($connection->getDriverName() === 'sqlite') {
                        $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
                    }
                    $before = $this->lockedCapture($model, $event);
                    // A logger failure rolls back only its savepoint; persist an explicit failed outcome, never guess a link.
                    $activity = $this->logActivity($model, $event, $old, $attributes, $ownsActivity, true);

                    if ($this->lockedCapture($model, $event) !== $before) {
                        throw new RuntimeException('Observed subject changed during activity persistence.');
                    }
                    $this->versionManager->recordObservedVersion($model, $event->value, $activity);
                });

                return;
            }
            $activity = $this->logActivity($model, $event, $old, $attributes, $ownsActivity);

            if ($this->canVersion($model)) {
                if ($this->versionManager instanceof VersionManager) {
                    $this->versionManager->recordObservedVersion($model, $event->value, $activity);
                } else {
                    $this->versionManager->createVersion($model, $event->value, $activity->activityId);
                }
            }
        } catch (Throwable $e) {
            $this->handleException($e, 'version_create_failed', $model, $event);
        }
    }

    /** @return array<string,mixed>|null */
    private function lockedCapture(Model $model, ActivityEvent $event): ?array
    {
        $fresh = $model->newQueryWithoutScopes()->withoutEagerLoads()->whereKey($model->getKey())->lockForUpdate()->first();

        if ($event === ActivityEvent::Deleted && ! $model->exists) {
            if ($fresh instanceof Model) {
                throw new RuntimeException('Observed subject incarnation changed.');
            }

            return null;
        }

        if (! $fresh instanceof Model) {
            throw new RuntimeException('Observed subject is unavailable.');
        }
        $persisted = $fresh->getRawOriginal();
        $policy = SensitiveDataPolicy::for($model);

        foreach ($model->getAttributes() as $key => $value) {
            $current = $persisted[$key] ?? null;

            if (! array_key_exists($key, $persisted) || ! $this->sameCapturedValue($policy, $key, $value, $current, $model->getCasts()[$key] ?? null)) {
                throw new RuntimeException('Observed subject changed before activity persistence.');
            }
        }

        return $persisted;
    }

    private function sameCapturedValue(SensitiveDataPolicy $policy, string $key, mixed $captured, mixed $persisted, ?string $cast): bool
    {
        if ($captured === $persisted) {
            return true;
        }

        // MySQL JSON and PostgreSQL JSONB may reorder object keys or whitespace on storage.
        // Only declared JSON casts can be compared semantically; preserve ordered arrays and scalar types.
        if ($policy->jsonCast($key)) {
            $left = $policy->normalize($key, $captured);
            $right = $policy->normalize($key, $persisted);

            return $left['ok'] && $right['ok'] && serialize($this->canonicalJson($left['value'])) === serialize($this->canonicalJson($right['value']));
        }

        // PDO returns DECIMAL as a padded numeric string on server databases.
        // Compare exact numeric values without cast rounding (which could hide a stale change).
        $type = $cast === null ? null : explode(':', $cast, 2)[0];

        if ($type === 'decimal') {
            $left = $this->numericText($captured);
            $right = $this->numericText($persisted);

            return $left !== null && $right !== null && BigDecimal::of($left)->isEqualTo(BigDecimal::of($right));
        }

        // Floating-point storage may return a native double or its textual representation.
        // Only declared floating casts with a native float operand permit binary equivalence.
        if (in_array($type, ['float', 'double', 'real'], true) && (is_float($captured) || is_float($persisted))) {
            $left = $this->numericText($captured);
            $right = $this->numericText($persisted);

            return $left !== null && $right !== null && is_finite((float) $left) && is_finite((float) $right) && (float) $left === (float) $right;
        }

        if (in_array($type, ['bool', 'boolean'], true)) {
            $left = $this->storageBoolean($captured);
            $right = $this->storageBoolean($persisted);

            return $left !== null && $left === $right;
        }

        if (is_bool($captured)) {
            $captured = (int) $captured;
        }

        return (is_int($captured) || is_string($captured)) && (is_int($persisted) || is_string($persisted)) && (string) $captured === (string) $persisted;
    }

    private function numericText(mixed $value): ?string
    {
        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }
            $text = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

            // Do not accept host serialize_precision settings that round an audit value.
            return (float) $text === $value ? $text : null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        // Bound textual exponents before arbitrary-precision normalization.
        return is_string($value) && mb_strlen($value) <= 128 && preg_match('/^[+-]?\d+(?:\.\d+)?(?:[eE][+-]?\d{1,3})?$/D', $value) === 1 ? $value : null;
    }

    private function storageBoolean(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1', 't'  => true,
            false, 0, '0', 'f' => false,
            default            => null,
        };
    }

    private function canonicalJson(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);

            return (object) array_map($this->canonicalJson(...), $properties);
        }

        return is_array($value) ? array_map($this->canonicalJson(...), $value) : $value;
    }

    private function ownedLogger(): bool
    {
        return $this->activityLogger instanceof DatabaseActivityLogger || $this->activityLogger instanceof SpatieActivityLogger;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $attributes
     */
    private function logActivity(Model $model, ActivityEvent $event, array $old, array $attributes, bool $ownsActivity, bool $savepoint = false): ActivityWriteResult
    {
        if (! $ownsActivity) {
            return ActivityWriteResult::unverified(in_array(LogsActivity::class, class_uses_recursive($model), true) ? ActivityWriteStatus::ExternalUnverified : ActivityWriteStatus::NotRequested);
        }

        if (! MoonTrailConfig::autoTrackWriteActivity() || $this->activityLogger instanceof NullActivityLogger) {
            return ActivityWriteResult::unverified(ActivityWriteStatus::Disabled);
        }

        try {
            $write = function () use ($model, $event, $old, $attributes): ActivityWriteResult {
                $sanitizer = app(AuditPayloadSanitizer::class);
                $properties = $sanitizer->properties(['old' => $old, 'attributes' => $attributes], $model);
                $data = $properties + ['description' => $sanitizer->description($event->value), 'causer' => $this->resolveCauser()];

                if ($this->ownedLogger() && $this->activityLogger instanceof ProvenanceActivityLoggerContract) {
                    return $this->activityLogger->write($model, $event->value, $data);
                }
                $id = $this->activityLogger->log($model, $event->value, $data);

                return ActivityWriteResult::unverified(ActivityWriteStatus::ExternalUnverified, $id);
            };

            return $savepoint ? $model->getConnection()->transaction($write) : $write();
        } catch (Throwable $e) {
            $this->handleException($e, 'activity_log_write_failed', $model, $event);

            return ActivityWriteResult::unverified(ActivityWriteStatus::Failed);
        }
    }

    /**
     * Whether the observer should create its own activity log entry.
     * Models that already use Spatie's LogsActivity trait log activity
     * on their own — the observer must not double-log for them.
     */
    private function shouldLogActivity(Model $model, ActivityEvent $event): bool
    {
        $traits = class_uses_recursive($model);
        $independent = in_array(LogsActivity::class, $traits, true);
        $packageActivity = in_array(Traits\HasMoonTrailActivity::class, $traits, true);

        // External Spatie trait owns its own write. Package trait writes are intercepted
        // outside Spatie mode; the selected native/none/custom observer owns that path.
        if ($independent && ! $packageActivity) {
            return false;
        }

        if ($independent && ActivityRuntime::current()->resolvedDriver === 'spatie') {
            if (! method_exists($model, 'moonTrailRecordsSpatieEvent') || ! $model->moonTrailRecordsSpatieEvent($event->value)
                || SpatieTraitLifecycle::hasListener($model, $event->value)) {
                return false;
            }
            // An existing instance may outlive explicit flushEventListeners. No independent
            // callback remains for this configured event, so the observer is the sole writer.
        }

        if (method_exists($model, 'shouldMoonTrailLogActivity')) {
            return (bool) $model->shouldMoonTrailLogActivity();
        }

        return ! in_array(Traits\HasMoonTrailVersioning::class, $traits, true) || $packageActivity;
    }

    /**
     * Whether version snapshots can be created for this model.
     * Requires the model to have a versions() relation (provided by HasMoonTrail).
     */
    private function canVersion(Model $model): bool
    {
        return MoonTrailConfig::versioningEnabled()
            && method_exists($model, 'versions');
    }

    /**
     * Try to resolve the currently authenticated user as activity causer.
     */
    private function resolveCauser(): ?Model
    {
        return $this->authResolver->resolveUser();
    }

    private function handleException(Throwable $exception, string $operation, Model $model, ActivityEvent $event): void
    {
        $this->logger->error($operation, $this->logger->withException($exception, [
            'subject_type' => $model->getMorphClass(),
            'subject_id'   => $model->getKey(),
            'event'        => $event->value,
        ]));

        // Original exception may carry protected values or SQL bindings. Only the safe diagnostic above is emitted.
    }
}
