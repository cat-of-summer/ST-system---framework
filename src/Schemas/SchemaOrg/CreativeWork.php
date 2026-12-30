<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Reference;

/** Работа, кейс, проект. */
final class CreativeWork extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'             => 'sometimes|string',
            'name'           => 'required|string',
            'description'    => 'sometimes|string',
            'url'            => 'sometimes|url',
            'image'          => [self::arrayOf('string|url'), 'sometimes'],
            'in_language'    => 'sometimes|string',
            'genre'          => 'sometimes|string',
            'keywords'       => 'sometimes|string',
            'date_published' => 'sometimes|date',
            'date_modified'  => 'sometimes|date',
            'author'         => [self::oneOf([Person::class, Reference::class]), 'sometimes'],
            'creator'        => [self::oneOf([Person::class, Reference::class]), 'sometimes'],
            'publisher'      => [Reference::class, 'sometimes'],
        ];
    }
}
