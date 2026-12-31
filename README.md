# MoonTrail

![MoonTrail — Version history for Laravel](resources/assets/moontrail-banner.jpg)

[Русский](README.ru.md) · [Reference](GUIDE.md) · [Packagist](https://packagist.org/packages/tikhomirov/moontrail) · [Changelog](CHANGELOG.md)

**Track Eloquent changes, compare versions and restore a previous state.** If an editor overwrites a post, you can see which fields changed and restore the earlier values. The restore becomes a new version, so the intervening edits stay in the history.

![Compare post versions in Livewire](resources/assets/en-history.png)

<details>
<summary>Preview the rollback confirmation</summary>

![Preview the rollback confirmation](resources/assets/en-rollback.png)

</details>

## Quick start

In a Laravel app with a `posts` table and a `title` column, install MoonTrail and run the migrations. Review pending migrations first on an existing database.

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

Add the trait and method to your existing model. The trait records snapshots. The method also enables activity rows. Omit it if you only need versions or already log these events.

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;

class Post extends Model
{
    use HasMoonTrailVersioning;

    protected $fillable = ['title'];

    public function shouldMoonTrailLogActivity(): bool
    {
        return true;
    }
}
```

Try this in a local Tinker session

```php
$post = App\Models\Post::create(['title' => 'Draft']);
$post->update(['title' => 'Published']);

$post->currentVersionNumber(); // 2
$post->versions()->first()->snapshot['title']; // Published
$post->versions()->where('version', 1)->first()->snapshot['title']; // Draft
```

## MoonShine, Livewire, or headless UI

The default is headless. MoonTrail requires PHP 8.2+ and Illuminate Support 11–13. Your Laravel version may require newer PHP. No admin panel or external logger is required.

| Goal | Setup |
| --- | --- |
| Use your own UI or jobs | Keep `headless` and read `$post->versions` |
| Show a history tab in MoonShine | Install MoonShine 4.8+ or 5.x, select `moonshine` and add `WithMoonTrailTab` to the resource |
| Embed a timeline in Blade | Install Livewire 3 and select `livewire` |

Publish settings with `php artisan vendor:publish --tag=moontrail-config` and set `ui_adapter` in `config/moontrail.php`. The default logger uses Spatie Activitylog if installed and MoonTrail’s database table otherwise.

**Before enabling restores**, authorize access per record and pass the version the user reviewed. Bulk query updates skip Eloquent events. Check sensitive fields in both snapshots and activity rows.

## Set up with a coding agent

With Laravel Boost, run `php artisan boost:install` and select the MoonTrail skill when prompted. Without Boost, give your agent the [integration instructions](resources/boost/skills/moontrail-integration/SKILL.md) and a specific request.

> Integrate MoonTrail for Post in this app. Reuse existing logging and permissions. Test history, sensitive fields and denied access on an isolated database. Leave production migrations pending.

[Rollback](GUIDE.md#rollbackservice) · [Performance](GUIDE.md#performance-on-large-tables) · [Troubleshooting](GUIDE.md#troubleshooting) · [Issues](https://github.com/tikhomirov/moontrail/issues) · [MIT](LICENSE.md)

Upgrading from the former package name? Review the [strict breaking rename](GUIDE.md#rebranding-migration-notes).
