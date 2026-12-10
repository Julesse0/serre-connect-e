<?php

namespace App\Tests\Controller;

use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Tests\Security\JwtTestTokens;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;

/**
 * S12 — clés d'API des devices et endpoint d'ingestion de télémétrie.
 * Les quatre scénarios exigés par le TP : lot valide, lot trop gros, clé absente ou révoquée, rejeu idempotent.
 */
final class DeviceIngestionTest extends WebTestCase
{
    use JwtTestTokens;

    private AbstractBrowser $client;
    private EntityManagerInterface $em;
    private string $owner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->owner = 'iot-owner-'.bin2hex(random_bytes(5));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    // --- 1. lot valide -----------------------------------------------------------------------------------

    public function testValidBatchKeepsDeviceTimestampAndAddsServerTimestamp(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);

        $before = time();
        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => [
            ['sensorId' => $sensors[0]->getId(), 'value' => 21.4, 'measuredAt' => '2026-12-08T13:30:00Z'],
            ['sensorId' => $sensors[1]->getId(), 'value' => 61.2, 'measuredAt' => '2026-12-08T15:30:30+02:00'],
        ]]);

        self::assertResponseStatusCodeSame(201);
        $body = $this->body();
        self::assertSame(2, $body['accepted']);
        self::assertSame(0, $body['duplicates']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $body['receivedAt']);

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT measured_at, received_at FROM measurement WHERE greenhouse_id = ? ORDER BY sensor_id',
            [$greenhouse->getId()],
        );
        // L'horodatage du device est conservé (ramené en UTC), celui du serveur est ajouté.
        self::assertSame('2026-12-08 13:30:00', $rows[0]['measured_at']);
        self::assertSame('2026-12-08 13:30:30', $rows[1]['measured_at']);
        $received = (new \DateTimeImmutable($rows[0]['received_at'], new \DateTimeZone('UTC')))->getTimestamp();
        self::assertGreaterThanOrEqual($before, $received);
        self::assertLessThanOrEqual(time(), $received);
        self::assertSame($body['receivedAt'], gmdate('Y-m-d\TH:i:s\Z', $received));
    }

    // --- 2. lot trop gros ----------------------------------------------------------------------------------

    public function testOversizedBatchIsRejectedWith413AndStoresNothing(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);
        $measurements = [];
        for ($i = 0; $i < 5001; ++$i) {
            $measurements[] = ['sensorId' => $sensors[0]->getId(), 'value' => 20.0, 'measuredAt' => gmdate('Y-m-d\TH:i:s\Z', 1_780_000_000 + $i)];
        }

        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => $measurements]);

        self::assertProblem(413);
        self::assertSame(0, $this->countMeasurements($greenhouse));
    }

    public function testMalformedBatchIsRejectedWith400(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);

        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => [
            ['sensorId' => $sensors[0]->getId(), 'value' => 'chaud', 'measuredAt' => 'hier'],
        ]]);

        self::assertProblem(400);
        self::assertSame(0, $this->countMeasurements($greenhouse));
    }

    // --- 3. clé absente, inconnue ou révoquée --------------------------------------------------------------

    public function testMissingUnknownMalformedAndRevokedKeysAreRefusedWith401(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $payload = ['measurements' => [['sensorId' => $sensors[0]->getId(), 'value' => 20.0, 'measuredAt' => '2026-12-08T13:30:00Z']]];

        // Aucune identité du tout.
        $this->asAnonymous();
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $payload);
        self::assertProblem(401);

        // Clé bien formée mais inconnue, puis clé mal formée.
        foreach (['dev_00000000_'.str_repeat('A', 43), 'pas-une-cle'] as $bad) {
            $this->asDevice($bad);
            $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $payload);
            self::assertProblem(401);
        }

        // Clé valide, puis révoquée par l'exploitant : refusée dès la requête suivante.
        $key = $this->createKey($greenhouse, $keyId);
        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $payload);
        self::assertResponseStatusCodeSame(201);

        $this->asOwner();
        $this->client->request('DELETE', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys/'.$keyId);
        self::assertResponseStatusCodeSame(204);

        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $payload);
        self::assertProblem(401);
        self::assertSame(1, $this->countMeasurements($greenhouse), 'La clé révoquée n\'a rien pu écrire.');
    }

    // --- 4. rejeu idempotent -------------------------------------------------------------------------------

    public function testReplayingTheSameBatchCreatesNothingMore(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);
        $batch = ['measurements' => [
            ['sensorId' => $sensors[0]->getId(), 'value' => 21.4, 'measuredAt' => '2026-12-08T13:30:00Z'],
            ['sensorId' => $sensors[0]->getId(), 'value' => 21.5, 'measuredAt' => '2026-12-08T13:30:30Z'],
            ['sensorId' => $sensors[1]->getId(), 'value' => 61.2, 'measuredAt' => '2026-12-08T13:30:00Z'],
        ]];

        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $batch);
        self::assertSame(['accepted' => 3, 'duplicates' => 0], array_intersect_key($this->body(), ['accepted' => 1, 'duplicates' => 1]));

        // Rejeu à l'identique (réponse perdue côté device) : succès, mais rien de plus en base.
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $batch);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['accepted' => 0, 'duplicates' => 3], array_intersect_key($this->body(), ['accepted' => 1, 'duplicates' => 1]));
        self::assertSame(3, $this->countMeasurements($greenhouse));

        // Lot qui chevauche l'ancien : seule la mesure nouvelle est créée ; la valeur déjà stockée n'est pas écrasée.
        $overlap = ['measurements' => [
            ['sensorId' => $sensors[0]->getId(), 'value' => 99.9, 'measuredAt' => '2026-12-08T13:30:30Z'],
            ['sensorId' => $sensors[0]->getId(), 'value' => 21.6, 'measuredAt' => '2026-12-08T13:31:00Z'],
        ]];
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), $overlap);
        self::assertSame(['accepted' => 1, 'duplicates' => 1], array_intersect_key($this->body(), ['accepted' => 1, 'duplicates' => 1]));
        self::assertSame(4, $this->countMeasurements($greenhouse));
        self::assertEqualsWithDelta(21.5, (float) $this->em->getConnection()->fetchOne(
            'SELECT value FROM measurement WHERE sensor_id = ? AND measured_at = ?', [$sensors[0]->getId(), '2026-12-08 13:30:30'],
        ), 0.0001);
    }

    public function testDuplicatesInsideOneBatchAreCountedOnce(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);
        $same = ['sensorId' => $sensors[0]->getId(), 'value' => 21.4, 'measuredAt' => '2026-12-08T13:30:00Z'];

        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => [$same, $same]]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['accepted' => 1, 'duplicates' => 1], array_intersect_key($this->body(), ['accepted' => 1, 'duplicates' => 1]));
        self::assertSame(1, $this->countMeasurements($greenhouse));
    }

    // --- gestion des clés ----------------------------------------------------------------------------------

    public function testKeyIsStoredAsHashAndShownOnlyOnce(): void
    {
        [$greenhouse] = $this->greenhouseWithSensors();

        $this->asOwner();
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys', ['label' => 'passerelle nord']);
        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $created = $this->body();
        self::assertMatchesRegularExpression('/^dev_[0-9a-f]{8}_[A-Za-z0-9_-]{43}$/', $created['apiKey']);
        self::assertSame(substr($created['apiKey'], 4, 8), $created['prefix']);

        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM device_api_key WHERE id = ?', [$created['id']]);
        self::assertSame(hash('sha256', $created['apiKey']), $row['key_hash']);
        self::assertStringNotContainsString($created['apiKey'], json_encode($row, JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys');
        self::assertResponseIsSuccessful();
        $list = $this->body();
        self::assertSame($created['id'], $list['items'][0]['id']);
        self::assertArrayNotHasKey('apiKey', $list['items'][0]);
        self::assertStringNotContainsString($created['apiKey'], (string) $this->client->getResponse()->getContent());
    }

    public function testKeyIsBoundToItsGreenhouse(): void
    {
        [$first] = $this->greenhouseWithSensors();
        [$second, $secondSensors] = $this->greenhouseWithSensors();
        $key = $this->createKey($first);

        // Même maraîcher, autre serre : la clé de la première ne l'ouvre pas.
        $this->asDevice($key);
        $this->client->jsonRequest('POST', $this->ingestUrl($second), ['measurements' => [
            ['sensorId' => $secondSensors[0]->getId(), 'value' => 20.0, 'measuredAt' => '2026-12-08T13:30:00Z'],
        ]]);

        self::assertProblem(404);
        self::assertSame(0, $this->countMeasurements($second));
    }

    public function testDeviceKeyCannotReadNorAdministrate(): void
    {
        [$greenhouse] = $this->greenhouseWithSensors();
        $key = $this->createKey($greenhouse);

        $this->asDevice($key);
        foreach ([
            ['GET', '/v1/greenhouses'],
            ['GET', '/v1/greenhouses/'.$greenhouse->getId().'/measurements/latest'],
            ['GET', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys'],
            ['POST', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys'],
        ] as [$method, $url]) {
            $this->client->jsonRequest($method, $url, $method === 'POST' ? ['label' => 'x'] : []);
            self::assertProblem(403);
        }
    }

    public function testAnotherOwnerCannotManageKeysOfThisGreenhouse(): void
    {
        [$greenhouse] = $this->greenhouseWithSensors();

        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token('intrus-'.bin2hex(random_bytes(4)), ['ROLE_EXPLOITANT'])]);
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys', ['label' => 'volée']);
        self::assertProblem(404);
        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys');
        self::assertProblem(404);
    }

    public function testKeyCreationRequiresExploitantRoleAndValidLabel(): void
    {
        [$greenhouse] = $this->greenhouseWithSensors();
        $url = '/v1/greenhouses/'.$greenhouse->getId().'/device-keys';

        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($this->owner, ['ROLE_PASSERELLE'])]);
        $this->client->jsonRequest('POST', $url, ['label' => 'x']);
        self::assertProblem(403);

        $this->asOwner();
        $this->client->jsonRequest('POST', $url, ['label' => '']);
        self::assertProblem(400);
        $this->client->jsonRequest('POST', $url, ['label' => 'ok', 'role' => 'admin']);
        self::assertProblem(400);
    }

    public function testDevicesHaveTheirOwnRateLimitQuota(): void
    {
        [$greenhouse, $sensors] = $this->greenhouseWithSensors();
        $one = $this->createKey($greenhouse);
        $two = $this->createKey($greenhouse);

        // Le limiteur par défaut en test est bas : on épuise le quota de la première clé...
        $this->asDevice($one);
        $status = 201;
        for ($i = 0; $i < 400 && $status !== 429; ++$i) {
            $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => [
                ['sensorId' => $sensors[0]->getId(), 'value' => 20.0, 'measuredAt' => gmdate('Y-m-d\TH:i:s\Z', 1_780_000_000 + $i)],
            ]]);
            $status = $this->client->getResponse()->getStatusCode();
        }
        self::assertSame(429, $status, 'La première clé finit par être limitée.');

        // ... sans gêner la seconde clé du même maraîcher.
        $this->asDevice($two);
        $this->client->jsonRequest('POST', $this->ingestUrl($greenhouse), ['measurements' => [
            ['sensorId' => $sensors[0]->getId(), 'value' => 20.0, 'measuredAt' => '2026-12-09T00:00:00Z'],
        ]]);
        self::assertResponseStatusCodeSame(201);
    }

    // --- aides ---------------------------------------------------------------------------------------------

    /** @return array{0: Greenhouse, 1: list<Sensor>} */
    private function greenhouseWithSensors(): array
    {
        $greenhouse = new Greenhouse($this->owner, 'Serre IoT');
        $this->em->persist($greenhouse);
        $sensors = [];
        foreach ([SensorType::AirTemperature, SensorType::SoilHumidity] as $type) {
            $sensor = new Sensor($greenhouse, $type, 'iot-'.bin2hex(random_bytes(6)));
            $this->em->persist($sensor);
            $sensors[] = $sensor;
        }
        $this->em->flush();

        return [$greenhouse, $sensors];
    }

    /** Crée une clé via l'API d'administration, comme le ferait l'exploitant, et renvoie la clé en clair. */
    private function createKey(Greenhouse $greenhouse, ?int &$keyId = null): string
    {
        $this->asOwner();
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys', ['label' => 'passerelle']);
        self::assertResponseStatusCodeSame(201);
        $body = $this->body();
        $keyId = $body['id'];

        return $body['apiKey'];
    }

    private function asOwner(): void
    {
        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($this->owner, ['ROLE_EXPLOITANT'])]);
    }

    private function asDevice(string $apiKey): void
    {
        $this->client->setServerParameters(['HTTP_X_API_KEY' => $apiKey]);
    }

    private function asAnonymous(): void
    {
        $this->client->setServerParameters([]);
    }

    private function ingestUrl(Greenhouse $greenhouse): string
    {
        return '/v1/greenhouses/'.$greenhouse->getId().'/measurements';
    }

    private function countMeasurements(Greenhouse $greenhouse): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM measurement WHERE greenhouse_id = ?', [$greenhouse->getId()]);
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertProblem(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($status, $this->body()['status'] ?? null);
    }
}
