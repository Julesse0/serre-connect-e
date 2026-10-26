<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Actuator
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Greenhouse $greenhouse,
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

    public function getHardwareId(): string
    {
        return $this->hardwareId;
    }
}
