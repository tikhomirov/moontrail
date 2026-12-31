<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Exceptions\ModelVersionNotFoundException;
use MoonShine\MoonTrail\Exceptions\NoChangesToRollbackException;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Exceptions\RollbackDeniedException;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Versioning\RollbackAuthorizationResolver;
use MoonShine\Support\Enums\ToastType;
use Throwable;

final readonly class RollbackController
{
    public function __construct(
        private ConfirmedRollbackContract $rollbackService,
        private RollbackAuthorizationResolver $authorization,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        try {
            $modelVersionId = (int) $request->integer('modelVersion');

            $records = app(RecordAuthorizationResolver::class);
            $modelVersion = $records->version($modelVersionId);
            $model = $records->subject($modelVersion->versionable_type, $modelVersion->versionable_id);

            $this->authorization->authorize($model);

            $confirmation = $request->input('confirmation');
            $this->rollbackService->confirm($modelVersionId, is_string($confirmation) ? $confirmation : '', $model);

            toast(
                message: (string) __('moontrail::ui.rollback_success'),
                type: ToastType::SUCCESS,
            );

            return redirect()->back();
        } catch (AuthorizationException|RollbackDeniedException|ModelNotFoundException) {
            abort(404);
        } catch (ValidationException|ModelVersionNotFoundException|RollbackCancelledException|NoChangesToRollbackException $e) {
            $message = $e instanceof RollbackCancelledException
                ? (string) __('moontrail::ui.rollback_error_cancelled')
                : (string) __('moontrail::ui.rollback_error_validation');

            toast(message: $message, type: ToastType::ERROR);

            abort(422, $message);
        } catch (RollbackConflictException) {
            toast(
                message: (string) __('moontrail::ui.rollback_error_conflict'),
                type: ToastType::ERROR,
            );

            abort(409, (string) __('moontrail::ui.rollback_error_conflict'));
        } catch (Throwable $exception) {
            app(MoonTrailLogger::class)->error('rollback_failed', ['exception' => $exception::class]);

            toast(
                message: (string) __('moontrail::ui.rollback_error_unexpected'),
                type: ToastType::ERROR,
            );

            abort(500, (string) __('moontrail::ui.rollback_error_unexpected'));
        }
    }

    public function preview(Request $request): JsonResponse
    {
        try {
            $token = $this->rollbackService->issue((int) $request->integer('modelVersion'));

            return response()->json(['confirmation' => $token])->header('Cache-Control', 'no-store');
        } catch (AuthorizationException|RollbackDeniedException|ModelNotFoundException) {
            abort(404);
        } catch (Throwable) {
            abort(409, (string) __('moontrail::ui.rollback_error_conflict'));
        }
    }
}
