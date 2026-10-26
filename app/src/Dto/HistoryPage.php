<?php

namespace App\Dto;

final readonly class HistoryPage
{
    /** @param list<AggregatedPoint> $items */
    public function __construct(
        public array $items,
        public int $page,
        public int $limit,
        public int $total,
    ) {
    }
}
