<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\AggregateRating;
use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Reference;
use ST_system\Schemas\SchemaOrg\Product\Offer;

final class SoftwareApplication extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'                   => 'sometimes|string',
            'name'                 => 'required|string',
            'description'          => 'sometimes|string',
            'url'                  => 'sometimes|url',
            'image'                => [self::arrayOf('string|url'), 'sometimes'],
            'application_category' => 'sometimes|string',
            'operating_system'     => 'sometimes|string',
            'software_version'     => 'sometimes|string',
            'download_url'         => 'sometimes|url',
            'author'               => [self::oneOf([Person::class, Reference::class]), 'sometimes'],
            'offers'               => [Offer::class, 'sometimes'],
            'aggregate_rating'     => [AggregateRating::class, 'sometimes'],
        ];
    }
}
