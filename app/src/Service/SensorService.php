<?php

namespace App\Service;

use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Exception\TooManySensorsException;
use App\Repository\SensorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SensorService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SensorRepository $sensors,
        private readonly GreenhouseService $greenhouses,
    ) {}

    public function get(int $greenhouseId, int $sensorId): Sensor
    {
        $greenhouse = $this->greenhouses->get($greenhouseId);
        $sensor = $this->sensors->findOneBy(['id' => $sensorId, 'greenhouse' => $greenhouse]);
        if (!$sensor) {
            throw new NotFoundHttpException('Capteur introuvable dans cette serre.');
        }
        return $sensor;
    }

    public function create(int $greenhouseId, string $type, string $hardwareId): Sensor
    {
        $greenhouse = $this->greenhouses->get($greenhouseId);
        if ($this->sensors->count(['greenhouse' => $greenhouse]) >= Sensor::MAX_PER_GREENHOUSE) {
            throw new TooManySensorsException('Une serre ne peut pas avoir plus de ' . Sensor::MAX_PER_GREENHOUSE . ' capteurs.');
        }
        return $this->sensors->register($greenhouse, SensorType::from($type), trim($hardwareId));
    }

    public function update(int $greenhouseId, int $sensorId, string $type, string $hardwareId): Sensor
    {
        $sensor = $this->get($greenhouseId, $sensorId);
        $sensor->update(SensorType::from($type), trim($hardwareId));
        $this->em->flush();
        return $sensor;
    }

    public function delete(int $greenhouseId, int $sensorId): void
    {
        $this->em->remove($this->get($greenhouseId, $sensorId));
        $this->em->flush();
    }
}
