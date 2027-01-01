<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Adapters\Livewire\Components;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Exceptions\ModelVersionNotFoundException;
use MoonShine\MoonTrail\Exceptions\NoChangesToRollbackException;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\VersionViewMetadata;
use MoonShine\MoonTrail\Versioning\RollbackAuthorizationResolver;
use Throwable;

final class ActivityTimeline extends Component
{
    #[Locked]
    public string $modelClass;

    #[Locked]
    public int|string $modelId;

    #[Locked]
    public ?string $modelConnection = null;

    #[Locked]
    public ?int $selectedVersionId = null;

    #[Locked]
    public ?string $confirmation = null;

    public bool $confirmingRollback = false;

    public function mount(mixed $model = null, ?string $modelClass = null, int|string|null $modelId = null): void
    {
        $authorization = app(RecordAuthorizationResolver::class);

        if ($model instanceof Model) {
            $authorization->authorizeModel($model);
            $this->modelClass = $model->getMorphClass();
            $key = $model->getKey();
            $this->modelId = is_int($key) || is_string($key) ? $key : throw new AuthorizationException('Invalid model key.');
        } elseif ($modelClass !== null && $modelId !== null) {
            $this->modelClass = $modelClass;
            $this->modelId = $modelId;
        } else {
            throw new AuthorizationException('Model or modelClass + modelId required.');
        }

        $subject = $authorization->subject($this->modelClass, $this->modelId);
        $this->modelConnection = $subject->getConnection()->getName();
    }

    public function boot(): void
    {
        if (isset($this->modelClass, $this->modelId, $this->modelConnection)) {
            $this->authorizeModel($this->model());
        }
    }

    public function selectVersion(int $id): void
    {
        app(RecordAuthorizationResolver::class)->assertVersionHistoryAvailable();
        $model = $this->model();
        $this->authorizeModel($model);
        app(RollbackAuthorizationResolver::class)->authorize($model);
        $version = $this->version($model, $id);

        $this->confirmation = null;
        $this->confirmingRollback = false;
        $this->selectedVersionId = $version->id;

    }

    public function promptRollback(): void
    {
        app(RecordAuthorizationResolver::class)->assertVersionHistoryAvailable();
        $model = $this->model();

        if ($this->selectedVersionId === null) {
            throw new AuthorizationException('Select a version before rollback.');
        }
        $this->confirmation = null;
        $this->confirmingRollback = false;

        try {
            $this->confirmation = app(ConfirmedRollbackContract::class)->issue($this->selectedVersionId, $model);
            $this->confirmingRollback = true;
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (Throwable) {
            $this->addError('rollback', __('moontrail::ui.rollback_error_conflict'));
        }
    }

    public function cancelRollback(): void
    {
        $this->confirmation = null;
        $this->confirmingRollback = false;
    }

    public function rollback(ConfirmedRollbackContract $service, RollbackAuthorizationResolver $authorization): void
    {
        app(RecordAuthorizationResolver::class)->assertVersionHistoryAvailable();
        $model = $this->model();
        $this->authorizeModel($model);
        $authorization->authorize($model);

        if ($this->selectedVersionId === null || $this->confirmation === null || ! $this->confirmingRollback) {
            throw new AuthorizationException('Select a version before rollback.');
        }

        $confirmation = $this->confirmation;
        $this->confirmation = null;

        try {
            $service->confirm($this->selectedVersionId, $confirmation, $model);
        } catch (RollbackConflictException) {
            $this->addError('rollback', __('moontrail::ui.rollback_error_conflict'));
            $this->confirmingRollback = false;

            return;
        } catch (ValidationException|NoChangesToRollbackException|RollbackCancelledException|ModelVersionNotFoundException) {
            $this->addError('rollback', __('moontrail::ui.rollback_error_validation'));
            $this->confirmingRollback = false;

            return;
        } catch (Throwable) {
            $this->addError('rollback', __('moontrail::ui.rollback_error_unexpected'));
            $this->confirmingRollback = false;

            return;
        }

        $this->confirmingRollback = false;
        $this->selectedVersionId = null;
        $this->dispatch('moontrail-rolled-back', modelClass: $this->modelClass, modelId: $this->modelId);
    }

    public function clearSelection(): void
    {
        $this->confirmation = null;
        $this->selectedVersionId = null;
        $this->confirmingRollback = false;
    }

    public function render(): View
    {
        if (! app(RecordAuthorizationResolver::class)->versionHistoryAvailable()) {
            $this->clearSelection();
            $this->resetErrorBag('rollback');

            return view('moontrail::livewire.activity-timeline', [
                'historyAvailable' => false,
                'model'            => null,
                'selectedVersion'  => null,
                'versions'         => collect(),
                'canRollback'      => false,
                'changes'          => [],
            ]);
        }

        $model = $this->model();
        $this->authorizeModel($model);

        $selectedVersion = $this->selectedVersionId !== null
            ? $this->version($model, $this->selectedVersionId)
            : null;

        return view('moontrail::livewire.activity-timeline', [
            'historyAvailable' => true,
            'model'            => null,
            'selectedVersion'  => $selectedVersion instanceof ModelVersion ? VersionViewMetadata::from($selectedVersion) : null,
            'versions'         => app(RecordAuthorizationResolver::class)->versions($model)
                ->orderByDesc('version')
                ->limit(30)
                ->get(VersionViewMetadata::COLUMNS)
                ->map(VersionViewMetadata::from(...)),
            'canRollback' => app(RollbackAuthorizationResolver::class)->canRollback($model) && (! $selectedVersion instanceof ModelVersion || (new ActivityProvenance)->canRollback($selectedVersion, $model)),
            'changes'     => $selectedVersion instanceof ModelVersion
                ? app(VersionManagerContract::class)->diffWithCurrent($selectedVersion, $model)
                : [],
        ]);
    }

    private function model(): Model
    {
        if ($this->modelConnection !== config('moontrail.authorization.isolated_connection')) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        return app(RecordAuthorizationResolver::class)->subject($this->modelClass, $this->modelId);
    }

    private function version(Model $model, int $id): ModelVersion
    {
        return app(RecordAuthorizationResolver::class)->version($id, $model);
    }

    private function authorizeModel(Model $model): void
    {
        app(RecordAuthorizationResolver::class)->authorizeModel($model);
    }
}
