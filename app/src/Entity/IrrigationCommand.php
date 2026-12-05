<?php

namespace App\Entity;

use App\Enum\IrrigationStatus;
use App\Repository\IrrigationCommandRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: IrrigationCommandRepository::class)]
class IrrigationCommand
{
    public const MAX_DURATION_SECONDS = 3600;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: IrrigationStatus::class)]
    private IrrigationStatus $status = IrrigationStatus::Pending;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $requestedAt;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Actuator $actuator,
        #[ORM\Column]
        private int $durationSeconds,
    ) {
        if ($durationSeconds < 1 || $durationSeconds > self::MAX_DURATION_SECONDS) {
            throw new \InvalidArgumentException('La durée d\'arrosage doit être comprise entre 1 et 3600 secondes.');
        }
        $this->requestedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getActuator(): Actuator
    {
        return $this->actuator;
    }

    public function getDurationSeconds(): int
    {
        return $this->durationSeconds;
    }

    public function getStatus(): IrrigationStatus
    {
        return $this->status;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function transitionTo(IrrigationStatus $next): void
    {
        if ($this->status === $next) {
            throw new \DomainException('Cette transition d’état a déjà été appliquée.');
        }
        $allowed = match ($this->status) {
            IrrigationStatus::Pending => [IrrigationStatus::Running, IrrigationStatus::Failed],
            IrrigationStatus::Running => [IrrigationStatus::Done, IrrigationStatus::Failed],
            IrrigationStatus::Done, IrrigationStatus::Failed => [],
        };
        if (!in_array($next, $allowed, true)) { throw new \DomainException('Transition de statut interdite.'); }
        $this->status = $next;
    }
}
