<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Components;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Database\Eloquent\Model;
use MoonShine\Laravel\Resources\ModelResource;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Support\ActivityTimelineDataBuilder;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\VersionViewMetadata;
use MoonShine\MoonTrail\Versioning\RollbackAuthorizationResolver;
use MoonShine\UI\Components\MoonShineComponent;
use MoonShine\UI\Traits\WithLabel;

final class ActivityTimeline extends MoonShineComponent
{
    use WithLabel;

    protected string $view = 'moontrail-moonshine::components.activity-timeline';

    private int $limit = 20;

    private bool $showDiff = true;

    private bool $showRollback = true;

    /** @var list<ModelVersion>|null */
    private ?array $presetVersions = null;

    private ?Model $presetSubject = null;

    public function __construct(
        Closure|string $label,
        private ?object $resource = null,
    ) {
        parent::__construct();

        $this->setLabel($label);
    }

    public function limit(int $limit): static
    {
        $this->limit = $limit;

        return $this;
    }

    public function withoutDiff(): static
    {
        $this->showDiff = false;

        return $this;
    }

    public function withoutRollback(): static
    {
        $this->showRollback = false;

        return $this;
    }

    /**
     * @param list<ModelVersion> $versions
     */
    public function setVersions(array $versions, ?Model $subject = null): static
    {
        $this->presetVersions = $versions;
        $this->presetSubject = $subject;

        return $this;
    }

    public function render(): Renderable|Closure|string
    {
        // MoonShine's prepared view may contain authorization-sensitive version
        // metadata. Never reuse that cached view after a policy or origin change.
        $this->flushRenderCache();

        return parent::render();
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        if (! app(RecordAuthorizationResolver::class)->versionHistoryAvailable()) {
            return [
                'historyAvailable' => false,
                'label'            => $this->getLabel(),
                'versions'         => [],
                'showDiff'         => false,
                'showRollback'     => false,
                'canRollback'      => false,
                'showRollbackHint' => false,
                'minVersionId'     => null,
                'currentVersionId' => null,
                'changesCount'     => [],
            ];
        }

        $versions = $this->resolveVersions();
        $canRollback = $this->showRollback && $versions !== [] && $this->resolveCanRollback();

        // Each snapshot holds the model state after that version was saved.
        // The newest version equals the current state, so rolling back to it
        // would change nothing. Every older version, including the first, is
        // a real rollback target.
        $currentVersionId = $this->resolveCurrentVersionId($versions);

        // Kept for views published before currentVersionId existed.
        $minVersionId = $versions !== []
            ? min(array_map(static fn (ModelVersion $v): int => (int) $v->id, $versions))
            : null;

        /** @var ActivityTimelineDataBuilder $dataBuilder */
        $dataBuilder = app(ActivityTimelineDataBuilder::class);

        return [
            'historyAvailable' => true,
            'label'            => $this->getLabel(),
            'versions'         => $versions,
            'showDiff'         => $this->showDiff,
            'showRollback'     => $this->showRollback,
            'canRollback'      => $canRollback,
            'showRollbackHint' => $this->showRollback && ! $canRollback,
            'minVersionId'     => $minVersionId,
            'currentVersionId' => $currentVersionId,
            'changesCount'     => $dataBuilder->computeChangesCount($versions),
        ];
    }

    /**
     * @param list<ModelVersion> $versions
     */
    private function resolveCurrentVersionId(array $versions): ?int
    {
        $current = null;

        foreach ($versions as $version) {
            if ($current === null || (int) $version->version > (int) $current->version) {
                $current = $version;
            }
        }

        return $current instanceof ModelVersion ? (int) $current->id : null;
    }

    /**
     * @return list<ModelVersion>
     */
    private function resolveVersions(): array
    {
        $authorization = app(RecordAuthorizationResolver::class);

        $item = $this->getCurrentModel();

        if ($this->resource instanceof ModelResource && ! $item instanceof Model && $this->presetVersions !== null && $this->presetVersions !== []) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        $item ??= $this->presetSubject;

        if ($this->presetVersions !== null) {
            $versions = [];

            foreach ($this->presetVersions as $version) {
                $authorization->assertConnection($version);
                $key = $version->getKey();

                if (! $version->exists || (! is_int($key) && ! is_string($key))) {
                    throw new AuthorizationException('Viewing this record is denied.');
                }

                $item ??= $authorization->subject($version->versionable_type, $version->versionable_id);

                $subjectKey = $item->getKey();

                if ((! is_int($subjectKey) && ! is_string($subjectKey))
                    || $version->versionable_type !== $item->getMorphClass()
                    || (string) $version->versionable_id !== (string) $subjectKey) {
                    throw new AuthorizationException('Viewing this record is denied.');
                }

                $versions[] = VersionViewMetadata::from($authorization->versionMetadata($version, $item));
            }

            return $versions;
        }

        if (! $item instanceof Model) {
            return [];
        }

        return array_values($authorization->versions($item)
            ->latest('version')
            ->limit($this->limit)
            ->get(VersionViewMetadata::COLUMNS)
            ->map(VersionViewMetadata::from(...))
            ->all());
    }

    private function getCurrentModel(): ?Model
    {
        $resource = $this->resource;

        if (! $resource instanceof ModelResource) {
            return null;
        }

        $item = $resource->getItem();

        return $item instanceof Model ? $item : null;
    }

    private function resolveCanRollback(): bool
    {
        // The authorized detail presenter supplies a verified subject without a
        // resource. A resource with no current model must never use that fallback.
        $model = $this->resource === null ? $this->presetSubject : $this->getCurrentModel();

        if (! $model instanceof Model) {
            return false;
        }

        $authorization = app(RecordAuthorizationResolver::class);
        $authorization->authorizeModel($model);
        $fresh = $authorization->subject($model->getMorphClass(), $model->getKey(), current: true);

        return app(RollbackAuthorizationResolver::class)->canRollback($fresh);
    }
}
