<!-- DOCGEN:START -->
# Entity.php
<!-- DOCGEN:END -->

`ST_system\Schemas\SchemaOrg\Common\Entity` — абстрактная основа типов, у которых поле и есть свойство schema.org:
`date_published` печатается как `datePublished`, `id` — как `@id`, `@type` берётся из `schemaType()`. Подклассу хватает
`getFields()`: `getPrint()` и `getToArray()` общие, пустые строки, `null` и пустые массивы не выводятся.

```php
final class Course extends \ST_system\Schemas\SchemaOrg\Common\Entity
{
    protected static function getFields(): array
    {
        return [
            'name'        => 'required|string',
            'description' => 'required|string',
            'provider'    => [\ST_system\Schemas\SchemaOrg\Common\Reference::class, 'sometimes'],
        ];
    }
}
```
