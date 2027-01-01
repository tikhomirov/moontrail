<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\ConsumerSubject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use MoonShine\MoonTrail\Contracts\ActivityScopeProvider;
use MoonShine\MoonTrail\Contracts\RollbackRulesProvider;

final class FixturePolicy
{
    public function view(Model $actor, ConsumerSubject $subject): bool
    {
        return $actor->email === 'admin@example.test' && $subject->getKey() === 1
            && ! DB::table('fixture_flags')->where('id', 1)->value('deny_admin');
    }

    public function rollback(Model $actor, ConsumerSubject $subject): bool
    {
        return $this->view($actor, $subject);
    }

    public function viewMoonTrailArchive(Model $actor, ConsumerSubject $subject): bool
    {
        return $this->view($actor, $subject);
    }
}

final class FixtureScope implements ActivityScopeProvider
{
    public function subjects(Model $actor): iterable
    {
        if ($actor->email === 'admin@example.test') {
            yield ['type' => ConsumerSubject::class, 'id' => 1];
        }
    }
}

final class FixtureRules implements RollbackRulesProvider
{
    public function rules(Model $subject): ?array
    {
        return DB::table('fixture_flags')->where('id', 1)->value('missing_rules')
            ? null : ['name' => 'required|string|max:100', 'amount' => 'required|numeric'];
    }
}

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! Schema::hasTable('fixture_flags')) {
            return;
        }
        $flags = DB::table('fixture_flags')->where('id', 1)->first();

        if (! $flags?->no_policy) {
            Gate::policy(ConsumerSubject::class, FixturePolicy::class);
        }

        if ($flags?->isolated) {
            config(['moontrail.isolated_log_names' => ['private-fixture']]);
        }
        $this->app->bind(ActivityScopeProvider::class, FixtureScope::class);
        $this->app->bind(RollbackRulesProvider::class, FixtureRules::class);
    }
}
