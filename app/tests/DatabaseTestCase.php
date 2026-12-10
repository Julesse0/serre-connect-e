<?php

namespace App\Tests;

use App\Entity\Greenhouse;
use App\Entity\Measurement;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Repository\MeasurementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
    }

    /** @return array{0: Greenhouse, 1: list<Sensor>} */
    protected function greenhouse(int $sensors = 3, string $ownerId = 'repository-test-owner'): array
    {
        $greenhouse = new Greenhouse($ownerId, 'Serre test');
        $this->em->persist($greenhouse);

        $list = [];
        for ($i = 0; $i < $sensors; $i++) {
            $sensor = new Sensor($greenhouse, SensorType::cases()[$i % 3], uniqid('hw-', true));
            $this->em->persist($sensor);
            $list[] = $sensor;
        }
        $this->em->flush();

        return [$greenhouse, $list];
    }

    protected function utc(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }

    protected function measure(Sensor $sensor, float $value, string $at): void
    {
        $this->em->persist(new Measurement($sensor, $value, $this->utc($at)));
        $this->em->flush();
    }

    protected function countMeasurements(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM measurement');
    }

    protected function measurements(): MeasurementRepository
    {
        return $this->em->getRepository(Measurement::class);
    }
}
