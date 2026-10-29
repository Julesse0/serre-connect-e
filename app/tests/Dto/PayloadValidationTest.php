<?php

namespace App\Tests\Dto;

use App\Dto\GreenhousePayload;
use App\Dto\SensorPayload;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class PayloadValidationTest extends TestCase
{
    public function testGreenhouseNameIsRequiredAndLimited(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $payload = new GreenhousePayload();
        self::assertGreaterThan(0, count($validator->validate($payload)));
        $payload->name = str_repeat('a', 121);
        self::assertGreaterThan(0, count($validator->validate($payload)));
        $payload->name = 'Serre nord';
        self::assertCount(0, $validator->validate($payload));
    }

    public function testSensorTypeAndHardwareIdAreValidated(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $payload = new SensorPayload();
        $payload->type = 'unknown';
        $payload->hardwareId = '';
        self::assertGreaterThanOrEqual(2, count($validator->validate($payload)));
        $payload->type = 'soil_humidity';
        $payload->hardwareId = 'CAP-001';
        self::assertCount(0, $validator->validate($payload));
    }
}
