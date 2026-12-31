# MoonTrail

![MoonTrail — Version history for Laravel](resources/assets/moontrail-banner.jpg)

[English](README.md) · [Справочник](GUIDE.ru.md) · [Packagist](https://packagist.org/packages/tikhomirov/moontrail) · [История изменений](CHANGELOG.md)

**MoonTrail сохраняет историю изменений моделей Eloquent.** Если редактор случайно перезаписал статью, можно сравнить значения полей и вернуть прежний текст. Откат создаст новую версию, а промежуточные правки останутся в истории.

![Сравнение версий статьи в Livewire](resources/assets/ru-history.png)

<details>
<summary>Как выглядит подтверждение отката</summary>

![Как выглядит подтверждение отката](resources/assets/ru-rollback.png)

</details>

## Быстрый старт

Для примера понадобится приложение Laravel с таблицей `posts` и колонкой `title`. Установите пакет и выполните миграции. В существующей базе сначала проверьте список ожидающих миграций.

```bash
composer require tikhomirov/moontrail
php artisan migrate
```

Добавьте трейт и метод в существующую модель. Трейт сохраняет снимки, а метод включает запись событий в журнал. Пропустите метод, если нужны только версии или события уже записывает другой обработчик.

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

Проверьте результат локально в Tinker

```php
$post = App\Models\Post::create(['title' => 'Draft']);
$post->update(['title' => 'Published']);

$post->currentVersionNumber(); // 2
$post->versions()->first()->snapshot['title']; // Published
$post->versions()->where('version', 1)->first()->snapshot['title']; // Draft
```

## Выбор интерфейса

По умолчанию пакет работает без интерфейса. Требуются PHP 8.2+ и Illuminate Support 11–13. У вашей версии Laravel требования к PHP могут быть выше. Админка и сторонний логгер необязательны.

| Задача | Настройка |
| --- | --- |
| Читать историю из своего кода | Оставьте `headless` и используйте `$post->versions` |
| Показать историю в MoonShine | Установите MoonShine 4.8+ или 5.x, выберите `moonshine` и добавьте `WithMoonTrailTab` в ресурс |
| Встроить ленту в Blade | Установите Livewire 3 и выберите `livewire` |

Опубликуйте настройки командой `php artisan vendor:publish --tag=moontrail-config` и задайте `ui_adapter` в `config/moontrail.php`. По умолчанию пакет использует Spatie Activitylog, если он установлен, и собственную таблицу в остальных случаях.

**Перед включением отката** проверьте права на конкретную запись и передайте номер версии, которую видел пользователь. Массовые обновления через запрос обходят события Eloquent. Проверьте, что секреты исключены из снимков и журнала.

## Настройка с помощью ИИ-агента

Если используете Laravel Boost, запустите `php artisan boost:install` и выберите навык MoonTrail, когда установщик предложит выбор. Без Boost передайте агенту [инструкцию по интеграции](resources/boost/skills/moontrail-integration/SKILL.md) и конкретную задачу.

> Подключи MoonTrail для Post в этом проекте. Сохрани действующие правила доступа и логирования. На изолированной базе проверь историю, исключение секретов и отказ в доступе. Не запускай миграции на продакшене.

[Откат](GUIDE.ru.md#rollbackservice) · [Диагностика](GUIDE.ru.md#troubleshooting) · [Сообщить об ошибке](https://github.com/tikhomirov/moontrail/issues) · [MIT](LICENSE.md)
