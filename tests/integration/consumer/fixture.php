<?php

declare(strict_types=1);

use App\Models\ConsumerSubject;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\NullActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Support\ActivityRuntime;

require '/work/app/vendor/autoload.php';
$app = require '/work/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
function fixtureCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$expectedDriver = $argv[2] ?? 'database';
$expectedAdapter = $argv[3] ?? 'headless';
fixtureCheck(DB::getDefaultConnection() === 'sqlite' && DB::connection()->getDriverName() === 'sqlite'
    && DB::connection()->getDatabaseName() === '/work/app/database/consumer.sqlite', 'Unexpected actual storage; refusing fixture writes.');
$runtime = $app->make(ActivityRuntime::class);
fixtureCheck(config('moontrail.ui_adapter') === $expectedAdapter && $runtime->resolvedDriver === $expectedDriver, 'Actual adapter/backend did not match lane.');
$queryClass = match ($expectedDriver) {
    'database' => DatabaseActivityQuery::class,
    'spatie'   => SpatieActivityQuery::class,
    'none'     => NullActivityQuery::class,
    default    => throw new RuntimeException('Unexpected driver.'),
};
fixtureCheck($app->make(ActivityQueryContract::class)::class === $queryClass, 'Actual selected query backend mismatch/DTO fallback.');

if ($expectedAdapter === 'headless') {
    fixtureCheck(! app('router')->has('moonshine.moontrail.version.diff')
        && ! array_key_exists('moontrail-moonshine', app('view')->getFinder()->getHints()), 'Headless unexpectedly registered optional MoonShine UI.');
}

if (($argv[1] ?? '') === 'preflight') {
    file_put_contents('/work/preflight.passed', 'PASS');
    exit(0);
}
fixtureCheck(($argv[1] ?? '') === 'seed', 'Unrecognized fixture action.');
User::query()->firstOrCreate(['email' => 'probe@example.test'], ['name' => 'Synthetic scope actor', 'password' => Hash::make('unused-synthetic-password')]);
$previous = ConsumerSubject::query()->latest('id')->first();

if ($previous !== null) {
    fixtureCheck($previous->latestVersion()->firstOrFail()->activity === null, 'Prior backend activity rebound across restart.');
}
DB::enableQueryLog();
$subject = ConsumerSubject::query()->create(['name' => 'first', 'amount' => '12.50', 'private_token' => 'SYNTHETIC_PROTECTED_ONLY']);
$subject->update(['name' => 'second', 'amount' => '13.75']);
fixtureCheck($subject->currentVersionNumber() === 2, 'Observed version append failed.');
$version = $subject->latestVersion()->firstOrFail();
fixtureCheck(($version->activity?->getKey() !== null) === ($expectedDriver !== 'none') && $version->snapshot['name'] === 'second', 'Verified activity or snapshot mismatch.');

if ($expectedDriver === 'none') {
    foreach (DB::getQueryLog() as $query) {
        fixtureCheck(! preg_match('/["` ](?:moontrail_activity_log|activity_log)["` ]/i', $query['query']), 'None backend queried activity storage.');
    }
} else {
    $activityModel = $runtime->activityModel;
    fixtureCheck($activityModel::query()->count() === 2, 'Observed activity append failed.');
    fixtureCheck(! str_contains((string) json_encode(DB::table((new $activityModel)->getTable())->pluck('properties')), 'SYNTHETIC_PROTECTED_ONLY'), 'Protected field leaked to stored activity.');
}
DB::disableQueryLog();
fixtureCheck(! array_key_exists('private_token', $version->snapshot)
    && ! str_contains((string) json_encode(DB::table('model_versions')->pluck('snapshot')), 'SYNTHETIC_PROTECTED_ONLY'), 'Protected field leaked to stored version.');
fixtureCheck($subject->fresh()->private_token === 'SYNTHETIC_PROTECTED_ONLY', 'Synthetic subject changed unexpectedly.');
file_put_contents('/work/seed.passed', 'PASS');
printf("PASS actual Eloquent versions, %s backend, raw protected omission and exact activity association\n", $expectedDriver);
