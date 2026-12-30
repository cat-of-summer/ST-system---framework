<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Reference;

final class SoftwareSourceCode extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'                   => 'sometimes|string',
            'name'                 => 'required|string',
            'description'          => 'sometimes|string',
            'url'                  => 'sometimes|url',
            'image'                => [self::arrayOf('string|url'), 'sometimes'],
            'code_repository'      => 'sometimes|url',
            'programming_language' => 'sometimes|string',
            'runtime_platform'     => 'sometimes|string',
            'license'              => 'sometimes|url',
            'author'               => [self::oneOf([Person::class, Reference::class]), 'sometimes'],
        ];
    }
}
