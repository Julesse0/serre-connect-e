<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Clé d'API d'un device (passerelle d'une serre), présentée dans l'en-tête `X-Api-Key`.
 * Seule l'empreinte SHA-256 est conservée : la clé en clair n'existe qu'à la création (S12).
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_device_api_key_greenhouse', columns: ['greenhouse_id'])]
class DeviceApiKey
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Greenhouse $greenhouse,
        #[ORM\Column(length: 80)]
        private string $label,
        /** Début non secret de la clé, affiché dans les listes pour reconnaître une clé sans la révéler. */
        #[ORM\Column(length: 16)]
        private string $prefix,
        #[ORM\Column(length: 64, unique: true)]
        private string $keyHash,
    ) {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }

    public function getGreenhouse(): Greenhouse { return $this->greenhouse; }

    public function getLabel(): string { return $this->label; }

    public function getPrefix(): string { return $this->prefix; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getRevokedAt(): ?\DateTimeImmutable { return $this->revokedAt; }

    public function isRevoked(): bool { return $this->revokedAt !== null; }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
