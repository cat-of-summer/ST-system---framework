<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Place;
use ST_system\Schemas\SchemaOrg\Common\Reference;
use ST_system\Schemas\SchemaOrg\Product\Offer;

final class Event extends Entity
{
    protected static function getFields(): array
    {
        return [
            'id'           => 'sometimes|string',
            'name'         => 'required|string',
            'description'  => 'sometimes|string',
            'url'          => 'sometimes|url',
            'image'        => [self::arrayOf('string|url'), 'sometimes'],
            'start_date'   => 'required|date',
            'end_date'     => 'sometimes|date',
            'event_status' => 'sometimes|in:https://schema.org/EventScheduled,https://schema.org/EventCancelled,https://schema.org/EventPostponed,https://schema.org/EventRescheduled,https://schema.org/EventMovedOnline',
            'location'     => [Place::class, 'required'],
            'organizer'    => [self::oneOf([Person::class, Reference::class]), 'sometimes'],
            'offers'       => [Offer::class, 'sometimes'],
        ];
    }
}
