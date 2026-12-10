<?php

namespace App\Repository;

use App\Dto\AggregatedPoint;
use App\Dto\HistoryPage;
use App\Dto\LatestMeasurement;
use App\Dto\MeasurementInput;
use App\Entity\Greenhouse;
use App\Entity\Measurement;
use App\Enum\Granularity;
use App\Enum\SensorType;
use App\Exception\BatchTooLargeException;
use App\Exception\InvalidBatchException;
use App\Exception\SensorNotFoundException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Measurement> */
class MeasurementRepository extends ServiceEntityRepository
{
    public const MAX_BATCH_SIZE = 5000;
    public const MAX_PAGE_SIZE = 100;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Measurement::class);
    }

    /** Une seule mesure par capteur (la plus récente), sans hydrater les mesures. @return list<LatestMeasurement> */
    public function latestBySensor(Greenhouse $greenhouse): array
    {
        $rows = $this->conn()->fetchAllAssociative(
            'SELECT s.id AS sensor_id, s.type, l.value, l.measured_at
             FROM sensor s
             CROSS JOIN LATERAL (
                 SELECT value, measured_at FROM measurement
                 WHERE sensor_id = s.id ORDER BY measured_at DESC LIMIT 1
             ) l
             WHERE s.greenhouse_id = :gh
             ORDER BY s.id',
            ['gh' => $greenhouse->getId()]
        );

        return array_map(static fn (array $r) => new LatestMeasurement(
            (int) $r['sensor_id'],
            SensorType::from($r['type']),
            (float) $r['value'],
            self::fromDb($r['measured_at']),
        ), $rows);
    }

    /** Historique agrégé (moyenne/min/max/nombre) par heure ou par jour, paginé. Jamais de mesures brutes. */
    public function history(
        Greenhouse $greenhouse,
        Granularity $granularity,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?SensorType $type = null,
        int $page = 1,
        int $limit = 50,
    ): HistoryPage {
        if ($page < 1 || $limit < 1 || $limit > self::MAX_PAGE_SIZE) {
            throw new \InvalidArgumentException('page >= 1 et 1 <= limit <= ' . self::MAX_PAGE_SIZE);
        }
        if ($from >= $to) {
            // Une fenêtre vide ou inversée ne contient aucune mesure. Cette règle
            // permet aussi de représenter le cas from=to sans contrainte de schéma relationnelle.
            return new HistoryPage([], $page, $limit, 0);
        }

        $params = ['gh' => $greenhouse->getId(), 'from' => self::toDb($from), 'to' => self::toDb($to)];
        $typeFilter = '';
        if ($type !== null) {
            $typeFilter = ' AND s.type = :type';
            $params['type'] = $type->value;
        }

        $inner = sprintf(
            "SELECT date_trunc('%s', m.measured_at) AS bucket, s.type AS type,
                    AVG(m.value) AS avg, MIN(m.value) AS min, MAX(m.value) AS max, COUNT(*) AS count
             FROM measurement m JOIN sensor s ON s.id = m.sensor_id
             WHERE m.greenhouse_id = :gh AND m.measured_at >= :from AND m.measured_at < :to%s
             GROUP BY 1, 2",
            $granularity->value,
            $typeFilter
        );

        $rows = $this->conn()->fetchAllAssociative(
            "SELECT * FROM ($inner) a ORDER BY bucket, type LIMIT :limit OFFSET :offset",
            $params + ['limit' => $limit, 'offset' => ($page - 1) * $limit],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );
        $total = (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM ($inner) a", $params);

        return new HistoryPage(
            array_map(static fn (array $r) => new AggregatedPoint(
                self::fromDb($r['bucket']),
                SensorType::from($r['type']),
                (float) $r['avg'],
                (float) $r['min'],
                (float) $r['max'],
                (int) $r['count'],
            ), $rows),
            $page,
            $limit,
            $total,
        );
    }

    /**
     * Ingestion d'un lot en une seule requête SQL (donc atomique).
     *
     * Chaque mesure garde l'horodatage du device (`measured_at`) et reçoit l'horodatage serveur
     * (`received_at`). La clé (capteur, horodatage device) est unique : une mesure déjà connue, y
     * compris répétée dans le même lot, est ignorée sans erreur, donc rejouer un lot ne crée rien.
     *
     * @param list<MeasurementInput> $inputs
     * @return int nombre de mesures réellement créées (le reste du lot étaient des doublons)
     */
    public function insertBatch(Greenhouse $greenhouse, array $inputs, ?\DateTimeImmutable $receivedAt = null): int
    {
        if ($inputs === []) {
            throw new InvalidBatchException('Le lot est vide.');
        }
        if (count($inputs) > self::MAX_BATCH_SIZE) {
            throw new BatchTooLargeException('Un lot ne peut pas dépasser ' . self::MAX_BATCH_SIZE . ' mesures.');
        }

        $sensors = $values = $times = [];
        foreach ($inputs as $input) {
            if (!is_finite($input->value)) {
                throw new InvalidBatchException('Valeur de mesure invalide.');
            }
            $sensors[] = $input->sensorId;
            $values[] = $input->value;
            $times[] = '"' . self::toDb($input->measuredAt) . '"';
        }

        $ids = array_values(array_unique($sensors));
        $known = (int) $this->conn()->fetchOne(
            'SELECT COUNT(*) FROM sensor WHERE greenhouse_id = ? AND id IN (?)',
            [$greenhouse->getId(), $ids],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
        if ($known !== count($ids)) {
            throw new SensorNotFoundException('Un capteur est inconnu ou n\'appartient pas à cette serre.');
        }

        return (int) $this->conn()->executeStatement(
            'INSERT INTO measurement (sensor_id, greenhouse_id, value, measured_at, received_at)
             SELECT x.sid, :gh, x.val, x.ts, :received
             FROM unnest(CAST(:s AS integer[]), CAST(:v AS double precision[]), CAST(:t AS timestamp[])) AS x(sid, val, ts)
             ON CONFLICT (sensor_id, measured_at) DO NOTHING',
            [
                'gh' => $greenhouse->getId(),
                'received' => self::toDb($receivedAt ?? new \DateTimeImmutable('now')),
                's' => '{' . implode(',', $sensors) . '}',
                'v' => '{' . implode(',', $values) . '}',
                't' => '{' . implode(',', $times) . '}',
            ]
        );
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private static function toDb(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function fromDb(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
