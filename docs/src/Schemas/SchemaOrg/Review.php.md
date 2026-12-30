<!-- DOCGEN:START -->
# Review.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\Review` — отзыв
([schema.org/Review](https://schema.org/Review)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`author`** (обязательное) — `Person` или `Common\Reference`.
- **`item_reviewed`** (обязательное) — о чём отзыв: `LocalBusiness`, `CreativeWork`, `SoftwareApplication`, `Event` или `Common\Reference`.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `name`, `review_body`, `url`, `date_published`.
- `review_rating` — `Common\Rating`.
