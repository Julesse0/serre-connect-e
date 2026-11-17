<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class MeasurementBatchPayload
{
    #[Assert\NotNull(message: 'measurements est obligatoire.')]
    #[Assert\Type(type: 'array', message: 'measurements doit être un tableau.')]
    #[Assert\Count(min: 1, max: 5000, minMessage: 'Le lot doit contenir au moins une mesure.', maxMessage: 'Un lot ne peut pas dépasser 5000 mesures.')]
    #[Assert\All([new Assert\Collection(
        fields: [
            'sensorId' => new Assert\Required([new Assert\Type(['integer', 'float']), new Assert\DivisibleBy(1), new Assert\Positive(), new Assert\LessThanOrEqual(2147483647)]),
            'value' => new Assert\Required([new Assert\Type(['integer', 'float']), new Assert\NotNull()]),
            'measuredAt' => new Assert\Required([new Assert\Type('string'), new Assert\Regex('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/')]),
        ],
        allowExtraFields: false,
        allowMissingFields: false,
    )])]
    public ?array $measurements = null;
}
