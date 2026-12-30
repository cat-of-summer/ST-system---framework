<!-- DOCGEN:START -->
# CreativeWork.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\CreativeWork` — работа: проект, кейс, публикация
([schema.org/CreativeWork](https://schema.org/CreativeWork)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`** (обязательное) — название.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `in_language`, `genre`, `keywords`.
- `date_published`, `date_modified` — даты.
- `author`, `creator` — `Person` или `Common\Reference`; `publisher` — `Common\Reference`.

## Пример использования

```php
use ST_system\Schemas\SchemaOrg\CreativeWork;

echo CreativeWork::create()->fill([
    'name'    => 'Интернет-магазин',
    'url'     => 'https://example.com/projects/shop/',
    'image'   => ['https://example.com/shop.webp'],
    'creator' => ['id' => 'https://example.com/#owner'],
])->print();
```
