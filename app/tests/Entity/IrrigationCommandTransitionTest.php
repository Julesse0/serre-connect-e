<?php

namespace App\Tests\Entity;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use App\Enum\IrrigationStatus;
use PHPUnit\Framework\TestCase;

final class IrrigationCommandTransitionTest extends TestCase
{
    public function testValidTransitionsAreAccepted(): void
    {
        $command = new IrrigationCommand(new Actuator(new Greenhouse('test-owner', 'Serre test'), 'valve-test'), 30);
        $command->transitionTo(IrrigationStatus::Running);
        self::assertSame(IrrigationStatus::Running, $command->getStatus());
        $command->transitionTo(IrrigationStatus::Done);
        self::assertSame(IrrigationStatus::Done, $command->getStatus());
    }

    public function testTerminalStateCannotBeChanged(): void
    {
        $command = new IrrigationCommand(new Actuator(new Greenhouse('test-owner', 'Serre test'), 'valve-test'), 30);
        $command->transitionTo(IrrigationStatus::Running);
        $command->transitionTo(IrrigationStatus::Failed);
        $this->expectException(\DomainException::class);
        $command->transitionTo(IrrigationStatus::Done);
    }

    public function testSameStateIsIdempotent(): void
    {
        $command = new IrrigationCommand(new Actuator(new Greenhouse('test-owner', 'Serre test'), 'valve-test'), 30);
        $command->transitionTo(IrrigationStatus::Pending);
        self::assertSame(IrrigationStatus::Pending, $command->getStatus());
    }
}
