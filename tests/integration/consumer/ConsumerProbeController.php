<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ConsumerSubject;
use Illuminate\Http\JsonResponse;
use MoonShine\MoonTrail\Support\ActivityRuntime;

// Test-only, localhost synthetic consumer fixture. Never ship this route in the package.
final class ConsumerProbeController
{
    public function __invoke(): JsonResponse
    {
        $subject = ConsumerSubject::query()->latest('id')->firstOrFail();
        $version = $subject->latestVersion()->firstOrFail();
        $runtime = app(ActivityRuntime::class);
        $activityModel = $runtime->activityModel;
        $count = $runtime->resolvedDriver === 'none' ? 0 : $activityModel::query()->count();

        return response()->json([
            'fixture'           => 'moontrail-dist-consumer',
            'headless'          => config('moontrail.ui_adapter') === 'headless',
            'driver'            => $runtime->resolvedDriver,
            'name'              => $subject->name,
            'version'           => $subject->currentVersionNumber(),
            'activity_count'    => $count,
            'verified_link'     => $version->activity?->getKey() !== null,
            'protected_omitted' => ! array_key_exists('private_token', $version->snapshot),
            'config_cached'     => app()->configurationIsCached(),
            'routes_cached'     => app()->routesAreCached(),
        ] + ConsumerAdapterSmoke::render($subject));
    }
}
