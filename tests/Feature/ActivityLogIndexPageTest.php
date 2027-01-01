<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Diff\DiffComputer;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Pages\MoonTrailIndexPage;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\ActivityRecordFactory;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Tests\Fixtures\TestPostResource;
use MoonShine\UI\Components\Layout\Div;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->allowDiscoveryFixtures();
    $this->actingAsRecordViewer();
    View::replaceNamespace('moontrail', __DIR__ . '/../../resources/views');
});

/**
 * Helper: call a protected/private method on $object and return result.
 *
 * @param mixed[] $args
 */
function callProtected(object $object, string $method, array $args = []): mixed
{
    $ref = new ReflectionMethod($object, $method);

    return $ref->invoke($object, ...$args);
}

// ─── KPI block ─────────────────────────────────────────────────────────────

it('renderKpiBlock contains ms-al-kpi-grid', function (): void {
    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderKpiBlock');

    expect($html)->toContain('ms-al-kpi-grid');
});

it('renderKpiBlock contains five kpi card modifiers', function (): void {
    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderKpiBlock');

    expect($html)
        ->toContain('ms-al-kpi-card--total')
        ->toContain('ms-al-kpi-card--created')
        ->toContain('ms-al-kpi-card--updated')
        ->toContain('ms-al-kpi-card--deleted')
        ->toContain('ms-al-kpi-card--other');
});

it('renderKpiBlock counts activity records correctly', function (): void {
    $post = TestPost::query()->create(['name' => 'Authorized KPI subject']);

    // Insert 3 authorized 'created' events
    foreach (range(1, 3) as $_) {
        $a = activity()->performedOn($post)->causedByAnonymous()->log('c');
        $a->update(['event' => 'created']);
    }

    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderKpiBlock');

    expect($html)->toContain('ms-al-kpi-value');

    $total = Activity::query()->count();
    expect($html)->toContain((string) $total);
});

// ─── Filter chips ──────────────────────────────────────────────────────────

it('renderActiveFilterChips returns empty string when no filters active', function (): void {
    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderActiveFilterChips');

    expect($html)->toBe('');
});

it('renderActiveFilterChips returns chip html when event param present', function (): void {
    $request = request()->replace(['event' => 'created']);
    app()->instance('request', $request);

    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderActiveFilterChips');

    expect($html)->toContain('ms-al-filter-chip');
});

it('renderActiveFilterChips shows translated event label', function (): void {
    $request = request()->replace(['event' => 'created']);
    app()->instance('request', $request);

    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderActiveFilterChips');

    // Must contain the translated label (not raw 'created')
    expect($html)->toContain((string) __('moontrail::ui.event_created'));
});

it('renderActiveFilterChips returns clear-all link when multiple filters active', function (): void {
    $request = request()->replace(['event' => 'deleted', 'log_name' => 'default']);
    app()->instance('request', $request);

    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderActiveFilterChips');

    expect($html)
        ->toContain('ms-al-filter-chip')
        ->toContain('ms-al-filter-clear-all')
        ->toContain((string) __('moontrail::ui.filter_clear_all'));
});

// ─── Accessibility attributes in timeline ─────────────────────────────────

it('timeline renders role=list on version container', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('role="list"');
});

it('timeline renders role=listitem on each version entry', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('role="listitem"');
});

it('timeline renders aria-expanded on diff toggle button', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('aria-expanded');
});

it('timeline renders datetime attribute on time element', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('datetime=');
});

it('timeline renders aria-live on diff panel region', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)->toContain('aria-live');
});

it('timeline wraps rollback modal in role dialog', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);

    $admin = TestAdmin::query()->create([
        'name'  => 'Dialog Admin',
        'email' => 'dialog-admin@example.test',
    ]);

    $guard = MoonShineAuth::getGuard();
    $guard->setUser($admin);

    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $resource = app(TestPostResource::class);
    $resource->setItem($post);

    $component = ActivityTimeline::make('History', $resource);
    $html = (string) $component->render();

    expect($html)
        ->toContain('role="dialog"')
        ->toContain('aria-modal="true"')
        ->toContain('aria-labelledby="ms-al-rollback-title"');
});

// ─── Accessibility attributes in diff viewer ──────────────────────────────

it('diff viewer table contains scope=col on th elements', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    $post->update(['name' => 'B']);

    $versions = ModelVersion::query()
        ->where('versionable_type', $post->getMorphClass())
        ->where('versionable_id', $post->getKey())
        ->with('author')
        ->latest('version')
        ->get();

    $updatedVersion = $versions->firstWhere('event', 'updated');

    if ($updatedVersion === null || $updatedVersion->activity_id === null) {
        $this->markTestSkipped('Need activity_id for diff viewer test');
    }

    $activity = Activity::query()->find($updatedVersion->activity_id);

    if ($activity === null) {
        $this->markTestSkipped('Activity record not found');
    }

    $changes = DiffComputer::fromActivity(
        app(ActivityRecordFactory::class)->fromModel($activity),
    );
    $html = (string) view('moontrail::components.diff-viewer', [
        'changes' => $changes,
        'compact' => false,
    ])->render();

    expect($html)->toContain('scope="col"');
});

it('renderInlineFilters renders theme button classes and localized text', function (): void {
    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderInlineFilters');

    expect($html)
        ->toContain('btn btn-primary')
        ->toContain((string) __('moontrail::ui.filter'))
        ->toContain((string) __('moontrail::ui.filter_reset'));
});

it('renders active filter chip with localized remove label', function (): void {
    $request = request()->replace(['event' => 'created']);
    app()->instance('request', $request);

    $page = app(MoonTrailIndexPage::class);

    /** @var string $html */
    $html = callProtected($page, 'renderActiveFilterChips');

    expect($html)
        ->toContain('aria-label="' . __('moontrail::ui.filter_remove') . '"')
        ->toContain('title="' . __('moontrail::ui.filter_remove') . '"');
});

it('topLayer wraps kpi, filters and chips in one space-elements container', function (): void {
    $page = app(MoonTrailIndexPage::class);
    $page->setResource(app(MoonTrailResource::class));
    $layer = callProtected($page, 'topLayer');

    expect($layer)->not->toBeEmpty();

    $link = $layer[0];
    $wrapper = $layer[1];

    expect((string) $link->render())->toContain('rel="stylesheet"')
        ->and($wrapper)->toBeInstanceOf(Div::class)
        ->and((string) $wrapper->getAttribute('class'))->toContain('space-elements');
});
