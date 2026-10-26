<?php

namespace App\Dto;

use App\Enum\SensorType;

final readonly class AggregatedPoint
{
    public function __construct(
        public \DateTimeImmutable $bucket,
        public SensorType $type,
        public float $avg,
        public float $min,
        public float $max,
        public int $count,
    ) {
    }
}
