<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Resources;

use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use MoonShine\Contracts\Core\DependencyInjection\CoreContract;
use MoonShine\Contracts\Core\TypeCasts\DataWrapperContract;
use MoonShine\Laravel\Resources\ModelResource;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityRecordContract;
use MoonShine\MoonTrail\Pages\MoonTrailDetailPage;
use MoonShine\MoonTrail\Pages\MoonTrailIndexPage;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\ActivityDetailPresenter;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityModelResolver;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\SafeAuditLabels;
use MoonShine\Support\Enums\Ability;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\ID;
use MoonShine\UI\Fields\Preview;
use MoonShine\UI\Fields\Text;
use RuntimeException;

use function in_array;

/**
 * @extends ModelResource<Model>
 */
final class MoonTrailResource extends ModelResource
{
    protected string $model;

    protected string $column = 'id';

    /**
     * @param ActivityQueryContract<Model> $activityQuery
     */
    public function __construct(
        CoreContract $core,
        private readonly Request $request,
        private readonly ActivityDetailPresenter $presenter,
        private readonly ActivityModelResolver $activityModelResolver,
        private readonly ActivityQueryContract $activityQuery,
    ) {
        $this->model = $this->activityModelResolver->configuredModelClass();

        parent::__construct($core);
    }

    public function getTitle(): string
    {
        return (string) __('moontrail::ui.activity_log');
    }

    /**
     * @return iterable<Model>|Collection<array-key, Model>|LazyCollection<array-key, Model>|CursorPaginator<array-key, Model>|Paginator<array-key, Model>
     */
    public function getItems(): iterable|Collection|LazyCollection|CursorPaginator|Paginator
    {
        $this->denyRelationshipRequest();

        return app(ActivityScopeResolver::class)->read()->paginate(
            ActivityLogFilterData::fromRequestStrict($this->request),
            $this->request->integer('page', 1),
        );
    }

    public function findItem(bool $orFail = false): ?DataWrapperContract
    {
        $this->denyRelationshipRequest();

        $record = app(ActivityAuthorizationResolver::class)->find($this->activityQuery, (string) $this->getItemID());

        if ($record instanceof ModelBackedActivityRecordContract) {
            $source = $record->model();
            $safe = $source->newInstance([], true);
            $attributes = $source->getAttributes();
            $columns = [$source->getKeyName(), 'subject_type', 'subject_id', 'created_at'];
            $safe->setRawAttributes(array_intersect_key($attributes, array_flip($columns)) + [
                'event'       => SafeAuditLabels::event($record->getEvent()),
                'log_name'    => SafeAuditLabels::log($attributes['log_name'] ?? null),
                'description' => SafeAuditLabels::eventLabel($record->getEvent()),
            ], true);
            $safe->setAppends([])->setRelations([]);

            return $this->getCaster()->cast($safe);
        }

        if ($record instanceof ActivityRecordContract) {
            throw new RuntimeException(
                sprintf(
                    'MoonTrail detail page requires %s from ActivityQueryContract::find(), got %s',
                    ModelBackedActivityRecordContract::class,
                    $record::class,
                ),
            );
        }

        if ($orFail) {
            throw (new ModelNotFoundException)->setModel(Model::class, [(string) $this->getItemID()]);
        }

        return null;
    }

    /** Never reuse MoonShine's cached/custom/relationship query features for audit data. */
    /** @return EloquentBuilder<Model> */
    public function newQuery(): mixed
    {
        $this->denyRelationshipRequest();

        $builder = app(ActivityScopeResolver::class)->read()->builder(ActivityLogFilterData::fromRequestStrict($this->request));

        if ($builder === null) {
            abort(404);
        }

        // The authorized projection is a derived table. Framework appenders (sorting,
        // select, search or even OR conditions) cannot widen it or recover raw JSON.
        $model = $builder->getModel();

        return $model->newQueryWithoutScopes()->withoutEagerLoads()
            ->fromSub($builder->toBase(), $model->getTable())
            ->latest($model->getKeyName());
    }

    /** @return EloquentBuilder<Model> */
    public function getQuery(): mixed
    {
        return $this->newQuery();
    }

    /**
     * Read-only: disable all write operations on the audit log.
     */
    protected function isCan(Ability $ability): bool
    {
        if (in_array($ability, [
            Ability::CREATE,
            Ability::UPDATE,
            Ability::DELETE,
            Ability::MASS_DELETE,
        ], true)) {
            return false;
        }

        return parent::isCan($ability);
    }

    protected function pages(): array
    {
        return [
            MoonTrailIndexPage::class,
            MoonTrailDetailPage::class,
        ];
    }

    /**
     * @return iterable<int, object>
     */
    protected function indexFields(): iterable
    {
        return [
            ID::make()->sortable(),

            Text::make(
                (string) __('moontrail::ui.field_log'),
                'log_name',
                formatted: static function (Model $activity): string {
                    $value = data_get($activity, 'log_name');

                    return is_scalar($value) && (string) $value !== '' ? (string) $value : '—';
                },
            ),

            Preview::make(
                (string) __('moontrail::ui.field_event'),
                'event',
                formatted: static fn (Model $activity): string => view('moontrail::components.event-badge', [
                    'activity' => $activity,
                ])->render(),
            )->sortable(),

            Preview::make(
                (string) __('moontrail::ui.field_subject'),
                'subject_type',
                formatted: static fn (Model $activity): string => view('moontrail-moonshine::components.entity-link', [
                    'morphType' => data_get($activity, 'subject_type'),
                    'morphId'   => data_get($activity, 'subject_id'),
                    'model'     => null,
                ])->render(),
            ),

            Preview::make((string) __('moontrail::ui.field_causer'), 'causer_type', formatted: static fn (): string => '—'),

            Text::make((string) __('moontrail::ui.field_description'), 'description', formatted: static fn (Model $activity): string => SafeAuditLabels::eventLabel($activity->getAttribute('event'))),

            Date::make(
                (string) __('moontrail::ui.field_date'),
                'created_at',
            )->sortable(),
        ];
    }

    /**
     * @return iterable<int, object>
     */
    protected function detailFields(): iterable
    {
        return [
            // Section 1: General
            Preview::make(
                label: '',
                column: 'id',
                formatted: fn (Model $activity): string => $this->renderGeneralSection($activity),
            ),

            // Section 2: Relations
            Preview::make(
                label: '',
                column: 'subject_type',
                formatted: fn (Model $activity): string => $this->renderRelationsSection($activity),
            ),

            // Section 3: Changes
            Preview::make(
                label: '',
                column: 'properties',
                formatted: fn (Model $activity): string => $this->renderChangesSection($activity),
            ),

            // Section 4: History
            Preview::make(
                label: '',
                column: 'causer_type',
                formatted: fn (Model $activity): string => $this->renderHistorySection($activity),
            ),
        ];
    }

    /** @return EloquentBuilder<Model> */
    protected function modifyQueryBuilder(BuilderContract $builder): BuilderContract
    {
        if (! $builder instanceof EloquentBuilder) {
            abort(404);
        }

        return $this->newQuery();
    }

    protected function modifyItemQueryBuilder(BuilderContract $builder): BuilderContract
    {
        // Direct record reads must pass findItem(), never a framework raw model lookup.
        abort(404);
    }

    protected function search(): array
    {
        // Search is handled only by the authorized query projection.
        return [];
    }

    private function denyRelationshipRequest(): void
    {
        // The audit resource has no writable or parent relationship endpoint.
        if ($this->request->has('_parentId')) {
            abort(404);
        }
    }

    // -------------------------------------------------------------------------
    // Detail section renderers (delegate to ActivityDetailPresenter + Blade)
    // -------------------------------------------------------------------------

    private function authorizedDetailModel(Model $activity): Model
    {
        app(RecordAuthorizationResolver::class)->assertConnection($activity);
        $key = $activity->getKey();

        if (! is_string($key) && ! is_int($key)) {
            abort(404);
        }

        $record = app(ActivityAuthorizationResolver::class)->find($this->activityQuery, $key);

        $subjectKey = $activity->getAttribute('subject_id');
        $recordKey = $record?->getSubjectId();

        if (! $record instanceof ModelBackedActivityRecordContract
            || $record->getSubjectType() !== $activity->getAttribute('subject_type')
            || (! is_string($subjectKey) && ! is_int($subjectKey))
            || (! is_string($recordKey) && ! is_int($recordKey))
            || (string) $recordKey !== (string) $subjectKey) {
            abort(404);
        }

        return $record->model();
    }

    private function renderGeneralSection(Model $activity): string
    {
        return view('moontrail-moonshine::pages.detail-general', $this->presenter->generalData($this->authorizedDetailModel($activity)))->render();
    }

    private function renderRelationsSection(Model $activity): string
    {
        return view('moontrail-moonshine::pages.detail-relations', $this->presenter->relationsData($this->authorizedDetailModel($activity)))->render();
    }

    private function renderChangesSection(Model $activity): string
    {
        return view('moontrail-moonshine::pages.detail-changes', $this->presenter->changesData($this->authorizedDetailModel($activity)))->render();
    }

    private function renderHistorySection(Model $activity): string
    {
        $data = $this->presenter->historyData($this->authorizedDetailModel($activity));

        if ($data === []) {
            return '';
        }

        return view('moontrail-moonshine::pages.detail-history', $data)->render();
    }
}
