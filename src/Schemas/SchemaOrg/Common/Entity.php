<?php

namespace ST_system\Schemas\SchemaOrg\Common;

use ST_system\Main;
use ST_system\Schemas\DefaultSchema;

/**
 * Основа типов, у которых поле и есть свойство schema.org: date_published => datePublished, id => @id.
 * Подклассу хватает getFields(), пустые значения не выводятся.
 */
abstract class Entity extends DefaultSchema
{
    protected static function getToArray(): \Closure
    {
        return static function (DefaultSchema $s): array {
            $data = ['@type' => $s::schemaType()];

            foreach ($s->field() as $name => $value) {
                $value = self::plain($value);
                if ($value !== null && $value !== '' && $value !== []) {
                    $data[$name === 'id' ? '@id' : Main::camelCase($name)] = $value;
                }
            }

            return $data;
        };
    }

    protected static function getPrint(): \Closure
    {
        return static function (DefaultSchema $s): string {
            return '<script type="application/ld+json">'
                . json_encode(['@context' => 'https://schema.org'] + $s->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
                . '</script>';
        };
    }

    private static function plain($value)
    {
        if ($value instanceof DefaultSchema) {
            return $value->toArray();
        }

        return is_array($value) ? array_values(array_map([self::class, 'plain'], $value)) : $value;
    }
}
