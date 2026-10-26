<?php

namespace App\Tests\Repository;

use App\Entity\HumiditySetpoint;
use App\Tests\DatabaseTestCase;

class HumiditySetpointRepositoryTest extends DatabaseTestCase
{
    public function testDefinePersistsSetpoint(): void
    {
        [$gh] = $this->greenhouse();
        $repo = $this->em->getRepository(HumiditySetpoint::class);

        $setpoint = $repo->define($gh, 55.0);

        $this->assertNotNull($setpoint->getId());
        $this->assertSame(55.0, $repo->current($gh)->getValue());
    }

    public function testLatestSetpointWins(): void
    {
        [$gh] = $this->greenhouse();
        $repo = $this->em->getRepository(HumiditySetpoint::class);
        $repo->define($gh, 55.0);
        $repo->define($gh, 62.0);

        $this->assertSame(62.0, $repo->current($gh)->getValue());
    }

    public function testNoSetpointByDefault(): void
    {
        [$gh] = $this->greenhouse();

        $this->assertNull($this->em->getRepository(HumiditySetpoint::class)->current($gh));
    }

    public function testInvalidValueIsNotPersisted(): void
    {
        [$gh] = $this->greenhouse();
        $repo = $this->em->getRepository(HumiditySetpoint::class);

        try {
            $repo->define($gh, 150.0);
            $this->fail('InvalidArgumentException attendue');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, $repo->count([]));
        }
    }
}
