<!-- DOCGEN:START -->
# SoftwareApplication.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\SoftwareApplication` — программа
([schema.org/SoftwareApplication](https://schema.org/SoftwareApplication)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`** (обязательное) — название.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `application_category`, `operating_system`, `software_version`, `download_url`.
- `author` — `Person` или `Common\Reference`, `offers` — `Product\Offer`, `aggregate_rating` — `Common\AggregateRating`.
