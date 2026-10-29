<?php

namespace App\Service;

use App\Entity\Greenhouse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GreenhouseService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function get(int $id): Greenhouse
    {
        $greenhouse = $this->em->getRepository(Greenhouse::class)->find($id);
        if (!$greenhouse) {
            throw new NotFoundHttpException('Serre introuvable.');
        }
        return $greenhouse;
    }

    public function create(string $name): Greenhouse
    {
        $greenhouse = new Greenhouse(trim($name));
        $this->em->persist($greenhouse);
        $this->em->flush();
        return $greenhouse;
    }

    public function update(int $id, string $name): Greenhouse
    {
        $greenhouse = $this->get($id);
        $greenhouse->rename($name);
        $this->em->flush();
        return $greenhouse;
    }

    public function delete(int $id): void
    {
        $this->em->remove($this->get($id));
        $this->em->flush();
    }
}
