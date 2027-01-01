<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Console\Commands;

use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;
use MoonShine\MoonTrail\Support\ActivityModelResolver;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\ExactReadPredicate;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

final class PruneMoonTrailCommand extends Command
{
    protected $signature = 'moontrail:prune
                            {--days= : Remove records older than this many days}
                            {--model= : Only prune versions for a specific model class}
                            {--versions-only : Only prune model_versions, keep activity_log}
                            {--activity-only : Only prune activity_log, keep model_versions}';

    protected $description = 'Prune old activity log records and model versions';

    public function __construct(
        private readonly ActivityModelResolver $activityModelResolver,
        private readonly MoonTrailLogger $logger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $days = $this->resolveDays();
        $modelScope = $this->resolveModelScope();
        $versionsOnly = (bool) $this->option('versions-only');
        $activityOnly = (bool) $this->option('activity-only');
        $this->validateFlags($versionsOnly, $activityOnly);

        $cutoff = $this->resolveCutoff($days);
        $versionsDeleted = 0;
        $activitiesDeleted = 0;

        if (! $activityOnly) {
            $versionsDeleted = $this->pruneModelVersions($cutoff, $modelScope);
        }

        if (! $versionsOnly) {
            $activitiesDeleted = $this->pruneActivityLog($cutoff, $modelScope);
        }

        $this->logger->info('prune_summary', [
            'days'                 => $days,
            'cutoff'               => $cutoff->format(DateTimeInterface::ATOM),
            'model_scope'          => $modelScope,
            'versions_only'        => $versionsOnly,
            'activity_only'        => $activityOnly,
            'model_versions_count' => $versionsDeleted,
            'activity_count'       => $activitiesDeleted,
        ]);

        return self::SUCCESS;
    }

    private function pruneModelVersions(DateTimeInterface $cutoff, ?string $modelClass): int
    {
        $count = (new VersionStore)->pruneBefore($cutoff, $modelClass);
        $this->components->info("Pruned {$count} model version(s) older than {$cutoff->format('Y-m-d')}.");

        return $count;
    }

    private function pruneActivityLog(DateTimeInterface $cutoff, ?string $modelClass): int
    {
        if (ActivityRuntime::current()->resolvedDriver === 'none') {
            return 0;
        }
        $activityModel = $this->activityModelResolver->resolveModelClass();
        /** @var class-string<Model> $activityModel */
        $query = $activityModel::query()->where('created_at', '<', $cutoff);
        $prototype = new $activityModel;

        $owned = in_array($prototype::class, [MoonTrailActivity::class, Activity::class], true);
        $requiredColumns = $owned || $modelClass !== null ? ['created_at', 'subject_type'] : ['created_at'];

        if (! $prototype->getConnection()->getSchemaBuilder()->hasColumns($prototype->getTable(), $requiredColumns)) {
            return 0;
        }

        if ($modelClass !== null) {
            ExactReadPredicate::where($query, 'subject_type', $modelClass);
        }

        $count = 0;

        if ($owned) {
            OwnedActivitySchema::assertReady($prototype);
            do {
                $deleted = $this->pruneOwnedActivityBatch($query, $prototype);
                $count += $deleted;
            } while ($deleted > 0);
        } else {
            // Custom activity storage is host-owned, not package provenance.
            do {
                $deleted = (clone $query)->limit(1000)->delete();

                if (! is_int($deleted) || $deleted < 0) {
                    throw new RuntimeException('Custom activity retention did not report an affected row count.');
                }

                $count += $deleted;
            } while ($deleted > 0);
        }

        $this->components->info("Pruned {$count} activity log record(s) older than {$cutoff->format('Y-m-d')}.");

        return $count;
    }

    /** @param Builder<Model> $query */
    private function pruneOwnedActivityBatch(Builder $query, Model $prototype): int
    {
        $connection = $prototype->getConnection();

        return $connection->transaction(function () use ($query, $prototype, $connection): int {
            if ($connection === (new ModelVersion)->getConnection() && $connection->getSchemaBuilder()->hasTable('moontrail_version_store')) {
                if ($connection->getDriverName() === 'sqlite') {
                    $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
                }
                (new VersionStore)->uuid($connection, current: true);
            }
            $rows = (clone $query)->withoutEagerLoads()->reorder($prototype->getKeyName())->limit(1000)->lockForUpdate()
                ->get([$prototype->getKeyName(), 'moontrail_correlation', 'moontrail_version_binding']);

            if ($rows->isEmpty()) {
                return 0;
            }
            $claims = new SpentActivityClaims;

            foreach ($rows as $activity) {
                $claims->retire($activity);
            }
            $deleted = (clone $query)->whereKey($rows->modelKeys())->toBase()->delete();

            if ($deleted !== $rows->count()) {
                throw new RuntimeException('Activity retention changed before commit.');
            }

            return $deleted;
        });
    }

    private function validateFlags(bool $versionsOnly, bool $activityOnly): void
    {
        if ($versionsOnly && $activityOnly) {
            throw new RuntimeException('moontrail:prune options --versions-only and --activity-only are mutually exclusive.');
        }
    }

    private function resolveModelScope(): ?string
    {
        if (! $this->input->hasParameterOption('--model')) {
            return null;
        }

        $scope = $this->option('model');

        if (! is_string($scope) || mb_trim($scope) === '' || str_contains($scope, "\0")) {
            throw new RuntimeException('moontrail:prune option --model must be a nonempty stored model type.');
        }

        return $scope;
    }

    private function resolveDays(): int
    {
        if (! $this->input->hasParameterOption('--days')) {
            return MoonTrailConfig::pruningDays();
        }

        $rawDays = $this->option('days');

        if (is_int($rawDays) && $rawDays > 0) {
            return $rawDays;
        }

        if (is_string($rawDays) && ctype_digit($rawDays)) {
            $digits = mb_ltrim($rawDays, '0');
            $maximum = (string) PHP_INT_MAX;

            if ($digits !== '' && (mb_strlen($digits) < mb_strlen($maximum)
                || (mb_strlen($digits) === mb_strlen($maximum) && strcmp($digits, $maximum) <= 0))) {
                return (int) $digits;
            }
        }

        throw new RuntimeException('moontrail:prune option --days must be a positive integer (> 0).');
    }

    private function resolveCutoff(int $days): DateTimeInterface
    {
        $now = now();
        $year = (int) $now->format('Y');
        // MySQL DATETIME defines the lowest portable calendar date for the supported stores.
        $earliest = $now->copy()->setDate(1000, 1, 1)->startOfDay();
        $maximum = $earliest->diff($now->copy()->startOfDay())->days;

        if ($year < 1000 || $year > 9999 || $days <= 0 || ! is_int($maximum) || $days > $maximum) {
            throw new RuntimeException('moontrail:prune option --days exceeds the supported cutoff date range (1000–9999).');
        }

        return $now->subDays($days);
    }
}
