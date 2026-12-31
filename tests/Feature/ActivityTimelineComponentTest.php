<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\DenyRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Tests\Fixtures\TestPostResource;
use MoonShine\MoonTrail\Versioning\VersionManager;

beforeEach(function (): void {
    $this->actingAsRecordViewer();
    View::replaceNamespace('moontrail', __DIR__ . '/../../resources/views');
});

it('renders activity timeline component', function (): void {
    $post = TestPost::query()->create([
        'name' => 'Test',
    ]);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource)->limit(5);
    $html = (string) $component->render();

    expect($html)->toContain('History');
});

it('renders timeline with preset versions (standalone mode)', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Updated']);

    $versions = ModelVersion::query()
        ->where('versionable_type', $post->getMorphClass())
        ->where('versionable_id', $post->getKey())
        ->with('author')
        ->latest('version')
        ->get()
        ->all();

    $component = ActivityTimeline::make('Version History')->setVersions($versions);
    $html = (string) $component->render();

    expect($html)
        ->toContain('Version History')
        ->toContain((string) __('moontrail::ui.version'));
});

it('renders show diff button when activity_id is present', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('ms-al-btn-diff');
});

it('does not render show diff button when activity_id is missing', function (): void {
    $post = TestPost::query()->create(['name' => 'Standalone']);
    $post->versions()->delete();

    $version = app(VersionManager::class)->createVersion($post, 'created');
    $version->update(['activity_id' => null]);

    $component = ActivityTimeline::make('History')->setVersions([$version]);
    $html = (string) $component->render();

    expect($html)->not->toContain(__('moontrail::ui.show_diff'));
});

it('does not render rollback button when canRollback is false', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->not->toContain(__('moontrail::ui.rollback_to_version', ['version' => 1]))
        ->and($html)->not->toContain(__('moontrail::ui.rollback_confirm_title'));
});

it('hides rollback button when withoutRollback is called', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource)->withoutRollback();
    $html = (string) $component->render();

    expect($html)->not->toContain(__('moontrail::ui.rollback'));
});

it('renders rollback button for every version except the current one when canRollback is true', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);

    $admin = TestAdmin::query()->create([
        'name'  => 'Timeline Admin 1',
        'email' => 'timeline-admin-1@example.test',
    ]);

    $guard = MoonShineAuth::getGuard();
    $guard->setUser($admin);

    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed once']);
    $post->update(['name' => 'Changed twice']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    // Version 3 is the current state: rolling back to it would be a no-op.
    expect($html)
        ->not->toContain(__('moontrail::ui.rollback_to_version', ['version' => 3]))
        ->toContain(__('moontrail::ui.rollback_to_version', ['version' => 2]))
        ->toContain(__('moontrail::ui.rollback_to_version', ['version' => 1]))
        ->toContain(__('moontrail::ui.rollback_confirm_title'));
});

it('hides rollback ui when withoutRollback is called even if model allows rollback', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);

    $admin = TestAdmin::query()->create([
        'name'  => 'Timeline Admin 2',
        'email' => 'timeline-admin-2@example.test',
    ]);

    $guard = MoonShineAuth::getGuard();
    $guard->setUser($admin);

    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource)->withoutRollback();
    $html = (string) $component->render();

    expect($html)
        ->not->toContain(__('moontrail::ui.rollback_to_version', ['version' => 1]))
        ->not->toContain(__('moontrail::ui.rollback_confirm_title'));
});

it('renders event color badges for created and updated events', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)
        ->toContain('bg-green-500')
        ->toContain('bg-blue-500');
});

it('renders no_history message when no versions exist', function (): void {
    $component = ActivityTimeline::make('History')->setVersions([]);
    $html = (string) $component->render();

    expect($html)->toContain(__('moontrail::ui.no_history'));
});

it('shows no-rights hint for older versions when canRollback is false and showRollback is true', function (): void {
    // Explicit viewer has view permission but no rollback permission.
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed once']);
    $post->update(['name' => 'Changed twice']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    // The hint text (tooltip) should be present for older versions.
    expect($html)->toContain(__('moontrail::ui.rollback_denied_hint'))
        ->toContain(__('moontrail::ui.rollback_no_rights'));
});

it('does not show no-rights hint when withoutRollback is called', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $post->update(['name' => 'Changed']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource)->withoutRollback();
    $html = (string) $component->render();

    expect($html)->not->toContain(__('moontrail::ui.rollback_denied_hint'));
});

it('does not show no-rights hint for the current version', function (): void {
    // Even with showRollbackHint=true the current version never gets the hint.
    $post = TestPost::query()->create(['name' => 'Test']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    // A single version is the current state: nothing to roll back to.
    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->not->toContain(__('moontrail::ui.rollback_denied_hint'))
        ->and($html)->not->toContain(__('moontrail::ui.rollback_to_version', ['version' => 1]));
});

it('offers rollback in an authorized standalone timeline only for its explicit verified preset subject', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    $versions = $post->versions()->latest('version')->get()->all();

    $component = ActivityTimeline::make('History')->setVersions($versions, $post);
    expect((string) $component->render())
        ->toContain('ms-al-btn-rollback')
        ->toContain(__('moontrail::ui.rollback_confirm_title'));

    expect((string) ActivityTimeline::make('History')->setVersions($versions)->render())
        ->not->toContain('ms-al-btn-rollback');
    expect((string) ActivityTimeline::make('History')->setVersions([], $post)->render())
        ->not->toContain('ms-al-btn-rollback');

    $viewOnly = new class
    {
        public function view(object $actor, TestPost $subject): bool
        {
            return true;
        }

        public function rollback(object $actor, TestPost $subject): bool
        {
            return false;
        }
    };
    Gate::policy(TestPost::class, $viewOnly::class);
    expect((string) $component->render())
        ->not->toContain('ms-al-btn-rollback');

    $currentOnly = new class
    {
        public function view(object $actor, TestPost $subject): bool
        {
            return true;
        }

        public function rollback(object $actor, TestPost $subject): bool
        {
            return $subject->name === 'Current';
        }
    };
    Gate::policy(TestPost::class, $currentOnly::class);
    expect((string) $component->render())->toContain('ms-al-btn-rollback');
    DB::table($post->getTable())->where('id', $post->getKey())->update(['name' => 'Changed']);
    expect($post->name)->toBe('Current')
        ->and((string) $component->render())->not->toContain('ms-al-btn-rollback');
    DB::table($post->getTable())->where('id', $post->getKey())->update(['name' => 'Current']);

    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $other = TestPost::query()->create(['name' => 'Other']);
    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('History')->setVersions($versions, $other)->render())
        ->toThrow(AuthorizationException::class);
    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('History', app(TestPostResource::class)->setItem(null))->setVersions($versions, $post)->render())
        ->toThrow(AuthorizationException::class);
    config(['moontrail.isolated_log_names' => ['private']]);
    expect((string) $component->render())
        ->not->toContain('ms-al-btn-rollback');
    config(['moontrail.isolated_log_names' => []]);
    Gate::policy(TestPost::class, DenyRollbackPolicy::class);
    expect(fn (): Renderable|Closure|string => $component->render())->toThrow(AuthorizationException::class);
});
