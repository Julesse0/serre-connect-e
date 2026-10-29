<?php

namespace App\Tests\Security;

use App\Security\ApiUser;
use PHPUnit\Framework\TestCase;

final class ApiUserTest extends TestCase
{
    public function testApiRoleIsAlwaysPresent(): void
    {
        $user = new ApiUser('iot-device-1', ['ROLE_SENSOR']);
        self::assertSame('iot-device-1', $user->getUserIdentifier());
        self::assertContains('ROLE_API', $user->getRoles());
        self::assertContains('ROLE_SENSOR', $user->getRoles());
    }
}
