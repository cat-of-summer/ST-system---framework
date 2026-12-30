<!-- DOCGEN:START -->
# Event.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\Event` — событие с датой и местом
([schema.org/Event](https://schema.org/Event)). Наследник `Common\Entity`: имя поля и есть имя
свойства, пустые значения не выводятся.

## Поля

- **`name`**, **`start_date`**, **`location`** (`Common\Place`) — обязательные.
- `id` — `@id`, чтобы на сущность можно было сослаться через `Common\Reference`.
- `description`, `url`, `image` (массив адресов), `end_date`.
- `event_status` — адрес статуса schema.org: `EventScheduled`, `EventCancelled`, `EventPostponed`, `EventRescheduled`, `EventMovedOnline`.
- `organizer` — `Person` или `Common\Reference`; `offers` — `Product\Offer`.
