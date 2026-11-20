<?php

namespace App\Tests\Entity;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use App\Enum\IrrigationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IrrigationCommandTest extends TestCase
{
    private function actuator(): Actuator
    {
        return new Actuator(new Greenhouse('test-owner', 'Serre'), 'act-1');
    }

    public function testNewCommandIsPending(): void
    {
        $command = new IrrigationCommand($this->actuator(), 120);

        $this->assertSame(IrrigationStatus::Pending, $command->getStatus());
        $this->assertSame(120, $command->getDurationSeconds());
    }

    #[DataProvider('invalidDurations')]
    public function testRejectsInvalidDuration(int $duration): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new IrrigationCommand($this->actuator(), $duration);
    }

    public static function invalidDurations(): iterable
    {
        yield 'zéro' => [0];
        yield 'négatif' => [-5];
        yield 'trop long' => [3601];
    }
}
