<?php

namespace App\Tests\Controller;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\Sensor;
use App\Enum\SensorType;
use App\Tests\Security\JwtTestTokens;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;

/** S12 — abonnements aux webhooks signés et événements déclenchés par l'ingestion et l'arrosage. */
final class WebhookEndpointsTest extends WebTestCase
{
    use JwtTestTokens;

    private const URL = 'https://93.184.216.34/hook';

    private AbstractBrowser $client;
    private EntityManagerInterface $em;
    private string $owner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->owner = 'wh-owner-'.bin2hex(random_bytes(5));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->asOwner();
    }

    public function testSubscriptionLifecycleAndSecretShownOnlyOnce(): void
    {
        [$greenhouse] = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/webhooks';

        $this->client->jsonRequest('POST', $base, ['url' => self::URL, 'events' => ['humidity.below_setpoint']]);
        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $created = $this->body();
        self::assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $created['secret']);
        self::assertSame(['humidity.below_setpoint'], $created['events']);
        self::assertSame(
            $created['secret'],
            $this->em->getConnection()->fetchOne('SELECT secret FROM webhook_subscription WHERE id = ?', [$created['id']]),
        );

        $this->client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSame($created['id'], $this->body()['items'][0]['id']);
        self::assertStringNotContainsString($created['secret'], (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $base.'/'.$created['id'].'/deliveries');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->body()['items']);

        $this->client->request('DELETE', $base.'/'.$created['id']);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', $base);
        self::assertSame([], $this->body()['items']);
        $this->client->request('GET', $base.'/'.$created['id'].'/deliveries');
        self::assertProblem(404);
    }

    public function testDefaultsToEveryEventWhenNoneIsRequested(): void
    {
        [$greenhouse] = $this->greenhouse();

        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/webhooks', ['url' => self::URL]);

        self::assertResponseStatusCodeSame(201);
        self::assertCount(3, $this->body()['events']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeUrls')]
    public function testUnsafeTargetsAreRefusedWith400(string $url): void
    {
        [$greenhouse] = $this->greenhouse();

        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/webhooks', ['url' => $url]);

        self::assertProblem(400);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM webhook_subscription WHERE greenhouse_id = ?', [$greenhouse->getId()]));
    }

    public static function unsafeUrls(): iterable
    {
        yield 'http' => ['http://93.184.216.34/hook'];
        yield 'loopback' => ['https://127.0.0.1/hook'];
        yield 'réseau privé' => ['https://192.168.1.10/hook'];
        yield 'métadonnées cloud' => ['https://169.254.169.254/latest/meta-data/'];
        yield 'localhost' => ['https://localhost/hook'];
    }

    public function testValidationOfEventsAndExtraFields(): void
    {
        [$greenhouse] = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/webhooks';

        $this->client->jsonRequest('POST', $base, ['url' => self::URL, 'events' => ['inconnu']]);
        self::assertProblem(400);
        $this->client->jsonRequest('POST', $base, ['url' => self::URL, 'events' => []]);
        self::assertProblem(400);
        $this->client->jsonRequest('POST', $base, ['url' => self::URL, 'secret' => 'choisi-par-le-client']);
        self::assertProblem(400);
        $this->client->jsonRequest('POST', $base, ['url' => '']);
        self::assertProblem(400);
    }

    public function testOnlyTheOwnerExploitantMayManageWebhooks(): void
    {
        [$greenhouse] = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/webhooks';

        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token('intrus-'.bin2hex(random_bytes(4)), ['ROLE_EXPLOITANT'])]);
        $this->client->jsonRequest('POST', $base, ['url' => self::URL]);
        self::assertProblem(404);
        $this->client->request('GET', $base);
        self::assertProblem(404);

        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($this->owner, ['ROLE_PASSERELLE'])]);
        $this->client->request('GET', $base);
        self::assertProblem(403);
    }

    public function testHumidityBelowSetpointQueuesOneDeliveryAndThrottlesRepeats(): void
    {
        [$greenhouse, $soil] = $this->greenhouse();
        $base = '/v1/greenhouses/'.$greenhouse->getId();
        $webhookId = $this->subscribe($greenhouse, ['humidity.below_setpoint']);
        $this->client->jsonRequest('PUT', $base.'/humidity-setpoint', ['value' => 60]);
        self::assertResponseIsSuccessful();
        $key = $this->deviceKey($greenhouse);

        // Au-dessus de la consigne : aucune alerte.
        $this->ingest($key, $greenhouse, $soil, 64.0, '2026-12-10T10:00:00Z');
        self::assertSame(0, $this->deliveryCount($webhookId));

        // Sous la consigne : une livraison est mise en file avec le détail de la mesure.
        $this->ingest($key, $greenhouse, $soil, 41.5, '2026-12-10T10:00:30Z');
        self::assertSame(1, $this->deliveryCount($webhookId));
        $this->asOwner();
        $this->client->request('GET', $base.'/webhooks/'.$webhookId.'/deliveries');
        $delivery = $this->body()['items'][0];
        self::assertSame('humidity.below_setpoint', $delivery['type']);
        self::assertSame('pending', $delivery['status']);
        self::assertMatchesRegularExpression('/^evt_/', $delivery['eventId']);

        $payload = json_decode((string) $this->em->getConnection()->fetchOne('SELECT body FROM webhook_delivery WHERE subscription_id = ?', [$webhookId]), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($greenhouse->getId(), $payload['greenhouseId']);
        self::assertEquals(['sensorId' => $soil->getId(), 'value' => 41.5, 'setpoint' => 60.0, 'measuredAt' => '2026-12-10T10:00:30Z'], $payload['data']);

        // Le capteur reste sec : pas de seconde notification pendant la fenêtre d'alerte.
        $this->ingest($key, $greenhouse, $soil, 40.0, '2026-12-10T10:01:00Z');
        self::assertSame(1, $this->deliveryCount($webhookId));
    }

    public function testNoAlertWithoutSetpointAndNoEventForUnsubscribedTypes(): void
    {
        [$greenhouse, $soil] = $this->greenhouse();
        $webhookId = $this->subscribe($greenhouse, ['irrigation.command.created']);
        $key = $this->deviceKey($greenhouse);

        $this->ingest($key, $greenhouse, $soil, 10.0, '2026-12-10T10:00:00Z');
        self::assertSame(0, $this->deliveryCount($webhookId), 'Pas de consigne, pas d\'alerte.');

        $this->asOwner();
        $this->client->jsonRequest('PUT', '/v1/greenhouses/'.$greenhouse->getId().'/humidity-setpoint', ['value' => 60]);
        $this->ingest($key, $greenhouse, $soil, 10.0, '2026-12-10T10:00:30Z');
        self::assertSame(0, $this->deliveryCount($webhookId), 'L\'abonné n\'a pas demandé cet événement.');
    }

    public function testIrrigationCommandEventsAreQueued(): void
    {
        [$greenhouse] = $this->greenhouse();
        $actuator = new Actuator($greenhouse, 'wh-act-'.bin2hex(random_bytes(4)));
        $this->em->persist($actuator);
        $this->em->flush();
        $webhookId = $this->subscribe($greenhouse, ['irrigation.command.created', 'irrigation.command.status_changed']);
        $base = '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands';

        $this->client->jsonRequest('POST', $base, ['durationSeconds' => 120]);
        self::assertResponseStatusCodeSame(201);
        $commandId = $this->body()['id'];

        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($this->owner, ['ROLE_ACTIONNEUR'], 3600, $actuator->getId())]);
        $this->client->jsonRequest('PATCH', $base.'/'.$commandId, ['status' => 'running']);
        self::assertResponseIsSuccessful();

        $types = $this->em->getConnection()->fetchFirstColumn('SELECT event_type FROM webhook_delivery WHERE subscription_id = ? ORDER BY id', [$webhookId]);
        self::assertSame(['irrigation.command.created', 'irrigation.command.status_changed'], $types);
    }

    // --- aides ---------------------------------------------------------------------------------------------

    /** @return array{0: Greenhouse, 1: Sensor} la serre et son capteur d'humidité du sol */
    private function greenhouse(): array
    {
        $greenhouse = new Greenhouse($this->owner, 'Serre webhooks');
        $this->em->persist($greenhouse);
        $sensor = new Sensor($greenhouse, SensorType::SoilHumidity, 'wh-'.bin2hex(random_bytes(6)));
        $this->em->persist($sensor);
        $this->em->flush();

        return [$greenhouse, $sensor];
    }

    /** @param list<string> $events */
    private function subscribe(Greenhouse $greenhouse, array $events): int
    {
        $this->asOwner();
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/webhooks', ['url' => self::URL, 'events' => $events]);
        self::assertResponseStatusCodeSame(201);

        return $this->body()['id'];
    }

    private function deviceKey(Greenhouse $greenhouse): string
    {
        $this->asOwner();
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/device-keys', ['label' => 'passerelle']);
        self::assertResponseStatusCodeSame(201);

        return $this->body()['apiKey'];
    }

    private function ingest(string $apiKey, Greenhouse $greenhouse, Sensor $sensor, float $value, string $at): void
    {
        $this->client->setServerParameters(['HTTP_X_API_KEY' => $apiKey]);
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/measurements', ['measurements' => [
            ['sensorId' => $sensor->getId(), 'value' => $value, 'measuredAt' => $at],
        ]]);
        self::assertResponseStatusCodeSame(201);
        $this->asOwner();
    }

    private function deliveryCount(int $webhookId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM webhook_delivery WHERE subscription_id = ?', [$webhookId]);
    }

    private function asOwner(): void
    {
        $this->client->setServerParameters(['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($this->owner, ['ROLE_EXPLOITANT'])]);
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertProblem(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }
}
