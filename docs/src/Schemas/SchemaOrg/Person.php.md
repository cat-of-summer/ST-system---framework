<!-- DOCGEN:START -->
# Person.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\Person` — человек: автор, владелец сайта, сотрудник
([schema.org/Person](https://schema.org/Person)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`** (обязательное) — имя.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `job_title`, `telephone`, `email`.
- `same_as` — массив адресов профилей, `works_for` — `Common\Reference` на организацию, `address` — `Common\PostalAddress`.
