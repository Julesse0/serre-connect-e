<?php

namespace App\Service;

use App\Entity\Greenhouse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GreenhouseService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** Charge une serre et vérifie son appartenance (BOLA, API1) : 404 sur celle d'un autre, pour ne pas révéler son existence. */
    public function get(int $id, string $ownerId): Greenhouse
    {
        $greenhouse = $this->em->getRepository(Greenhouse::class)->find($id);
        if (!$greenhouse || $greenhouse->getOwnerId() !== $ownerId) {
            throw new NotFoundHttpException('Serre introuvable.');
        }
        return $greenhouse;
    }

    public function create(string $ownerId, string $name): Greenhouse
    {
        $greenhouse = new Greenhouse($ownerId, trim($name));
        $this->em->persist($greenhouse);
        $this->em->flush();
        return $greenhouse;
    }

    public function update(int $id, string $ownerId, string $name): Greenhouse
    {
        $greenhouse = $this->get($id, $ownerId);
        $greenhouse->rename($name);
        $this->em->flush();
        return $greenhouse;
    }

    public function delete(int $id, string $ownerId): void
    {
        $this->em->remove($this->get($id, $ownerId));
        $this->em->flush();
    }
}
