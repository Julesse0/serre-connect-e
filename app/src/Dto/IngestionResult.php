<?php

namespace App\Dto;

/** Bilan d'un lot de mesures : nouvelles mesures, rejeux ignorés et horodatage serveur de réception. */
final readonly class IngestionResult
{
    public function __construct(
        public int $accepted,
        public int $duplicates,
        public \DateTimeImmutable $receivedAt,
    ) {
    }
}
