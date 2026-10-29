<?php

namespace App\Repository;

use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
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
        $sensor = new Sensor($greenhouse, $type, $hardwareId);
        $this->getEntityManager()->persist($sensor);
        $this->getEntityManager()->flush();

        return $sensor;
    }
}
