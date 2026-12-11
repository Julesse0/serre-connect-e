<?php

namespace App\Tests\Repository;

use App\Dto\MeasurementInput;
use App\Entity\Sensor;
use App\Enum\Granularity;
use App\Enum\SensorType;
use App\Exception\BatchTooLargeException;
use App\Exception\InvalidBatchException;
use App\Exception\SensorNotFoundException;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class MeasurementRepositoryTest extends DatabaseTestCase
{
    public function testLatestReturnsOneValuePerSensor(): void
    {
        [$gh, $s] = $this->greenhouse(3);
        $this->measure($s[0], 20.0, '2026-10-01 10:00:00');
        $this->measure($s[0], 22.5, '2026-10-01 10:00:30');
        $this->measure($s[1], 60.0, '2026-10-01 10:00:00');
        $this->measure($s[2], 45.0, '2026-10-01 10:00:00');

        $latest = $this->measurements()->latestBySensor($gh);

        $this->assertCount(3, $latest);
        $this->assertSame(22.5, $latest[0]->value);
        $this->assertSame(SensorType::AirTemperature, $latest[0]->type);
        $this->assertSame('2026-10-01 10:00:30', $latest[0]->measuredAt->format('Y-m-d H:i:s'));
    }

    public function testLatestIsEmptyWithoutMeasurements(): void
    {
        [$gh] = $this->greenhouse();

        $this->assertSame([], $this->measurements()->latestBySensor($gh));
    }

    public function testLatestIgnoresOtherGreenhouses(): void
    {
        [$gh, $s] = $this->greenhouse(1);
        [, $otherSensors] = $this->greenhouse(1);
        $this->measure($otherSensors[0], 99.0, '2026-10-01 10:00:00');

        $this->assertSame([], $this->measurements()->latestBySensor($gh));
    }

    public function testHourlyAggregate(): void
    {
        [$gh, $s] = $this->greenhouse();
        $this->measure($s[2], 40, '2026-10-01 10:05:00');
        $this->measure($s[2], 60, '2026-10-01 10:35:00');
        $this->measure($s[2], 50, '2026-10-01 11:10:00');

        $page = $this->measurements()->history(
            $gh, Granularity::Hour, $this->utc('2026-10-01'), $this->utc('2026-10-02'), SensorType::SoilHumidity
        );

        $this->assertCount(2, $page->items);
        $this->assertSame('2026-10-01 10:00', $page->items[0]->bucket->format('Y-m-d H:i'));
        $this->assertSame(50.0, $page->items[0]->avg);
        $this->assertSame(40.0, $page->items[0]->min);
        $this->assertSame(60.0, $page->items[0]->max);
        $this->assertSame(2, $page->items[0]->count);
        $this->assertSame('2026-10-01 11:00', $page->items[1]->bucket->format('Y-m-d H:i'));
    }

    public function testDailyAggregate(): void
    {
        [$gh, $s] = $this->greenhouse();
        $this->measure($s[0], 10, '2026-10-01 08:00:00');
        $this->measure($s[0], 20, '2026-10-01 16:00:00');
        $this->measure($s[0], 30, '2026-10-02 09:00:00');

        $page = $this->measurements()->history(
            $gh, Granularity::Day, $this->utc('2026-10-01'), $this->utc('2026-10-03'), SensorType::AirTemperature
        );

        $this->assertCount(2, $page->items);
        $this->assertSame(15.0, $page->items[0]->avg);
        $this->assertSame(30.0, $page->items[1]->avg);
    }

    public function testHistoryWithoutTypeGroupsByType(): void
    {
        [$gh, $s] = $this->greenhouse(3);
        foreach ($s as $sensor) {
            $this->measure($sensor, 10, '2026-10-01 10:00:00');
        }

        $page = $this->measurements()->history($gh, Granularity::Hour, $this->utc('2026-10-01'), $this->utc('2026-10-02'));

        $this->assertSame(3, $page->total);
    }

    public function testHistoryWithEmptyOrReversedWindowReturnsNoResults(): void
    {
        [$gh] = $this->greenhouse();

        foreach ([['2026-10-02', '2026-10-02'], ['2026-10-03', '2026-10-02']] as [$from, $to]) {
            $page = $this->measurements()->history($gh, Granularity::Hour, $this->utc($from), $this->utc($to));

            $this->assertSame([], $page->items);
            $this->assertSame(0, $page->total);
        }
    }

    public function testPagination(): void
    {
        [$gh, $s] = $this->greenhouse();
        $start = $this->utc('2026-10-01');
        for ($i = 0; $i < 30; $i++) {
            $this->measure($s[0], $i, $start->modify("+$i hours")->format('Y-m-d H:i:s'));
        }

        $page = $this->measurements()->history(
            $gh, Granularity::Hour, $this->utc('2026-10-01'), $this->utc('2026-10-03'), SensorType::AirTemperature, 2, 10
        );

        $this->assertCount(10, $page->items);
        $this->assertSame(30, $page->total);
        $this->assertSame(2, $page->page);
        $this->assertSame(10, $page->limit);
        $this->assertSame('2026-10-01 10:00', $page->items[0]->bucket->format('Y-m-d H:i'));
    }

    #[DataProvider('invalidArguments')]
    public function testHistoryRejectsInvalidArguments(int $page, int $limit, string $from, string $to): void
    {
        [$gh] = $this->greenhouse();

        $this->expectException(\InvalidArgumentException::class);

        $this->measurements()->history($gh, Granularity::Hour, $this->utc($from), $this->utc($to), null, $page, $limit);
    }

    public static function invalidArguments(): iterable
    {
        yield 'page 0' => [0, 50, '2026-10-01', '2026-10-02'];
        yield 'limit 0' => [1, 0, '2026-10-01', '2026-10-02'];
        yield 'limit 101' => [1, 101, '2026-10-01', '2026-10-02'];
    }

    #[Group('perf')]
    public function testHundredThousandRawRowsAreServedAsSmallAggregate(): void
    {
        [$gh, $s] = $this->greenhouse();
        $this->em->getConnection()->executeStatement(
            sprintf(
                "INSERT INTO measurement (sensor_id, greenhouse_id, value, measured_at, received_at)
                 SELECT %d, %d, 40 + random() * 20, TIMESTAMP '2026-09-01 00:00:00' + i * INTERVAL '30 seconds', now()
                 FROM generate_series(0, 99999) AS i",
                $s[2]->getId(),
                $gh->getId()
            )
        );

        $start = microtime(true);
        $page = $this->measurements()->history(
            $gh, Granularity::Day, $this->utc('2026-09-01'), $this->utc('2026-10-10'), SensorType::SoilHumidity
        );
        $elapsed = microtime(true) - $start;

        $this->assertSame(35, $page->total);
        $this->assertLessThanOrEqual(100, count($page->items));
        $this->assertLessThan(1.0, $elapsed, 'Temps de réponse non maîtrisé');
    }

    /** @param list<Sensor> $sensors @return list<\App\Dto\MeasurementInput> */
    private function inputs(array $sensors, int $total): array
    {
        $base = $this->utc('2026-10-01');
        $inputs = [];
        for ($i = 0; $i < $total; $i++) {
            $inputs[] = new \App\Dto\MeasurementInput(
                $sensors[$i % count($sensors)]->getId(),
                40.0 + $i % 20,
                $base->modify('+' . (intdiv($i, count($sensors)) * 30) . ' seconds'),
            );
        }

        return $inputs;
    }

    public function testInsertsOneBatchFromTwentySensors(): void
    {
        [$gh, $s] = $this->greenhouse(20);

        $inserted = $this->measurements()->insertBatch($gh, $this->inputs($s, 20));

        $this->assertSame(20, $inserted);
        $this->assertSame(20, $this->countMeasurements());
    }

    public function testInsertsOneThousandMeasurementsQuickly(): void
    {
        [$gh, $s] = $this->greenhouse(20);
        $inputs = $this->inputs($s, 1000);

        $start = microtime(true);
        $inserted = $this->measurements()->insertBatch($gh, $inputs);
        $elapsed = microtime(true) - $start;

        $this->assertSame(1000, $inserted);
        $this->assertSame(1000, $this->countMeasurements());
        $this->assertLessThan(2.0, $elapsed);
    }

    public function testEmptyBatchIsRejected(): void
    {
        [$gh] = $this->greenhouse();

        $this->expectException(InvalidBatchException::class);

        $this->measurements()->insertBatch($gh, []);
    }

    public function testBatchAboveLimitIsRejected(): void
    {
        [$gh, $s] = $this->greenhouse(20);

        try {
            $this->measurements()->insertBatch($gh, $this->inputs($s, 5001));
            $this->fail('BatchTooLargeException attendue');
        } catch (BatchTooLargeException) {
            $this->assertSame(0, $this->countMeasurements());
        }
    }

    public function testSensorOfAnotherGreenhouseRejectsTheWholeBatch(): void
    {
        [$gh, $s] = $this->greenhouse(1);
        [, $other] = $this->greenhouse(1);

        try {
            $this->measurements()->insertBatch($gh, $this->inputs([$s[0], $other[0]], 2));
            $this->fail('InvalidBatchException attendue');
        } catch (SensorNotFoundException) {
            $this->assertSame(0, $this->countMeasurements(), 'Le lot doit être atomique');
        }
    }

    public function testNonFiniteValueIsRejected(): void
    {
        [$gh, $s] = $this->greenhouse(1);

        $this->expectException(InvalidBatchException::class);

        $this->measurements()->insertBatch($gh, [new \App\Dto\MeasurementInput($s[0]->getId(), NAN, $this->utc('2026-10-01'))]);
    }
}
