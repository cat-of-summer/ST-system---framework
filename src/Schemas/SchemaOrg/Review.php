<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Rating;
use ST_system\Schemas\SchemaOrg\Common\Reference;

final class Review extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'             => 'sometimes|string',
            'name'           => 'sometimes|string',
            'review_body'    => 'sometimes|string',
            'url'            => 'sometimes|url',
            'date_published' => 'sometimes|date',
            'author'         => [self::oneOf([Person::class, Reference::class]), 'required'],
            'review_rating'  => [Rating::class, 'sometimes'],
            'item_reviewed'  => [self::oneOf([LocalBusiness::class, CreativeWork::class, SoftwareApplication::class, Event::class, Reference::class]), 'required'],
        ];
    }
}
