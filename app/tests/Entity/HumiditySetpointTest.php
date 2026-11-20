<?php

namespace App\Tests\Entity;

use App\Entity\Greenhouse;
use App\Entity\HumiditySetpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HumiditySetpointTest extends TestCase
{
    #[DataProvider('validValues')]
    public function testAcceptsValidValue(float $value): void
    {
        $setpoint = new HumiditySetpoint(new Greenhouse('test-owner', 'Serre'), $value);

        $this->assertSame($value, $setpoint->getValue());
    }

    public static function validValues(): iterable
    {
        yield 'minimum' => [0.0];
        yield 'milieu' => [55.5];
        yield 'maximum' => [100.0];
    }

    #[DataProvider('invalidValues')]
    public function testRejectsInvalidValue(float $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new HumiditySetpoint(new Greenhouse('test-owner', 'Serre'), $value);
    }

    public static function invalidValues(): iterable
    {
        yield 'négatif' => [-0.1];
        yield 'supérieur à 100' => [100.1];
        yield 'NAN' => [NAN];
    }
}
