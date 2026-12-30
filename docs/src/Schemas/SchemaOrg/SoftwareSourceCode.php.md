<!-- DOCGEN:START -->
# SoftwareSourceCode.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\SoftwareSourceCode` — исходный код: библиотека, инструмент
([schema.org/SoftwareSourceCode](https://schema.org/SoftwareSourceCode)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`** (обязательное) — название.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `code_repository`, `programming_language`, `runtime_platform`.
- `license` — адрес лицензии, `author` — `Person` или `Common\Reference`.
