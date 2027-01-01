<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ConsumerSubject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Contracts\ActivityScopeProvider;
use MoonShine\MoonTrail\Pages\MoonTrailIndexPage;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use ReflectionMethod;
use RuntimeException;

final class ConsumerFixturePolicy
{
    public function view(User $actor, ConsumerSubject $subject): bool
    {
        return $actor->email === 'probe@example.test' && $subject->exists;
    }
}

final readonly class ConsumerFixtureScope implements ActivityScopeProvider
{
    public function __construct(private ConsumerSubject $subject) {}

    public function subjects(Model $actor): iterable
    {
        if ($actor instanceof User && $actor->email === 'probe@example.test') {
            yield ['type' => $this->subject->getMorphClass(), 'id' => $this->subject->getKey()];
        }
    }
}

// A real adapter render in the disposable HTTP request; this is a functional
// smoke, not the later browser/session/Livewire hydration/rollback matrix.
final class ConsumerAdapterSmoke
{
    public static function render(ConsumerSubject $subject): array
    {
        $adapter = config('moontrail.ui_adapter');

        if ($adapter === 'headless') {
            return ['adapter' => 'headless', 'adapter_smoke' => false, 'scoped_rows' => null];
        }

        $actor = User::query()->where('email', 'probe@example.test')->firstOrFail();
        Auth::guard('web')->setUser($actor);
        Gate::policy(ConsumerSubject::class, ConsumerFixturePolicy::class);
        app()->instance(ActivityScopeProvider::class, new ConsumerFixtureScope($subject));

        if ($adapter === 'moonshine') {
            MoonShineAuth::getGuard()->setUser($actor);
        }
        $runtime = app(ActivityRuntime::class);
        $expected = $runtime->resolvedDriver === 'none' ? 0 : 2;
        $read = app(ActivityScopeResolver::class)->read();

        if (($read->stats()['total'] ?? 0) !== $expected) {
            throw new RuntimeException('Unexpected authorized adapter scope.');
        }

        if ($adapter === 'livewire') {
            // Actual registered package alias, actual Livewire render in HTTP.
            $html = Livewire::mount('moontrail-index');

            if (! is_string($html) || ! str_contains($html, 'wire:id')
                || ($expected > 0) !== str_contains($html, 'act-row-')) {
                throw new RuntimeException('Livewire component did not render expected authorized rows.');
            }
        } elseif ($adapter === 'moonshine') {
            // Actual adapter resource, scoped pagination, KPI and real field previews.
            $resource = app(MoonTrailResource::class);
            $items = $resource->getItems();

            if ($items->total() !== $expected) {
                throw new RuntimeException('MoonShine resource pagination mismatch.');
            }
            $page = $resource->getIndexPage();
            $html = (new ReflectionMethod(MoonTrailIndexPage::class, 'renderKpiBlock'))->invoke($page);

            if ($expected > 0) {
                $fields = $resource->getIndexFields()->map(static function (object $field) use ($items, $resource): string {
                    $field->fillCast($items->items()[0], $resource->getCaster());
                    $rendered = $field->preview();

                    return is_string($rendered) ? $rendered : $rendered->render();
                })->implode('');

                if (! str_contains($fields, 'ConsumerSubject')) {
                    throw new RuntimeException('MoonShine fields did not render authorized subject.');
                }
                $html .= $fields;
            }

            if (! is_string($html) || $html === '') {
                throw new RuntimeException('MoonShine page component did not render.');
            }
        } else {
            throw new RuntimeException('Unexpected UI adapter.');
        }

        if (str_contains($html, 'SYNTHETIC_PROTECTED_ONLY')) {
            throw new RuntimeException('Protected sentinel leaked to adapter render.');
        }

        return ['adapter' => $adapter, 'adapter_smoke' => true, 'scoped_rows' => $expected];
    }
}
