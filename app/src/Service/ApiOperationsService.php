<?php

namespace App\Service;

use App\Dto\MeasurementBatchPayload;
use App\Dto\MeasurementInput;
use App\Dto\HistoryPage;
use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use App\Enum\Granularity;
use App\Enum\IrrigationStatus;
use App\Enum\SensorType;
use App\Exception\InvalidBatchException;
use App\Repository\HumiditySetpointRepository;
use App\Repository\IrrigationCommandRepository;
use App\Repository\MeasurementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Application use cases for resources outside the greenhouse and sensor CRUD services. */
final class ApiOperationsService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GreenhouseService $greenhouses,
        private readonly MeasurementRepository $measurements,
        private readonly HumiditySetpointRepository $setpoints,
        private readonly IrrigationCommandRepository $commands,
    ) {}

    /** Un maraîcher ne voit que ses propres serres, quel que soit le filtre envoyé (BOLA, API1). */
    public function listGreenhouses(string $ownerId, mixed $rawPage, mixed $rawLimit): array
    {
        [$page, $limit] = $this->pagination($rawPage, $rawLimit);
        $repo = $this->em->getRepository(Greenhouse::class);
        $criteria = ['ownerId' => $ownerId];
        return $this->pageData($repo->findBy($criteria, ['id' => 'ASC'], $limit, ($page - 1) * $limit), $page, $limit, $repo->count($criteria));
    }

    public function listSensors(int $greenhouseId, string $ownerId, mixed $rawPage, mixed $rawLimit): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        [$page, $limit] = $this->pagination($rawPage, $rawLimit);
        $repo = $this->em->getRepository(\App\Entity\Sensor::class);
        $criteria = ['greenhouse' => $greenhouse];
        return $this->pageData($repo->findBy($criteria, ['id' => 'ASC'], $limit, ($page - 1) * $limit), $page, $limit, $repo->count($criteria));
    }

    public function listActuators(int $greenhouseId, string $ownerId, mixed $rawPage, mixed $rawLimit): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        [$page, $limit] = $this->pagination($rawPage, $rawLimit);
        $repo = $this->em->getRepository(Actuator::class);
        $criteria = ['greenhouse' => $greenhouse, 'revokedAt' => null];
        return $this->pageData($repo->findBy($criteria, ['id' => 'ASC'], $limit, ($page - 1) * $limit), $page, $limit, $repo->count($criteria));
    }

    public function createActuator(int $greenhouseId, string $ownerId, string $hardwareId): Actuator
    {
        $actuator = new Actuator($this->greenhouses->get($greenhouseId, $ownerId), trim($hardwareId));
        $this->em->persist($actuator);
        $this->em->flush();
        return $actuator;
    }

    public function revokeActuator(int $greenhouseId, string $ownerId, int $actuatorId): void
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        $actuator = $this->em->getRepository(Actuator::class)->findOneBy([
            'id' => $actuatorId,
            'greenhouse' => $greenhouse,
        ]);
        if ($actuator === null) {
            throw new NotFoundHttpException('Actionneur introuvable dans cette serre.');
        }

        $actuator->revoke();
        $this->em->flush();
    }

    public function ingestMeasurements(int $greenhouseId, string $ownerId, MeasurementBatchPayload $payload): int
    {
        $inputs = [];
        foreach ($payload->measurements ?? [] as $index => $measurement) {
            try {
                $date = self::parseDateTime($measurement['measuredAt']);
            } catch (\Throwable) {
                throw new InvalidBatchException("Date invalide à l'index $index.");
            }
            $value = (float) $measurement['value'];
            if (!is_finite($value)) {
                throw new InvalidBatchException("Valeur invalide à l'index $index.");
            }
            $inputs[] = new MeasurementInput((int) $measurement['sensorId'], $value, $date);
        }
        return $this->measurements->insertBatch($this->greenhouses->get($greenhouseId, $ownerId), $inputs);
    }

    public function latestMeasurements(int $greenhouseId, string $ownerId): array
    {
        return $this->measurements->latestBySensor($this->greenhouses->get($greenhouseId, $ownerId));
    }

    public function measurementHistory(int $greenhouseId, string $ownerId, array $query): HistoryPage
    {
        try {
            $granularity = Granularity::from((string) ($query['granularity'] ?? ''));
            $from = self::parseDateTime($query['from'] ?? null);
            $to = self::parseDateTime($query['to'] ?? null);
            $type = isset($query['type']) ? SensorType::from((string) $query['type']) : null;
        } catch (\Throwable) {
            throw new \InvalidArgumentException('granularity, from, to et type doivent être valides.');
        }
        [$page, $limit] = $this->pagination($query['page'] ?? 1, $query['limit'] ?? 50);
        return $this->measurements->history($this->greenhouses->get($greenhouseId, $ownerId), $granularity, $from, $to, $type, $page, $limit);
    }

    private static function parseDateTime(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-](?:0\d|1\d|2[0-3]):[0-5]\d)$/', $value)) {
            throw new \InvalidArgumentException('La date doit respecter le format RFC 3339.');
        }

        $date = new \DateTimeImmutable($value);
        if (\DateTimeImmutable::getLastErrors() !== false) {
            throw new \InvalidArgumentException('La date RFC 3339 est invalide.');
        }

        return $date;
    }

    public function currentSetpoint(int $greenhouseId, string $ownerId, ?int $deviceId = null): \App\Entity\HumiditySetpoint
    {
        if ($deviceId !== null) {
            $this->actuatorDevice($greenhouseId, $ownerId, $deviceId);
        }
        $setpoint = $this->latestSetpoint($greenhouseId, $ownerId);
        if ($setpoint === null) {
            throw new NotFoundHttpException('Aucune consigne définie.');
        }
        return $setpoint;
    }

    public function latestSetpoint(int $greenhouseId, string $ownerId): ?\App\Entity\HumiditySetpoint
    {
        return $this->setpoints->current($this->greenhouses->get($greenhouseId, $ownerId));
    }

    public function defineSetpoint(int $greenhouseId, string $ownerId, float $value): \App\Entity\HumiditySetpoint
    {
        return $this->setpoints->define($this->greenhouses->get($greenhouseId, $ownerId), $value);
    }

    public function listCommands(int $greenhouseId, string $ownerId, mixed $rawStatus, mixed $rawPage, mixed $rawLimit, ?int $deviceId = null): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        $actuator = $deviceId === null ? null : $this->actuatorDevice($greenhouseId, $ownerId, $deviceId);
        [$page, $limit] = $this->pagination($rawPage, $rawLimit);
        $status = null;
        if ($rawStatus !== null) {
            $status = IrrigationStatus::tryFrom((string) $rawStatus);
            if ($status === null) {
                throw new \InvalidArgumentException('Statut invalide.');
            }
        }
        [$items, $total] = $this->commands->listForGreenhouse($greenhouse, $status, $page, $limit, $actuator);
        return $this->pageData($items, $page, $limit, $total);
    }

    public function requestIrrigation(int $greenhouseId, string $ownerId, int $durationSeconds): IrrigationCommand
    {
        return $this->commands->request($this->greenhouses->get($greenhouseId, $ownerId), $durationSeconds);
    }

    public function command(int $greenhouseId, string $ownerId, int $commandId, ?int $deviceId = null): IrrigationCommand
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        $actuator = $deviceId === null ? null : $this->actuatorDevice($greenhouseId, $ownerId, $deviceId);
        $command = $this->commands->findForGreenhouse($greenhouse, $commandId, $actuator);
        if ($command === null) {
            throw new NotFoundHttpException('Commande introuvable dans cette serre.');
        }
        return $command;
    }

    public function updateCommand(int $greenhouseId, string $ownerId, int $commandId, string $status, ?int $deviceId = null): IrrigationCommand
    {
        $next = IrrigationStatus::from($status);
        $command = $this->command($greenhouseId, $ownerId, $commandId, $deviceId);
        $command->transitionTo($next);
        $this->em->flush();
        return $command;
    }

    private function actuatorDevice(int $greenhouseId, string $ownerId, int $deviceId): Actuator
    {
        $actuator = $this->em->getRepository(Actuator::class)->findOneBy([
            'id' => $deviceId,
            'greenhouse' => $this->greenhouses->get($greenhouseId, $ownerId),
            'revokedAt' => null,
        ]);
        if ($actuator === null) {
            throw new NotFoundHttpException('Actionneur introuvable ou révoqué.');
        }
        return $actuator;
    }

    private function pagination(mixed $rawPage, mixed $rawLimit): array
    {
        $page = filter_var($rawPage, FILTER_VALIDATE_INT);
        $limit = filter_var($rawLimit, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1 || $page > 92233720368547759 || $limit === false || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('page doit être >= 1 et limit compris entre 1 et 100.');
        }
        return [$page, $limit];
    }

    private function pageData(array $items, int $page, int $limit, int $total): array
    {
        return ['items' => $items, 'page' => $page, 'limit' => $limit, 'total' => $total];
    }
}
