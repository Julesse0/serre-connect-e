<?php

namespace App\Tests\Repository;

use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Exception\TooManySensorsException;
use App\Service\SensorService;
use App\Tests\DatabaseTestCase;

class SensorRepositoryTest extends DatabaseTestCase
{
    private function greenhouseWithSensors(int $count): Greenhouse
    {
        $greenhouse = new Greenhouse('test-owner', 'Serre');
        $this->em->persist($greenhouse);
        $this->em->flush();

        $repo = $this->em->getRepository(Sensor::class);
        for ($i = 0; $i < $count; $i++) {
            $repo->register($greenhouse, SensorType::SoilHumidity, uniqid('hw-', true));
        }

        return $greenhouse;
    }

    public function testRegistersUpToTwentySensors(): void
    {
        $greenhouse = $this->greenhouseWithSensors(20);

        $this->assertSame(20, $this->em->getRepository(Sensor::class)->count(['greenhouse' => $greenhouse]));
    }

    public function testTwentyFirstSensorIsRejected(): void
    {
        $greenhouse = $this->greenhouseWithSensors(20);

        $this->expectException(TooManySensorsException::class);

        self::getContainer()->get(SensorService::class)->create($greenhouse->getId(), $greenhouse->getOwnerId(), SensorType::AirHumidity->value, 'hw-21');
    }
}
