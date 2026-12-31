<?php

declare(strict_types=1);

use Brick\Math\BigDecimal;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Traits\HasMoonTrail;

require getcwd() . '/vendor/autoload.php';

final class RuntimeConsumerSubject extends Model
{
    use HasMoonTrail;

    protected $table = 'consumer_subjects';

    protected $fillable = ['name', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];
}

function consumerCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

foreach (['moonshine/moonshine', 'livewire/livewire', 'spatie/laravel-activitylog', 'orchestra/testbench', 'pestphp/pest'] as $optional) {
    consumerCheck(! InstalledVersions::isInstalled($optional), 'Unexpected optional/dev package: ' . $optional);
}
consumerCheck(BigDecimal::of('12.50')->isEqualTo(BigDecimal::of('12.5')), 'Brick decimal equality failed.');
consumerCheck(! BigDecimal::of('9007199254740993.01')->isEqualTo(BigDecimal::of('9007199254740993.02')), 'Brick decimal precision lost.');

$root = getcwd();

foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'database', 'config', 'resources/views', 'app'] as $directory) {
    mkdir($root . '/' . $directory, 0700, true);
}
touch($root . '/database/consumer.sqlite');
file_put_contents($root . '/bootstrap/providers.php', '<?php return [];');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $root . '/database/consumer.sqlite';
$_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'array';
$_ENV['SESSION_DRIVER'] = $_SERVER['SESSION_DRIVER'] = 'array';

// A real minimal Laravel app, using Composer package discovery rather than
// Testbench or manually registering MoonTrail's provider.
$app = Application::configure(basePath: $root)->withExceptions()->create();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
consumerCheck(config('moontrail.ui_adapter') === 'headless', 'Package discovery/headless defaults failed.');
consumerCheck($app->make(ActivityRuntime::class)->resolvedDriver === 'database', 'Auto native backend not selected.');
consumerCheck(DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === $root . '/database/consumer.sqlite', 'Unexpected database; refusing migration.');
consumerCheck($kernel->call('migrate', ['--force' => true]) === 0, 'Package migration failed: ' . $kernel->output());

Schema::create('consumer_subjects', static function (Blueprint $table): void {
    $table->id();
    $table->string('name');
    $table->decimal('amount', 20, 2);
    $table->timestamps();
});
$subject = RuntimeConsumerSubject::query()->create(['name' => 'first', 'amount' => '12.50']);
$subject->update(['name' => 'second', 'amount' => '13.75']);
consumerCheck($subject->currentVersionNumber() === 2, 'Observed version append failed.');
consumerCheck(MoonTrailActivity::query()->count() === 2, 'Observed native activity append failed.');
$version = $subject->latestVersion()->firstOrFail();
consumerCheck($version->activity?->getKey() !== null, 'Verified version activity link failed.');
consumerCheck($version->snapshot['name'] === 'second', 'Version snapshot mismatch.');
consumerCheck($kernel->call('view:cache') === 0, 'Headless view compilation failed: ' . $kernel->output());

printf("PASS runtime-only Laravel %s; Brick %s; actual PHP %s; no optional/development dependencies\n", $app->version(), InstalledVersions::getPrettyVersion('brick/math'), PHP_VERSION);

file_put_contents($root . '/probe.passed', 'PASS');
