<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Feature;

use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Log;
use MoonShine\MoonTrail\MoonTrailServiceProvider;
use MoonShine\MoonTrail\Support\MoonShineUiSupport;
use MoonShine\MoonTrail\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class MoonShineAdapterCompatibilityTest extends TestCase
{
    private int $metadataReads = 0;

    public static function unsupportedVersions(): array
    {
        return [
            'unsupported 4.8' => ['4.8.0.0'],
            'previous patch'  => ['4.18.1.0'],
            'prerelease'      => ['4.18.2.0-RC1'],
            'unsupported 6'   => ['6.0.0.0'],
            'unknown'         => [null],
            'branch'          => ['dev-master'],
            'malformed'       => ['4.18.2.0-bogus'],
        ];
    }

    public static function supportedVersions(): array
    {
        return [
            'patched 4'         => ['4.18.2.0'],
            'stable 5'          => ['5.0.0.0'],
            'stable 5.1'        => ['5.1.0.0'],
            'dev fixture alias' => ['5.9999999.9999999.9999999-dev'],
        ];
    }

    #[DataProvider('unsupportedVersions')]
    public function test_explicit_unsupported_adapter_denied_before_ui_registration(?string $version): void
    {
        $this->metadata($version);
        $this->assertNoMoonShinePackageUi();
        config()->set('moontrail.ui_adapter', 'moonshine');
        $provider = $this->rebootProvider();

        try {
            $provider->boot();
            self::fail('Unsupported selected MoonShine adapter booted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('^4.18.2 or ^5.0', $exception->getMessage());
            self::assertStringContainsString('headless', $exception->getMessage());
        }
        self::assertSame(1, $this->metadataReads);
        $this->assertNoMoonShinePackageUi();
    }

    #[DataProvider('unsupportedVersions')]
    public function test_unsupported_legacy_config_remains_headless(?string $version): void
    {
        $this->metadata($version);
        $legacy = config('moontrail');
        unset($legacy['ui_adapter']);
        config()->set('moontrail', $legacy);
        Log::spy();
        $this->rebootProvider()->boot();
        self::assertSame('headless', config('moontrail.ui_adapter'));
        self::assertSame(1, $this->metadataReads);
        $this->assertNoMoonShinePackageUi();
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'headless'))->once();
    }

    public function test_fresh_no_published_config_stays_headless_without_version_lookup(): void
    {
        $this->metadata('5.1.0.0');
        $items = config()->all();
        unset($items['moontrail']);
        app()->instance('config', new Repository($items));
        $this->rebootProvider()->boot();
        self::assertSame('headless', config('moontrail.ui_adapter'));
        self::assertSame(0, $this->metadataReads);
        $this->assertNoMoonShinePackageUi();
    }

    public function test_explicit_headless_does_not_inspect_optional_package(): void
    {
        $this->metadata('4.8.0.0');
        $this->rebootProvider()->boot();
        self::assertSame('headless', config('moontrail.ui_adapter'));
        self::assertSame(0, $this->metadataReads);
        $this->assertNoMoonShinePackageUi();
    }

    #[DataProvider('supportedVersions')]
    public function test_supported_legacy_config_preserves_moonshine(string $version): void
    {
        $this->metadata($version);
        $legacy = config('moontrail');
        unset($legacy['ui_adapter']);
        config()->set('moontrail', $legacy);
        $this->rebootProvider()->boot();
        self::assertSame('moonshine', config('moontrail.ui_adapter'));
        self::assertSame(2, $this->metadataReads);
        self::assertArrayHasKey('moontrail-moonshine', app('view')->getFinder()->getHints());
    }

    protected function uiAdapter(): string
    {
        return 'headless';
    }

    private function metadata(?string $version): void
    {
        // Actual package classes are the installed supported test version. Only
        // trusted synthetic Composer metadata is varied; no vulnerable UI loaded.
        app()->instance(MoonShineUiSupport::class, new MoonShineUiSupport(function () use ($version): ?string {
            $this->metadataReads++;

            return $version;
        }));
    }

    private function rebootProvider(): MoonTrailServiceProvider
    {
        $provider = new MoonTrailServiceProvider(app());
        $provider->register();

        return $provider;
    }

    private function assertNoMoonShinePackageUi(): void
    {
        self::assertFalse(app('router')->has('moonshine.moontrail.version.diff'));
        self::assertArrayNotHasKey('moontrail-moonshine', app('view')->getFinder()->getHints());
    }
}
