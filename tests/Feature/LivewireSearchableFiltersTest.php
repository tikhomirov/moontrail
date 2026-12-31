<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDetailModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDiffModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityIndex;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimelineModal;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->allowDiscoveryFixtures();
    config()->set('moontrail.ui_adapter', 'livewire');
    View::replaceNamespace('moontrail', __DIR__ . '/../../resources/views');

    Livewire::component('moontrail-timeline', ActivityTimeline::class);
    Livewire::component('moontrail-timeline-modal', ActivityTimelineModal::class);
    Livewire::component('moontrail-diff-modal', ActivityDiffModal::class);
    Livewire::component('moontrail-detail-modal', ActivityDetailModal::class);
    Livewire::component('moontrail-index', ActivityIndex::class);

    Cache::flush();
});

it('renders searchable filter selects when searchable_filters is enabled', function (): void {
    $admin = TestAdmin::query()->create(['name' => 'Admin User', 'email' => 'searchable-admin@example.test']);
    $post = TestPost::query()->create(['name' => 'Post A']);

    Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'Created Post A',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'causer_type'  => $admin->getMorphClass(),
        'causer_id'    => $admin->getKey(),
        'event'        => 'created',
        'properties'   => ['attributes' => ['name' => 'Post A']],
    ]);

    $html = Livewire::actingAs($admin)->test(ActivityIndex::class)->html();

    expect($html)
        ->toContain('moontrail-filter-select')
        ->toContain('slim-select custom-slim-select')
        ->toContain('wire:ignore')
        ->toContain('data-prop="event"')
        ->toContain('data-prop="logName"')
        ->toContain('data-prop="subjectType"')
        ->toContain('data-placeholder="' . __('moontrail::ui.all_events') . '"')
        ->toContain(__('moontrail::ui.all_logs'));
});

it('keeps native selects when searchable_filters is disabled', function (): void {
    config()->set('moontrail.ui.searchable_filters', false);

    $admin = TestAdmin::query()->create(['name' => 'Admin User', 'email' => 'native-admin@example.test']);
    $post = TestPost::query()->create(['name' => 'Post A']);

    Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'Created Post A',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'causer_type'  => $admin->getMorphClass(),
        'causer_id'    => $admin->getKey(),
        'event'        => 'created',
        'properties'   => ['attributes' => ['name' => 'Post A']],
    ]);

    $html = Livewire::actingAs($admin)->test(ActivityIndex::class)
        ->assertSee('TestPost #' . $post->getKey())->assertDontSee('Created Post A')
        ->html();

    expect($html)
        ->not->toContain('moontrail-filter-select')
        ->not->toContain('wire:ignore');
});

it('dispatches refreshSlimSelect after programmatic filter changes', function (): void {
    $admin = TestAdmin::query()->create(['name' => 'Admin User', 'email' => 'dispatch-admin@example.test']);

    Livewire::actingAs($admin)
        ->test(ActivityIndex::class)
        ->call('filterByEvent', 'created')
        ->assertDispatched('refreshSlimSelect')
        ->call('resetFilters')
        ->assertDispatched('refreshSlimSelect')
        ->call('removeFilter', 'search')
        ->assertDispatched('refreshSlimSelect');
});

it('does not dispatch refreshSlimSelect when searchable_filters is disabled', function (): void {
    config()->set('moontrail.ui.searchable_filters', false);

    $admin = TestAdmin::query()->create(['name' => 'Admin User', 'email' => 'no-dispatch-admin@example.test']);

    Livewire::actingAs($admin)
        ->test(ActivityIndex::class)
        ->call('filterByEvent', 'created')
        ->assertNotDispatched('refreshSlimSelect')
        ->call('resetFilters')
        ->assertNotDispatched('refreshSlimSelect');
});
