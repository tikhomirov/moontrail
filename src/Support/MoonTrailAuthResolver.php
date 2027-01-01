<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use MoonShine\Laravel\MoonShineAuth;
use Throwable;

use function is_int;
use function is_string;

final class MoonTrailAuthResolver
{
    public function resolveUser(): ?Model
    {
        try {
            $guardName = $this->guardName();

            if ($guardName === null) {
                return null;
            }

            $guard = Auth::guard($guardName);

            if ($guard->check()) {
                $user = $guard->user();

                if ($user instanceof Model) {
                    return $user;
                }
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    public function guardName(): ?string
    {
        $guard = config('moontrail.auth_guard', 'web');

        if (! is_string($guard) || $guard === '' || $guard === '0') {
            return null;
        }

        if (config('moontrail.ui_adapter') === 'moonshine' && class_exists(MoonShineAuth::class)) {
            $guard = MoonShineAuth::getGuardName();
        }

        return $guard === '' || $guard === '0' ? null : $guard;
    }

    public function resolveId(): int|string|null
    {
        $user = $this->resolveUser();
        $key = $user?->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }

    public function resolveType(): ?string
    {
        $user = $this->resolveUser();

        return $user?->getMorphClass();
    }
}
