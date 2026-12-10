<?php

namespace App\Repository;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use App\Enum\IrrigationStatus;
use App\Exception\NoActuatorException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<IrrigationCommand> */
class IrrigationCommandRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IrrigationCommand::class);
    }

    /** Arrosage manuel : crée une commande « pending » pour l'actionneur de la serre. */
    public function request(Greenhouse $greenhouse, int $durationSeconds): IrrigationCommand
    {
        $actuator = $this->getEntityManager()->getRepository(Actuator::class)->findOneBy(['greenhouse' => $greenhouse, 'revokedAt' => null]);
        if ($actuator === null) {
            throw new NoActuatorException('Cette serre n\'a pas d\'actionneur d\'arrosage.');
        }

        $command = new IrrigationCommand($actuator, $durationSeconds);
        $this->getEntityManager()->persist($command);
        $this->getEntityManager()->flush();

        return $command;
    }

    /** Commandes à transmettre à l'actionneur. @return list<IrrigationCommand> */
    public function pendingFor(Greenhouse $greenhouse): array
    {
        return $this->createQueryBuilder('c')
            ->join('c.actuator', 'a')
            ->where('a.greenhouse = :gh')
            ->andWhere('c.status = :status')
            ->setParameter('gh', $greenhouse)
            ->setParameter('status', IrrigationStatus::Pending)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return array{0: list<IrrigationCommand>, 1: int} */
    public function listForGreenhouse(Greenhouse $greenhouse, ?IrrigationStatus $status, int $page, int $limit, ?Actuator $actuator = null): array
    {
        $query = $this->forGreenhouse($greenhouse, $actuator);
        if ($status !== null) {
            $query->andWhere('c.status = :status')->setParameter('status', $status);
        }
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        $items = $query->select('c')->orderBy('c.id', 'ASC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getResult();
        return [$items, $total];
    }

    public function findForGreenhouse(Greenhouse $greenhouse, int $commandId, ?Actuator $actuator = null): ?IrrigationCommand
    {
        return $this->forGreenhouse($greenhouse, $actuator)->andWhere('c.id = :id')->setParameter('id', $commandId)
            ->getQuery()->getOneOrNullResult();
    }

    private function forGreenhouse(Greenhouse $greenhouse, ?Actuator $actuator = null): QueryBuilder
    {
        $query = $this->createQueryBuilder('c')->join('c.actuator', 'a')
            ->where('a.greenhouse = :greenhouse')->setParameter('greenhouse', $greenhouse);
        if ($actuator !== null) {
            $query->andWhere('c.actuator = :actuator')->setParameter('actuator', $actuator);
        }
        return $query;
    }
}
