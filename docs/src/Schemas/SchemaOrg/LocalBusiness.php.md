<!-- DOCGEN:START -->
# LocalBusiness.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\LocalBusiness` — организация с адресом, куда можно прийти
([schema.org/LocalBusiness](https://schema.org/LocalBusiness)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`**, **`address`** (`Common\PostalAddress`) — обязательные.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `telephone`, `email`, `price_range`.
- `opening_hours` — массив строк вида `Mo-Fr 09:00-18:00`.
- `geo` — `Common\GeoCoordinates`, `same_as` — массив адресов профилей, `aggregate_rating` — `Common\AggregateRating`.
