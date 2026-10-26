<?php

namespace App\Dto;

final readonly class MeasurementInput
{
    public function __construct(
        public int $sensorId,
        public float $value,
        public \DateTimeImmutable $measuredAt,
    ) {
    }
}
