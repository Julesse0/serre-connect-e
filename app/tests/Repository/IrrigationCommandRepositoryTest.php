<?php

namespace App\Tests\Repository;

use App\Entity\Actuator;
use App\Entity\IrrigationCommand;
use App\Enum\IrrigationStatus;
use App\Exception\NoActuatorException;
use App\Tests\DatabaseTestCase;

class IrrigationCommandRepositoryTest extends DatabaseTestCase
{
    public function testRequestCreatesPendingCommandForTheGreenhouseActuator(): void
    {
        [$gh] = $this->greenhouse();
        $actuator = new Actuator($gh, uniqid('act-', true));
        $this->em->persist($actuator);
        $this->em->flush();

        $command = $this->em->getRepository(IrrigationCommand::class)->request($gh, 120);

        $this->assertNotNull($command->getId());
        $this->assertSame(IrrigationStatus::Pending, $command->getStatus());
        $this->assertSame(120, $command->getDurationSeconds());
        $this->assertSame($actuator, $command->getActuator());
    }

    public function testRequestWithoutActuatorFails(): void
    {
        [$gh] = $this->greenhouse();

        $this->expectException(NoActuatorException::class);

        $this->em->getRepository(IrrigationCommand::class)->request($gh, 60);
    }

    public function testInvalidDurationIsNotPersisted(): void
    {
        [$gh] = $this->greenhouse();
        $this->em->persist(new Actuator($gh, uniqid('act-', true)));
        $this->em->flush();
        $repo = $this->em->getRepository(IrrigationCommand::class);

        try {
            $repo->request($gh, 0);
            $this->fail('InvalidArgumentException attendue');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, $repo->count([]));
        }
    }

    public function testPendingForReturnsOnlyCommandsOfTheGreenhouse(): void
    {
        [$gh] = $this->greenhouse();
        [$other] = $this->greenhouse();
        foreach ([$gh, $other] as $greenhouse) {
            $this->em->persist(new Actuator($greenhouse, uniqid('act-', true)));
        }
        $this->em->flush();
        $repo = $this->em->getRepository(IrrigationCommand::class);
        $repo->request($gh, 30);
        $repo->request($gh, 60);
        $repo->request($other, 90);

        $pending = $repo->pendingFor($gh);

        $this->assertCount(2, $pending);
        $this->assertSame([30, 60], array_map(static fn (IrrigationCommand $c) => $c->getDurationSeconds(), $pending));
    }
}
