<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use MoonShine\MoonTrail\Support\SensitiveDataPolicy;

beforeEach(function (): void {
    config()->set('moontrail.ui.hidden_fields', ['prefs.private', 'hidden']);
    config()->set('moontrail.sensitive_hide', ['email']);
    config()->set('moontrail.ui.masked_fields', ['secret', 'token', 'hidden']);
});

final class PrivacyCastFixture extends Model
{
    protected $casts = ['prefs' => 'array', 'opaque' => 'encrypted:array', 'other' => 'array'];

    protected $hidden = ['modelHidden'];

    public function getVersionExcludedFields(): array
    {
        return ['versionOnly'];
    }
}

it('matches nested dotted and literal keys case insensitively with union and version-only exclusion', function (): void {
    $model = new PrivacyCastFixture;
    $values = [
        'prefs'         => '{"Private":"private marker","safe":"safe sibling","nullable":null}',
        'prefs.PRIVATE' => 'literal secret',
        'MODELHIDDEN'   => 'model hidden',
        'Email'         => 'email hidden',
        'secret'        => 'masked',
        'Hidden'        => 'hidden wins',
        'versionOnly'   => 'activity only',
        'opaque'        => 'encrypted custom value',
        'plain'         => ['SECRET' => 'nested secret', 'safe' => null],
        'nonfinite'     => INF,
        'unrelated'     => 'ordinary',
    ];
    $expected = [
        'prefs'       => ['safe' => 'safe sibling', 'nullable' => null],
        'versionOnly' => 'activity only',
        'plain'       => ['safe' => null],
        'unrelated'   => 'ordinary',
    ];
    expect(SensitiveDataPolicy::for($model)->sanitize($values))->toBe($expected);
    unset($expected['versionOnly']);
    expect(SensitiveDataPolicy::for($model, version: true)->sanitize($values))->toBe($expected);
});

it('does not reindex lists or decode arbitrary text and denies ambiguous protected branches', function (): void {
    $model = new PrivacyCastFixture;
    expect(SensitiveDataPolicy::for($model)->sanitize([
        'prefs'    => 'not proven JSON',
        'other'    => '[{"secret":"x","safe":1},{"safe":2}]',
        'list'     => [new stdClass, 'safe'],
        'sparse'   => [2 => 'two', 4 => 'four'],
        'plain'    => '{"secret":"not parsed as arbitrary text"}',
        'scalar'   => null,
        'resource' => fopen('php://memory', 'r+'),
    ]))->toBe([
        'other'  => [['safe' => 1], ['safe' => 2]],
        'sparse' => [2 => 'two', 4 => 'four'],
        'plain'  => '{"secret":"not parsed as arbitrary text"}',
        'scalar' => null,
    ]);
    expect(SensitiveDataPolicy::for($model)->sanitize(['prefs' => ['private' => 'hidden']]))->toBe([]);
});

it('rejects malformed configuration and bounds nesting and payloads without raw values', function (): void {
    foreach ([null, 'secret', [1], ['foo..bar'], ['']] as $invalid) {
        config()->set('moontrail.ui.masked_fields', $invalid);
        expect(fn (): array => SensitiveDataPolicy::for()->sanitize(['name' => 'safe']))->toThrow(PrivacyPolicyException::class);
    }
    config()->set('moontrail.ui.masked_fields', []);
    $deep = ['safe' => 'value'];
    for ($i = 0; $i < 20; $i++) {
        $deep = ['nested' => $deep];
    }
    expect(fn (): array => SensitiveDataPolicy::for()->sanitize($deep))->toThrow(PrivacyPolicyException::class);
    expect(fn (): array => SensitiveDataPolicy::for()->sanitize(['huge' => str_repeat('a', 1048577)]))->toThrow(PrivacyPolicyException::class);
});

it('matches mixed dotted literals and indexed paths conservatively and bounds UTF8 bytes', function (): void {
    config()->set('moontrail.ui.hidden_fields', ['prefs.private.secret']);
    $policy = SensitiveDataPolicy::for();
    expect($policy->sanitize(['prefs' => [['private.secret' => 'SECRET', 'safe' => 'ok'], ['private' => ['secret' => 'SECRET', 'safe' => 'ok']]]]))
        ->toBe(['prefs' => [['safe' => 'ok'], ['private' => ['safe' => 'ok']]]]);
    expect(fn (): array => $policy->sanitize(['huge' => str_repeat('я', 524289)]))->toThrow(PrivacyPolicyException::class);
});

it('omits any flattened descendant of a protected ancestor and keeps distinct safe siblings', function (): void {
    $policy = SensitiveDataPolicy::for();
    expect($policy->sanitize([
        'Prefs.PRIVATE.Child'     => 'PROTECTED_ONE',
        'credentials.token.value' => 'PROTECTED_TWO',
        'prefs'                   => ['private.child' => 'PROTECTED_THREE', 'safe' => null, 'nested' => ['TOKEN.value' => 'PROTECTED_FOUR', 'other' => true]],
        'items'                   => [['Credentials.Token.Value' => 'PROTECTED_FIVE', 'safe' => 1], ['safe' => 2]],
        'safe.tokenized.value'    => 'safe literal sibling',
        'prefs.privateish.child'  => 'safe prefix sibling',
    ]))->toBe([
        'prefs'                  => ['safe' => null, 'nested' => ['other' => true]],
        'items'                  => [['safe' => 1], ['safe' => 2]],
        'safe.tokenized.value'   => 'safe literal sibling',
        'prefs.privateish.child' => 'safe prefix sibling',
    ]);
});
