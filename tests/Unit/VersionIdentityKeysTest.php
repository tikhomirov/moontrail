<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Versioning\VersionIdentity;

final class IdentityTextModel extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';
}

final class IdentityNumericModel extends Model {}

it('accepts exact decimal and Laravel generated UUID and ULID identities without rewriting them', function (): void {
    foreach ([0, 1, PHP_INT_MAX, '123', (string) Str::uuid(), (string) Str::uuid7(), (string) Str::ulid()] as $key) {
        expect(VersionIdentity::canonicalKey($key))->toBe((string) $key);
    }
});

it('rejects invalid and noncanonical identity representations', function (mixed $key): void {
    expect(fn (): string => VersionIdentity::canonicalKey($key))->toThrow(RuntimeException::class);
})->with([
    -1, 1.0, true, null, '', ' 1', '01', '+1', '1e2', '9223372036854775808',
    '550E8400-E29B-41D4-A716-446655440000', '550e8400e29b41d4a716446655440000',
    '550e8400-e29b-41d4-a716-44665544000z', '01arz3ndektsv4rrffq69g5fav',
    '81ARZ3NDEKTSV4RRFFQ69G5FAV', '01ARZ3NDEKTSV4RRFFQ69G5FAI',
]);

it('checks raw model key and declared Eloquent key semantics before identity conversion', function (): void {
    $uuid = '550e8400-e29b-41d4-a716-446655440000';
    $text = (new IdentityTextModel)->setRawAttributes(['id' => $uuid], true);
    expect(VersionIdentity::for($text, false)->key)->toBe($uuid);
    $numeric = (new IdentityNumericModel)->setRawAttributes(['id' => $uuid], true);
    expect(fn (): VersionIdentity => VersionIdentity::for($numeric, false))->toThrow(RuntimeException::class);
    $numeric->setRawAttributes(['id' => '01'], true);
    expect(fn (): VersionIdentity => VersionIdentity::for($numeric, false))->toThrow(RuntimeException::class);
    $numeric->setRawAttributes(['id' => '123'], true);
    expect(VersionIdentity::for($numeric, false)->key)->toBe('123');
});

it('rejects incompatible old numeric activity and version storage before writes', function (): void {
    // Explicit old schema fixture: current migrations now widen the owned storage.
    Schema::table('model_versions', static function (Blueprint $table): void {
        $table->unsignedBigInteger('versionable_id')->change();
    });
    Schema::table('moontrail_activity_log', static function (Blueprint $table): void {
        $table->unsignedBigInteger('subject_id')->nullable()->change();
        $table->unsignedBigInteger('model_id')->change();
    });
    $id = (string) Str::uuid();
    $model = (new IdentityTextModel)->setRawAttributes(['id' => $id], true);
    expect(fn (): ActivityWriteResult => (new DatabaseActivityLogger)->write($model, 'created'))->toThrow(RuntimeException::class, 'Audit identity storage schema is incompatible.')
        ->and(fn (): ActivityWriteResult => (new SpatieActivityLogger)->write($model, 'created'))->toThrow(RuntimeException::class, 'Audit identity storage schema is incompatible.')
        ->and(DB::table('moontrail_activity_log')->count())->toBe(0)
        ->and(DB::table('activity_log')->count())->toBe(0);
    expect(fn () => app(VersionManagerContract::class)->createVersion($model, 'created'))->toThrow(RuntimeException::class, 'Audit identity storage schema is incompatible.')
        ->and(DB::table('moontrail_version_ledger')->count())->toBe(0)
        ->and(DB::table('model_versions')->count())->toBe(0);
});
