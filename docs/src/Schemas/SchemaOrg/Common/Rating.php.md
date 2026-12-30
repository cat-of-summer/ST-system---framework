<!-- DOCGEN:START -->
# Rating.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\Common\Rating` — одна оценка, например в отзыве ([schema.org/Rating](https://schema.org/Rating)).
Средняя по многим — `AggregateRating.php`.

## Поля

- **`rating_value`** (обязательное) — оценка, не меньше 0.
- `best_rating`, `worst_rating` — границы шкалы.
