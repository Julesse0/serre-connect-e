<?php

namespace App\Repository;

use App\Entity\Greenhouse;
use App\Entity\HumiditySetpoint;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<HumiditySetpoint> */
class HumiditySetpointRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HumiditySetpoint::class);
    }

    public function define(Greenhouse $greenhouse, float $value): HumiditySetpoint
    {
        $setpoint = new HumiditySetpoint($greenhouse, $value);
        $this->getEntityManager()->persist($setpoint);
        $this->getEntityManager()->flush();

        return $setpoint;
    }

    public function current(Greenhouse $greenhouse): ?HumiditySetpoint
    {
        return $this->findOneBy(['greenhouse' => $greenhouse], ['id' => 'DESC']);
    }
}
