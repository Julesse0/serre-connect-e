<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un événement à livrer à un abonné (boîte d'envoi). Le corps JSON est figé à la création : chaque
 * nouvelle tentative envoie exactement les mêmes octets, re-signés avec un nouvel horodatage.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_webhook_delivery_due', columns: ['status', 'next_attempt_at'])]
#[ORM\Index(name: 'idx_webhook_delivery_subscription', columns: ['subscription_id', 'event_type', 'created_at'])]
class WebhookDelivery
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $nextAttemptAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private WebhookSubscription $subscription,
        #[ORM\Column(length: 60)]
        private string $eventId,
        #[ORM\Column(length: 60)]
        private string $eventType,
        #[ORM\Column(type: Types::TEXT)]
        private string $body,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->createdAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->nextAttemptAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }

    public function getSubscription(): WebhookSubscription { return $this->subscription; }

    public function getEventId(): string { return $this->eventId; }

    public function getEventType(): string { return $this->eventType; }

    public function getBody(): string { return $this->body; }

    public function getStatus(): string { return $this->status; }

    public function getAttempts(): int { return $this->attempts; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getNextAttemptAt(): \DateTimeImmutable { return $this->nextAttemptAt; }

    public function getDeliveredAt(): ?\DateTimeImmutable { return $this->deliveredAt; }

    /** Réserve la livraison pour ce worker : un second worker ne la voit plus comme échue. */
    public function lease(\DateTimeImmutable $until): void
    {
        $this->nextAttemptAt = $until;
    }

    public function markDelivered(\DateTimeImmutable $at): void
    {
        ++$this->attempts;
        $this->status = self::STATUS_DELIVERED;
        $this->deliveredAt = $at;
    }

    public function markAttemptFailed(\DateTimeImmutable $nextAttemptAt, bool $giveUp): void
    {
        ++$this->attempts;
        if ($giveUp) {
            $this->status = self::STATUS_FAILED;
            return;
        }
        $this->nextAttemptAt = $nextAttemptAt;
    }
}
