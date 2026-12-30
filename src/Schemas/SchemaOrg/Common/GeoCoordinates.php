<?php

namespace ST_system\Schemas\SchemaOrg\Common;

use ST_system\Schemas\DefaultSchema;

final class GeoCoordinates extends DefaultSchema
{
    protected static function getFields(): array
    {
        return [
            'latitude'  => 'required|string',
            'longitude' => 'required|string',
        ];
    }

    protected static function getStrictFields(): array
    {
        return [
            'latitude'  => 'required|float|between:-90,90',
            'longitude' => 'required|float|between:-180,180',
        ];
    }

    protected static function getToArray(): \Closure
    {
        return function (DefaultSchema $s): array {
            return [
                '@type'     => 'GeoCoordinates',
                'latitude'  => $s->field('latitude'),
                'longitude' => $s->field('longitude'),
            ];
        };
    }
}
