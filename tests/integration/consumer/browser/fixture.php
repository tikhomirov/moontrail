<?php

declare(strict_types=1);

use App\Models\ConsumerSubject;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Support\ActivityRuntime;

require '/work/app/vendor/autoload.php';
$app = require '/work/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== '/work/app/database/consumer.sqlite') {
    throw new RuntimeException('Unexpected fixture database.');
}
Schema::create('fixture_flags', static function (Blueprint $table): void {
    $table->id();

    foreach (['deny_admin', 'no_policy', 'missing_rules', 'isolated'] as $name) {
        $table->boolean($name)->default(false);
    }
});
DB::table('fixture_flags')->insert(['id' => 1]);
$adapter = config('moontrail.ui_adapter');

if ($adapter === 'moonshine') {
    $userClass = config('moonshine.auth.model');
    $roleTable = 'moonshine_user_roles';
    DB::table($roleTable)->insert(['id' => 2, 'name' => 'Denied']);
} else {
    $userClass = User::class;
}

foreach (['admin', 'denied'] as $index => $role) {
    $attributes = ['name' => ucfirst($role), 'email' => "$role@example.test", 'password' => Hash::make('synthetic-only-password')];

    if ($adapter === 'moonshine') {
        $attributes['moonshine_user_role_id'] = $index + 1;
    }
    $user = new $userClass;
    $user->forceFill($attributes)->save();
}
$subject = ConsumerSubject::query()->create(['name' => 'Original-Visible', 'amount' => '12.50', 'private_token' => 'Q1C_PRIVATE_OLD']);
$subject->update(['name' => 'Current-Visible', 'amount' => '13.75', 'private_token' => 'Q1C_PRIVATE_CURRENT']);
ConsumerSubject::query()->create(['name' => 'Q1C_DENIED_SUBJECT', 'amount' => '31.50', 'private_token' => 'Q1C_DENIED_PRIVATE']);
$legacy = app(VersionManagerContract::class)->createVersion($subject, 'updated');
$snapshot = $legacy->snapshot;
$snapshot['private_token'] = 'Q1C_LEGACY_SNAPSHOT_PRIVATE';
DB::table('model_versions')->where('id', $legacy->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
$runtime = app(ActivityRuntime::class);
$table = (new $runtime->activityModel)->getTable();
$values = ['subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(), 'event' => 'updated', 'log_name' => 'default',
    'description'         => 'Q1C_LEGACY_DESC_PRIVATE', 'properties' => json_encode(['old' => ['name' => 'LegacySafeOld', 'private_token' => 'Q1C_LEGACY_ACTIVITY_PRIVATE'], 'attributes' => ['name' => 'LegacySafeNew', 'private_token' => 'Q1C_LEGACY_ACTIVITY_PRIVATE']], JSON_THROW_ON_ERROR),
    'created_at'          => now(), 'updated_at' => now()];

if (Schema::hasColumn($table, 'model_type')) {
    $values['model_type'] = $subject->getMorphClass();
    $values['model_id'] = $subject->getKey();
}

if (! Schema::hasColumn($table, 'updated_at')) {
    unset($values['updated_at']);
}
$legacyId = DB::table($table)->insertGetId($values);

if ($subject->currentVersionNumber() !== 3 || $subject->versions()->where('version', 1)->firstOrFail()->activity === null) {
    throw new RuntimeException('Fixture missing verified history.');
}
file_put_contents('/work/seed.json', json_encode(['legacy_id' => $legacyId, 'legacy_version' => $legacy->id], JSON_THROW_ON_ERROR));
echo "PASS synthetic authorized and denied records, current/legacy history\n";
