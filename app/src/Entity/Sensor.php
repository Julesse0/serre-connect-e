<?php

namespace App\Entity;

use App\Enum\SensorType;
use App\Repository\SensorRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SensorRepository::class)]
class Sensor
{
    public const MAX_PER_GREENHOUSE = 20;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Greenhouse $greenhouse,
        #[ORM\Column(length: 30, enumType: SensorType::class)]
        private SensorType $type,
        #[ORM\Column(length: 80, unique: true)]
        private string $hardwareId,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGreenhouse(): Greenhouse
    {
        return $this->greenhouse;
    }

    public function getType(): SensorType
    {
        return $this->type;
    }

    public function getHardwareId(): string
    {
        return $this->hardwareId;
    }

    public function update(SensorType $type, string $hardwareId): void
    {
        $hardwareId = trim($hardwareId);
        if ($hardwareId === '' || mb_strlen($hardwareId) > 80) { throw new \InvalidArgumentException('hardwareId doit contenir entre 1 et 80 caractères.'); }
        $this->type = $type;
        $this->hardwareId = $hardwareId;
    }
}
