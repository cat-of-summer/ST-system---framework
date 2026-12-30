<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\PostalAddress;
use ST_system\Schemas\SchemaOrg\Common\Reference;

final class Person extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'          => 'sometimes|string',
            'name'        => 'required|string',
            'description' => 'sometimes|string',
            'url'         => 'sometimes|url',
            'image'       => [self::arrayOf('string|url'), 'sometimes'],
            'job_title'   => 'sometimes|string',
            'telephone'   => 'sometimes|string',
            'email'       => 'sometimes|email',
            'same_as'     => [self::arrayOf('string|url'), 'sometimes'],
            'works_for'   => [Reference::class, 'sometimes'],
            'address'     => [PostalAddress::class, 'sometimes'],
        ];
    }
}
