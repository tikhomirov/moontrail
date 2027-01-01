<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\UpgradeSubject;
use App\Models\UpgradeUnattested;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class UpgradePolicy
{
    public function view(Model $actor, UpgradeSubject $subject): bool
    {
        return $actor->email === 'upgrade@example.test' && $subject::class === UpgradeSubject::class;
    }

    public function rollback(Model $actor, UpgradeSubject $subject): bool
    {
        return $this->view($actor, $subject);
    }

    public function viewMoonTrailArchive(Model $actor, UpgradeSubject $subject): bool
    {
        return $this->view($actor, $subject);
    }
}

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::morphMap(['upgrade-subject' => UpgradeSubject::class, 'upgrade-unattested' => UpgradeUnattested::class]);
        Gate::policy(UpgradeSubject::class, UpgradePolicy::class);
    }
}
