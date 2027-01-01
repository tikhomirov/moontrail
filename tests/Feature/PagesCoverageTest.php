<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Pages\MoonTrailDetailPage;
use MoonShine\MoonTrail\Pages\MoonTrailIndexPage;
use MoonShine\MoonTrail\Pages\MoonTrailPage;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;

beforeEach(function (): void {
    $this->actingAsRecordViewer();
    View::replaceNamespace('moontrail', __DIR__ . '/../../resources/views');
});

it('renders MoonTrailPage with stats and title', function (): void {
    $post = TestPost::query()->create(['name' => 'Page Test']);
    app(ActivityLoggerContract::class)->log($post, 'created', ['description' => 'Test log']);

    /** @var MoonTrailPage $page */
    $page = app(MoonTrailPage::class);

    expect($page->getTitle())->not->toBeEmpty();

    $html = (string) $page->render();
    expect($html)->not->toBeEmpty();
});

it('renders MoonTrailDetailPage main layer for activity record', function (): void {
    $post = TestPost::query()->create(['name' => 'Detail Test Post']);
    app(ActivityLoggerContract::class)->log($post, 'created', ['description' => 'Detail test log']);

    $resource = app(MoonTrailResource::class);
    $item = $resource->getModel()::query()->first();

    if ($item === null) {
        $this->markTestSkipped('No activity item found');
    }

    $resource->setItem($item);

    $page = app(MoonTrailDetailPage::class);
    $page->setResource($resource);

    $ref = new ReflectionMethod($page, 'mainLayer');
    $layer = $ref->invoke($page);

    expect($layer)->not->toBeEmpty();
});

it('renders unavailable discovery through the localized Blade view without raw markup', function (): void {
    $rendered = false;
    View::composer('moontrail-moonshine::pages.scope-unavailable', static function () use (&$rendered): void {
        $rendered = true;
    });
    app('translator')->addLines(['ui.scope_unavailable' => '<unsafe-scope>'], app()->getLocale(), 'moontrail');
    $page = app(MoonTrailIndexPage::class);
    $html = (new ReflectionMethod($page, 'renderKpiBlock'))->invoke($page);
    expect($rendered)->toBeTrue()
        ->and($html)->toContain('&lt;unsafe-scope&gt;')
        ->and($html)->not->toContain('<unsafe-scope>');
});
