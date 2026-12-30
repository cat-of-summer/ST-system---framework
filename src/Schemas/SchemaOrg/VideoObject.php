<?php

namespace ST_system\Schemas\SchemaOrg;

use ST_system\Schemas\SchemaOrg\Common\Entity;

final class VideoObject extends Entity
{
    protected static function getFields(): array
    {
        return [
            'name'          => 'required|string',
            'description'   => 'sometimes|string',
            'thumbnail_url' => [self::arrayOf('string|url'), 'required'],
            'upload_date'   => 'required|date',
            'duration'      => 'sometimes|string',
            'content_url'   => 'sometimes|url',
            'embed_url'     => 'sometimes|url',
        ];
    }
}
