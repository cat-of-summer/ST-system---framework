<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\AggregateRating;
use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\GeoCoordinates;
use ST_system\Schemas\SchemaOrg\Common\PostalAddress;

final class LocalBusiness extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'               => 'sometimes|string',
            'name'             => 'required|string',
            'description'      => 'sometimes|string',
            'url'              => 'sometimes|url',
            'image'            => [self::arrayOf('string|url'), 'sometimes'],
            'telephone'        => 'sometimes|string',
            'email'            => 'sometimes|email',
            'price_range'      => 'sometimes|string',
            'opening_hours'    => [self::arrayOf('string'), 'sometimes'],
            'address'          => [PostalAddress::class, 'required'],
            'geo'              => [GeoCoordinates::class, 'sometimes'],
            'same_as'          => [self::arrayOf('string|url'), 'sometimes'],
            'aggregate_rating' => [AggregateRating::class, 'sometimes'],
        ];
    }
}
