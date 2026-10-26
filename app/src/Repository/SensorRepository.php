<?php

namespace App\Repository;

use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Exception\TooManySensorsException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Sensor> */
class SensorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sensor::class);
    }

    public function register(Greenhouse $greenhouse, SensorType $type, string $hardwareId): Sensor
    {
        if ($this->count(['greenhouse' => $greenhouse]) >= Sensor::MAX_PER_GREENHOUSE) {
            throw new TooManySensorsException('Une serre ne peut pas avoir plus de ' . Sensor::MAX_PER_GREENHOUSE . ' capteurs.');
        }

        $sensor = new Sensor($greenhouse, $type, $hardwareId);
        $this->getEntityManager()->persist($sensor);
        $this->getEntityManager()->flush();

        return $sensor;
    }
}
