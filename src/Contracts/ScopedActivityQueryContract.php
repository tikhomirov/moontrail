<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Explicit host opt-in to package-owned scoped Eloquent discovery queries.
 * modelClass() must expose canonical id/subject_type/subject_id/log_name/event/description/created_at.
 * Raw paginate/stats/distinctValues/find remain trusted host APIs.
 *
 * @template TActivity of Model
 *
 * @extends ActivityQueryContract<TActivity>
 */
interface ScopedActivityQueryContract extends ActivityQueryContract {}
