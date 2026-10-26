<?php

namespace App\Dto;

use App\Enum\SensorType;

final readonly class LatestMeasurement
{
    public function __construct(
        public int $sensorId,
        public SensorType $type,
        public float $value,
        public \DateTimeImmutable $measuredAt,
    ) {
    }
}
