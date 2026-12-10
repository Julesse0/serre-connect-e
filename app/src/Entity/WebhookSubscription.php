<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Abonnement d'un maraîcher aux événements d'une de ses serres, livrés par webhook signé (S12). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_webhook_subscription_greenhouse', columns: ['greenhouse_id'])]
class WebhookSubscription
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;

    /**
     * @param list<string> $events types d'événements demandés (valeurs de {@see \App\Webhook\WebhookEventType})
     * @param string $secret secret HMAC : doit rester lisible pour signer, donc stocké tel quel (voir README, limites)
     */
    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Greenhouse $greenhouse,
        #[ORM\Column(length: 500)]
        private string $url,
        #[ORM\Column(length: 80)]
        private string $secret,
        #[ORM\Column(type: Types::JSON)]
        private array $events,
    ) {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }

    public function getGreenhouse(): Greenhouse { return $this->greenhouse; }

    public function getUrl(): string { return $this->url; }

    public function getSecret(): string { return $this->secret; }

    /** @return list<string> */
    public function getEvents(): array { return $this->events; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function isActive(): bool { return $this->disabledAt === null; }

    public function disable(): void
    {
        $this->disabledAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
