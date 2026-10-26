<?php

namespace App\Entity;

use App\Repository\HumiditySetpointRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: HumiditySetpointRepository::class)]
class HumiditySetpoint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Greenhouse $greenhouse,
        #[ORM\Column(type: Types::FLOAT)]
        private float $value,
    ) {
        if (is_nan($value) || $value < 0 || $value > 100) {
            throw new \InvalidArgumentException('La consigne d\'humidité doit être comprise entre 0 et 100.');
        }
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGreenhouse(): Greenhouse
    {
        return $this->greenhouse;
    }

    public function getValue(): float
    {
        return $this->value;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
