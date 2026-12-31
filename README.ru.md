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
# До миграции задайте MOONTRAIL_LOGGER=database в .env для этого примера.
php artisan migrate
```

Для стандартного Spatie сначала установите и мигрируйте его собственную таблицу, затем явно выполните `php artisan moontrail:prepare-activity --logger=spatie --database=<actual-connection>` на фактическом подключении журнала. Режиму `none` нужны только миграции ядра.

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

Проверьте результат в доверенной локальной сессии Tinker. Сырые ORM-отношения предназначены только для доверенного серверного кода, не для выдачи данных пользователям.

```php
$post = App\Models\Post::create(['title' => 'Draft']);
$post->update(['title' => 'Published']);

$post->currentVersionNumber(); // 2
$post->versions()->first()->snapshot['title']; // Published
$post->versions()->where('version', 1)->first()->snapshot['title']; // Draft
```

## Выбор интерфейса

По умолчанию пакет работает без интерфейса. Требуется полноценный Laravel, а не отдельные компоненты Illuminate. Для Laravel 12 нужен PHP 8.2+, для Laravel 13 — PHP 8.3+. Laravel 11 (PHP 8.2+) оставлен только для совместимости со старым кодом: срок его поддержки истёк, для production он не рекомендуется. Composer устанавливает Brick Math как runtime-зависимость. Админка и сторонний логгер необязательны.

| Задача | Настройка |
| --- | --- |
| Читать историю из своего кода | Оставьте `headless`; для пользовательского интерфейса используйте проверку доступа к конкретной записи и безопасное представление |
| Показать историю в MoonShine | Установите MoonShine ^4.18.2 или ^5.0 (для 5.x — PHP 8.4+), выберите `moonshine` и добавьте `WithMoonTrailTab` в ресурс |
| Встроить ленту в Blade | Установите Livewire 3 и выберите `livewire` |

Опубликуйте настройки командой `php artisan vendor:publish --tag=moontrail-config` и задайте `ui_adapter` в `config/moontrail.php`. По умолчанию пакет использует Spatie Activitylog, если он установлен, и собственную таблицу в остальных случаях.

**Перед открытием истории пользователям** явно подтвердите физически изолированное подключение в `authorization.isolated_connection`, настройте guard, права `view` на запись и отдельное право rollback. Для глобального списка нужен `ActivityScopeProvider`. Сырые отношения и API не служат границей доступа. Пользовательский откат требует одноразового подтверждения через `ConfirmedRollbackContract`; при любом настроенном изолированном журнале история версий и откат недоступны. Массовые SQL-обновления обходят события Eloquent. Защищённые поля исключаются, старые записи не очищаются автоматически. Подробности и проверенные версии: [руководство](GUIDE.ru.md#требования), [границы безопасности](docs/security-record-boundary.md).

## Настройка с помощью ИИ-агента

Если используете Laravel Boost, запустите `php artisan boost:install` и выберите навык MoonTrail, когда установщик предложит выбор. Без Boost передайте агенту [инструкцию по интеграции](resources/boost/skills/moontrail-integration/SKILL.md) и конкретную задачу.

> Подключи MoonTrail для Post в этом проекте. Сохрани действующие правила доступа и логирования. На изолированной базе проверь историю, исключение секретов и отказ в доступе. Не запускай миграции на продакшене.

[Откат](GUIDE.ru.md#rollbackservice) · [Диагностика](GUIDE.ru.md#troubleshooting) · [Сообщить об ошибке](https://github.com/tikhomirov/moontrail/issues) · [MIT](LICENSE.md)

Для существующих установок до обновления изучите [инструкции обновления и восстановления](docs/upgrade.md) и [границы безопасности](docs/security-record-boundary.md).
