<?php

namespace App\Tests\Controller;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\Measurement;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Tests\Security\JwtTestTokens;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;

final class ApiControllerTest extends WebTestCase
{
    use JwtTestTokens;

    private AbstractBrowser $client;
    private EntityManagerInterface $em;
    private string $testSubject;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->testSubject = 'integration-test-'.bin2hex(random_bytes(5));
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token($this->testSubject));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testHealthCheckDoesNotRequireAuthentication(): void
    {
        $this->client->request('GET', '/health/live');
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'ok'], json_decode($this->client->getResponse()->getContent(), true));
    }

    public function testIrrigationCreationRejectsReservedStatusField(): void
    {
        $greenhouse = $this->greenhouse();
        $actuator = new Actuator($greenhouse, 'reserved-'.bin2hex(random_bytes(5)));
        $this->em->persist($actuator);
        $this->em->flush();

        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands', [
            'durationSeconds' => 60,
            'status' => 'done',
        ]);

        self::assertProblem(400, $this->client);
        self::assertSame(0, $this->em->getRepository(\App\Entity\IrrigationCommand::class)->count([]));
    }

    public function testRateLimitReturns429AndRetryAfter(): void
    {
        for ($i = 0; $i < 21; ++$i) {
            $this->client->request('GET', '/v1/greenhouses');
        }

        self::assertProblem(429, $this->client);
        self::assertNotEmpty($this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testUnauthenticatedRefusalHasCorrelatableRequestId(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->client->request('GET', '/v1/greenhouses');

        self::assertProblem(401, $this->client);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $this->client->getResponse()->headers->get('X-Request-ID'));
    }

    public function testResponsesCarrySecurityHeaders(): void
    {
        // S10 : alertes ZAP 10021 (X-Content-Type-Options) et 10037 (X-Powered-By).
        $this->client->request('GET', '/v1/greenhouses');

        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame("default-src 'none'; frame-ancestors 'none'", $headers->get('Content-Security-Policy'));
        self::assertSame('same-origin', $headers->get('Cross-Origin-Resource-Policy'));
        self::assertFalse($headers->has('X-Powered-By'));
    }

    public function testErrorsOutsideV1AreProblemDetailsWithoutFrameworkTrace(): void
    {
        // S10 : alerte ZAP 100001. Une URL inconnue hors /v1 renvoyait la page HTML
        // de Symfony, qui expose en APP_ENV=dev la trace et les classes internes.
        $this->client->request('GET', '/WEB-INF/web.xml');

        self::assertProblem(404, $this->client);
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<html', $body);
        self::assertStringNotContainsString('Symfony', $body);
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
    }

    public function testUnauthorizedResponsesCarrySecurityHeaders(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->client->request('GET', '/v1/greenhouses');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
    }

    public function testV1ResponsesAnnounceDeprecationAndSuccessor(): void
    {
        $this->client->request('GET', '/v1/greenhouses');

        self::assertResponseIsSuccessful();
        self::assertSame('@1794873600', $this->client->getResponse()->headers->get('Deprecation'));
        self::assertSame('Wed, 17 Nov 2027 00:00:00 GMT', $this->client->getResponse()->headers->get('Sunset'));
        self::assertSame('</v2/greenhouses>; rel="successor-version"', $this->client->getResponse()->headers->get('Link'));
    }

    public function testMethodNotAllowedIncludesAllowHeader(): void
    {
        $this->client->request('QUERY', '/v1/greenhouses');

        self::assertProblem(405, $this->client);
        self::assertSame('GET, POST', $this->client->getResponse()->headers->get('Allow'));
    }

    public function testGreenhouseCollectionAndCrud(): void
    {
        $this->client->request('GET', '/v1/greenhouses?limit=101');
        self::assertProblem(400, $this->client);
        $this->client->request('GET', '/v1/greenhouses?page=9223372036854775808');
        self::assertProblem(400, $this->client);

        $this->client->jsonRequest('POST', '/v1/greenhouses', ['name' => 'Serre integration', 'unexpected' => true]);
        self::assertProblem(400, $this->client);

        $this->client->jsonRequest('POST', '/v1/greenhouses', ['name' => 'Serre integration']);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($this->client->getResponse()->headers->get('Location'));
        $greenhouse = json_decode($this->client->getResponse()->getContent(), true);
        $id = $greenhouse['id'];

        $this->client->request('GET', '/v1/greenhouses');
        self::assertResponseIsSuccessful();
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['total']);

        $this->client->jsonRequest('POST', '/v1/greenhouses', ['name' => 'Seconde serre']);
        self::assertResponseStatusCodeSame(201);
        $this->client->request('GET', '/v1/greenhouses?limit=1');
        self::assertNotEmpty(json_decode($this->client->getResponse()->getContent(), true)['links']['next'] ?? null);

        $this->client->request('GET', '/v1/greenhouses/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame('Serre integration', json_decode($this->client->getResponse()->getContent(), true)['name']);

        $this->client->jsonRequest('PUT', '/v1/greenhouses/'.$id, ['name' => 'Serre modifiée']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PUT', '/v1/greenhouses/999999999', ['name' => 'Absente']);
        self::assertProblem(404, $this->client);

        $this->client->request('GET', '/v1/greenhouses/999999999');
        self::assertProblem(404, $this->client);
        $this->client->request('GET', '/v1/greenhouses/2147483648');
        self::assertProblem(404, $this->client);

        $this->client->request('DELETE', '/v1/greenhouses/'.$id);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $this->client->request('DELETE', '/v1/greenhouses/'.$id);
        self::assertProblem(404, $this->client);
    }

    public function testSensorCollectionAndCrud(): void
    {
        $greenhouse = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/sensors';

        $this->client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSame(0, json_decode($this->client->getResponse()->getContent(), true)['total']);
        $this->client->request('GET', '/v1/greenhouses/999999999/sensors');
        self::assertProblem(404, $this->client);

        $hardwareId = 'it-'.bin2hex(random_bytes(6));
        $this->client->jsonRequest('POST', $base, ['type' => 'soil_humidity', 'hardwareId' => $hardwareId]);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($this->client->getResponse()->headers->get('Location'));
        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->client->request('GET', $base.'/'.$id);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PUT', $base.'/'.$id, ['type' => 'air_humidity', 'hardwareId' => $hardwareId.'-updated']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PUT', $base.'/999999999', ['type' => 'air_humidity', 'hardwareId' => 'missing']);
        self::assertProblem(404, $this->client);

        $this->client->request('GET', $base.'/999999999');
        self::assertProblem(404, $this->client);

        $this->client->request('DELETE', $base.'/'.$id);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('DELETE', $base.'/'.$id);
        self::assertProblem(404, $this->client);

        $this->client->jsonRequest('POST', $base, ['type' => 'soil_humidity', 'hardwareId' => 'duplicate']);
        self::assertResponseStatusCodeSame(201);
        $this->client->jsonRequest('POST', $base, ['type' => 'soil_humidity', 'hardwareId' => 'duplicate']);
        self::assertProblem(409, $this->client);
    }

    public function testActuatorEndpoints(): void
    {
        $greenhouse = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/actuators';
        $this->client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSame(0, json_decode($this->client->getResponse()->getContent(), true)['total']);
        $this->client->request('GET', '/v1/greenhouses/999999999/actuators');
        self::assertProblem(404, $this->client);

        $this->client->jsonRequest('POST', $base, ['hardwareId' => 'act-'.bin2hex(random_bytes(5))]);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($this->client->getResponse()->headers->get('Location'));
        $this->client->request('GET', $base);
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['total']);

        $this->client->jsonRequest('POST', $base, ['hardwareId' => '']);
        self::assertProblem(400, $this->client);
    }

    public function testMeasurementEndpoints(): void
    {
        [$greenhouse, $sensor] = $this->greenhouseAndSensor();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/measurements';
        $measurement = ['sensorId' => $sensor->getId(), 'value' => 23.5, 'measuredAt' => '2026-01-01T10:00:00Z'];

        $this->client->jsonRequest('POST', $base, ['measurements' => [$measurement]]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['accepted']);

        $integerFloatSensorId = json_encode(['measurements' => [[
            'sensorId' => (float) $sensor->getId(),
            'value' => 24.5,
            'measuredAt' => '2026-01-01T10:01:00Z',
        ]]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->client->request('POST', $base, [], [], ['CONTENT_TYPE' => 'application/json'], $integerFloatSensorId);
        self::assertResponseStatusCodeSame(201);

        $fractionalSensorId = '{"measurements":[{"sensorId":1.5,"value":24.5,"measuredAt":"2026-01-01T10:02:00Z"}]}';
        $this->client->request('POST', $base, [], [], ['CONTENT_TYPE' => 'application/json'], $fractionalSensorId);
        self::assertProblem(400, $this->client);

        $this->client->jsonRequest('POST', $base, ['measurements' => [['sensorId' => 999999, 'value' => 1, 'measuredAt' => '2026-01-01T10:00:00Z']]]);
        self::assertProblem(404, $this->client);

        $this->client->request('GET', $base.'/latest');
        self::assertResponseIsSuccessful();
        self::assertCount(1, json_decode($this->client->getResponse()->getContent(), true)['items']);
        $this->client->request('GET', '/v1/greenhouses/999999999/measurements/latest');
        self::assertProblem(404, $this->client);

        $this->client->request('GET', $base.'/history?granularity=hour&from=2026-01-01T00:00:00Z&to=2026-01-02T00:00:00Z');
        self::assertResponseIsSuccessful();
        self::assertCount(1, json_decode($this->client->getResponse()->getContent(), true)['items']);
        $this->client->request('GET', $base.'/history?granularity=day&from=2026-01-01T00:00:00Z&to=2026-01-01T00:00:00Z');
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true)['items']);
        $this->client->request('GET', $base.'/history?granularity=invalid&from=x&to=y');
        self::assertProblem(400, $this->client);
        $this->client->request('GET', $base.'/history?granularity=day&from=2000-01-01T00:00:01Z&to=');
        self::assertProblem(400, $this->client);
    }

    public function testSetpointEndpoints(): void
    {
        $greenhouse = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/humidity-setpoint';
        $this->client->request('GET', $base);
        self::assertProblem(404, $this->client);

        $this->client->jsonRequest('PUT', $base, ['value' => 65]);
        self::assertResponseIsSuccessful();
        self::assertEquals(65.0, json_decode($this->client->getResponse()->getContent(), true)['value']);

        $this->client->request('GET', $base);
        self::assertResponseStatusCodeSame(200);
        self::assertEquals(65.0, json_decode($this->client->getResponse()->getContent(), true)['value']);
        $etagA = $this->client->getResponse()->headers->get('ETag');
        self::assertNotEmpty($etagA);

        $this->client->request('GET', $base);
        $etagB = $this->client->getResponse()->headers->get('ETag');
        self::assertSame($etagA, $etagB);

        $this->client->request('GET', $base, [], [], ['HTTP_IF_NONE_MATCH' => $etagA]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $this->client->getResponse()->getContent());
        self::assertSame($etagA, $this->client->getResponse()->headers->get('ETag'));

        $this->client->jsonRequest('PUT', $base, ['value' => 70], ['HTTP_IF_MATCH' => $etagA]);
        self::assertResponseIsSuccessful();
        self::assertEquals(70.0, json_decode($this->client->getResponse()->getContent(), true)['value']);
        $etagAfterA = $this->client->getResponse()->headers->get('ETag');
        self::assertNotSame($etagA, $etagAfterA);

        $this->client->jsonRequest('PUT', $base, ['value' => 80], ['HTTP_IF_MATCH' => $etagB]);
        self::assertProblem(412, $this->client);
        $this->client->request('GET', $base);
        self::assertEquals(70.0, json_decode($this->client->getResponse()->getContent(), true)['value']);

        $this->client->jsonRequest('PUT', $base, ['value' => 80]);
        self::assertProblem(428, $this->client);
        $this->client->jsonRequest('PUT', $base, ['value' => 101], ['HTTP_IF_MATCH' => $etagAfterA]);
        self::assertProblem(400, $this->client);
    }

    public function testIrrigationCommandEndpoints(): void
    {
        $greenhouse = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands';
        $this->client->request('GET', $base.'?status=invalid');
        self::assertProblem(400, $this->client);
        $this->client->jsonRequest('POST', $base, ['durationSeconds' => 60]);
        self::assertProblem(409, $this->client);
        $this->client->request('POST', $base, [], [], ['CONTENT_TYPE' => 'application/json'], '{"durationSeconds":100.0}');
        self::assertProblem(409, $this->client);
        $this->client->request('POST', $base, [], [], ['CONTENT_TYPE' => 'application/json'], '{"durationSeconds":100.5}');
        self::assertProblem(400, $this->client);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $managedGreenhouse = $em->find(Greenhouse::class, $greenhouse->getId());
        self::assertNotNull($managedGreenhouse);
        $actuator = new Actuator($managedGreenhouse, 'act-'.bin2hex(random_bytes(5)));
        $em->persist($actuator);
        $em->flush();
        $this->client->request('GET', $base);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('POST', $base, ['durationSeconds' => 60]);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($this->client->getResponse()->headers->get('Location'));
        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->client->request('GET', $base.'/'.$id);
        self::assertResponseIsSuccessful();
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token($this->testSubject, ['ROLE_ACTIONNEUR'], 3600, $actuator->getId()));
        $this->client->jsonRequest('PATCH', $base.'/'.$id, ['status' => 'running']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PATCH', $base.'/'.$id, ['status' => 'done']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PATCH', $base.'/'.$id, ['status' => 'unknown']);
        self::assertProblem(400, $this->client);
        $this->client->jsonRequest('PATCH', $base.'/'.$id, ['status' => 'running']);
        self::assertProblem(409, $this->client);
        $this->client->request('GET', $base.'/999999999');
        self::assertProblem(404, $this->client);
    }

    private function greenhouse(): Greenhouse
    {
        $greenhouse = new Greenhouse($this->testSubject, 'Serre intégration');
        $this->em->persist($greenhouse);
        $this->em->flush();
        return $greenhouse;
    }

    /** @return array{Greenhouse, Sensor} */
    private function greenhouseAndSensor(): array
    {
        $greenhouse = $this->greenhouse();
        $sensor = new Sensor($greenhouse, SensorType::SoilHumidity, 'sensor-'.bin2hex(random_bytes(5)));
        $this->em->persist($sensor);
        $this->em->flush();
        return [$greenhouse, $sensor];
    }

    private static function assertProblem(int $status, AbstractBrowser $client): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString('application/problem+json', (string) $client->getResponse()->headers->get('Content-Type'));
        $problem = json_decode($client->getResponse()->getContent(), true);
        self::assertSame($status, $problem['status'] ?? null);
        if ($status === 400) {
            self::assertIsArray($problem['errors'] ?? null);
        }
    }
}
