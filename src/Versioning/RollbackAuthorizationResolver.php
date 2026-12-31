<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use MoonShine\MoonTrail\Exceptions\RollbackDeniedException;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use Throwable;

/** A Gate decision always wins over a legacy explicit MoonShine model opt-in. */
final class RollbackAuthorizationResolver
{
    public function authorize(Model $model): void
    {
        $user = app(MoonTrailAuthResolver::class)->resolveUser();

        if ($user === null) {
            throw new AuthorizationException('MoonTrail user is not authenticated.');
        }

        if (! $this->allowed($user, $model)) {
            throw new RollbackDeniedException('Rollback is denied for this model.');
        }
    }

    public function canRollback(Model $model): bool
    {
        $user = app(MoonTrailAuthResolver::class)->resolveUser();

        return $user instanceof Model && $this->allowed($user, $model);
    }

    private function allowed(Model $user, Model $model): bool
    {
        try {
            $gate = Gate::forUser($user);
            $policy = $gate->getPolicyFor($model);
            $decision = $gate->raw('rollback', $model);

            // A before/after callback or named Gate ability can explicitly deny even without a rollback policy method.
            if ($decision !== null || $gate->has('rollback') || (is_object($policy) && method_exists($policy, 'rollback'))) {
                return $decision instanceof Response ? $decision->allowed() : (bool) $decision;
            }

            return config('moontrail.ui_adapter') === 'moonshine' && method_exists($model, 'isRollbackAllowed') && $model->isRollbackAllowed();
        } catch (Throwable) {
            return false;
        }
    }
}
