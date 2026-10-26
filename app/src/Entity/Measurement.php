<?php

namespace App\Entity;

use App\Repository\MeasurementRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MeasurementRepository::class)]
#[ORM\Index(name: 'idx_measurement_gh_time', columns: ['greenhouse_id', 'measured_at'])]
#[ORM\Index(name: 'idx_measurement_sensor_time', columns: ['sensor_id', 'measured_at'])]
class Measurement
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Greenhouse $greenhouse;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $measuredAt;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Sensor $sensor,
        #[ORM\Column(type: Types::FLOAT)]
        private float $value,
        \DateTimeImmutable $measuredAt,
    ) {
        $this->greenhouse = $sensor->getGreenhouse();
        $this->measuredAt = $measuredAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSensor(): Sensor
    {
        return $this->sensor;
    }

    public function getValue(): float
    {
        return $this->value;
    }

    public function getMeasuredAt(): \DateTimeImmutable
    {
        return $this->measuredAt;
    }
}
