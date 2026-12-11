<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Journal des livraisons : une ligne par tentative d'envoi, réussie ou non. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_webhook_attempt_delivery', columns: ['delivery_id'])]
class WebhookDeliveryAttempt
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private WebhookDelivery $delivery,
        #[ORM\Column]
        private int $attemptNumber,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $attemptedAt,
        #[ORM\Column(nullable: true)]
        private ?int $statusCode,
        /** Message court (jamais le corps de la réponse ni le secret). */
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $error,
        #[ORM\Column]
        private int $durationMs,
    ) {
    }

    public function getId(): ?int { return $this->id; }

    public function getDelivery(): WebhookDelivery { return $this->delivery; }

    public function getAttemptNumber(): int { return $this->attemptNumber; }

    public function getAttemptedAt(): \DateTimeImmutable { return $this->attemptedAt; }

    public function getStatusCode(): ?int { return $this->statusCode; }

    public function getError(): ?string { return $this->error; }

    public function getDurationMs(): int { return $this->durationMs; }
}
