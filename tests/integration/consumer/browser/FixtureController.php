<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ConsumerSubject;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Exceptions\NoChangesToRollbackException;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Exceptions\RollbackDeniedException;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\ActivityRuntime;

use const JSON_THROW_ON_ERROR;

final class FixtureController
{
    public function login(Request $request): Redirector|RedirectResponse
    {
        abort_unless(Auth::attempt($request->only(['email', 'password'])), 403);
        $request->session()->regenerate();

        return redirect('/q1c/ui');
    }

    public function state()
    {
        abort_unless(Auth::user()->email === 'admin@example.test', 403);
        $a = ConsumerSubject::query()->findOrFail(1);
        $b = ConsumerSubject::query()->findOrFail(2);
        $first = $a->versions()->where('version', 1)->firstOrFail();
        $latest = $a->latestVersion()->firstOrFail();
        $seed = json_decode(file_get_contents('/work/seed.json'), true, 512, JSON_THROW_ON_ERROR);
        $table = (new (app(ActivityRuntime::class)->activityModel))->getTable();
        $raw = DB::table($table)->where('id', '<>', $seed['legacy_id'])->pluck('properties');
        $snapshots = DB::table('model_versions')->where('id', '<>', $seed['legacy_version'])->pluck('snapshot');
        $state = ['name'       => $a->name, 'version' => $a->currentVersionNumber(), 'version_id' => $first->id,
            'wrong_version_id' => $b->latestVersion()->firstOrFail()->id, 'activity_id' => $first->activity_id,
            'legacy_id'        => $seed['legacy_id'], 'legacy_version_id' => $seed['legacy_version'],
            'rollback'         => $latest->is_rollback, 'rollback_to' => $latest->rollback_to_version,
            'verified_link'    => $first->activity !== null && ($latest->is_rollback ? $latest->activity === null
                && $latest->activity_id === null && (new ActivityProvenance)->status($latest) === ActivityWriteStatus::NotRequested
                && $a->versions()->where('version', $latest->version - 1)->firstOrFail()->activity !== null : true),
            'activity_count'      => DB::table($table)->where('subject_type', $a->getMorphClass())->where('subject_id', $a->getKey())->count(),
            'version_count'       => $a->versions()->count(),
            'consumed_count'      => DB::table('moontrail_rollback_consumptions')->count(),
            'protected_unchanged' => $a->private_token === 'Q1C_PRIVATE_CURRENT',
            'legacy_preserved'    => str_contains((string) DB::table($table)->where('id', $seed['legacy_id'])->value('properties'), 'Q1C_LEGACY_ACTIVITY_PRIVATE') && str_contains((string) DB::table('model_versions')->where('id', $seed['legacy_version'])->value('snapshot'), 'Q1C_LEGACY_SNAPSHOT_PRIVATE'),
            'new_raw_clean'       => ! preg_match('/Q1C_(?:PRIVATE_|DENIED_PRIVATE)/', json_encode($raw)) && ! preg_match('/Q1C_(?:PRIVATE_|DENIED_PRIVATE)/', json_encode($snapshots)),
            'config_cached'       => app()->configurationIsCached(), 'routes_cached' => app()->routesAreCached(),
            'headless'            => config('moontrail.ui_adapter') === 'headless', 'csrf' => csrf_token()];

        if (config('moontrail.ui_adapter') === 'moonshine') {
            $resource = app(MoonTrailResource::class);
            $state['index'] = $resource->getIndexPageUrl();
            $state['detail'] = $resource->getDetailPageUrl($first->activity_id);
            $state['legacy_detail'] = $resource->getDetailPageUrl($seed['legacy_id']);
        }

        return response()->json($state);
    }

    public function flag(Request $request)
    {
        abort_unless(Auth::user()->email === 'admin@example.test', 403);
        $name = $request->string('name')->toString();
        abort_unless(in_array($name, ['deny_admin', 'no_policy', 'missing_rules', 'isolated'], true), 422);
        DB::table('fixture_flags')->where('id', 1)->update([$name => $request->boolean('value')]);

        return response()->noContent();
    }

    public function mutate()
    {
        abort_unless(Auth::user()->email === 'admin@example.test', 403);
        ConsumerSubject::query()->findOrFail(1)->update(['name' => 'Changed-after-preview']);

        return response()->noContent();
    }

    public function renderRecheck()
    {
        abort_unless(config('moontrail.ui_adapter') === 'moonshine' && Auth::user()->email === 'admin@example.test', 403);
        $subject = ConsumerSubject::query()->findOrFail(1);
        $component = ActivityTimeline::make('Synthetic history')->setVersions($subject->versions()->latest('version')->get()->all(), $subject);
        abort_unless(str_contains((string) $component->render(), 'ms-al-btn-rollback'), 500);
        DB::table('fixture_flags')->where('id', 1)->update(['deny_admin' => true]);

        try {
            // Same instance and request: a fresh render must not reuse allowed metadata.
            $component->render();
            abort(500, 'Reused timeline accepted revoked subject.');
        } catch (AuthorizationException) {
            return response()->json(['revoked' => true, 'cache_flush_available' => method_exists($component, 'flushRenderCache')]);
        } finally {
            DB::table('fixture_flags')->where('id', 1)->update(['deny_admin' => false]);
        }
    }

    public function timeline(string $id): Factory|View
    {
        abort_unless(config('moontrail.ui_adapter') === 'livewire', 404);

        return view('q1c-timeline', ['subjectId' => $id]);
    }

    public function headless(Request $request, string $action)
    {
        abort_unless(config('moontrail.ui_adapter') === 'headless', 404);
        $contract = app(ConfirmedRollbackContract::class);
        $context = $request->boolean('omit_context') ? null : $request->session()->getId();

        try {
            if ($action === 'preview') {
                return response()->json(['confirmation' => $contract->issue($request->integer('modelVersion'), null, $context)]);
            }
            abort_unless($action === 'confirm', 404);
            $contract->confirm($request->integer('modelVersion'), $request->string('confirmation')->toString(), null, $context);

            return response()->noContent();
        } catch (AuthorizationException|ModelNotFoundException|RollbackDeniedException) {
            abort(404);
        } catch (RollbackConflictException) {
            abort(409);
        } catch (ValidationException|RollbackCancelledException|NoChangesToRollbackException) {
            abort(422);
        }
    }
}
