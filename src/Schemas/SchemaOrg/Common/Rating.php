<?php

namespace ST_system\Schemas\SchemaOrg\Common;

/** Оценка из одного отзыва. */
final class Rating extends Entity
{
    protected static function getFields(): array
    {
        return [
            'rating_value' => 'required|float|min:0',
            'best_rating'  => 'sometimes|float',
            'worst_rating' => 'sometimes|float',
        ];
    }
}
