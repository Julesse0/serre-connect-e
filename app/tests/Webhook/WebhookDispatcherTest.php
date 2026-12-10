<?php

namespace App\Tests\Webhook;

use App\Entity\WebhookDelivery;
use App\Entity\WebhookDeliveryAttempt;
use App\Entity\WebhookSubscription;
use App\Tests\DatabaseTestCase;
use App\Webhook\WebhookDispatcher;
use App\Webhook\WebhookEventPublisher;
use App\Webhook\WebhookEventType;
use App\Webhook\WebhookSigner;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Livraison des webhooks : signature, retries avec backoff, journal, refus des cibles privées. */
final class WebhookDispatcherTest extends DatabaseTestCase
{
    private const URL = 'https://93.184.216.34/hook';
    private const SECRET = 'whsec_dispatcher_test';

    private \DateTimeImmutable $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = new \DateTimeImmutable('@1765200000');
    }

    public function testSuccessfulDeliveryIsSignedOverTheExactBodyAndLogged(): void
    {
        $delivery = $this->delivery();
        $seen = [];
        $dispatcher = $this->dispatcher(function (string $method, string $url, array $options) use (&$seen) {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];
            return new MockResponse('{"received":true}', ['http_code' => 200]);
        });

        self::assertSame(1, $dispatcher->deliverDue(now: $this->t0));

        self::assertSame('POST', $seen['method']);
        self::assertSame(self::URL, $seen['url']);
        $headers = $this->headers($seen['options']);
        self::assertSame($delivery->getEventId(), $headers['webhook-id']);
        self::assertSame(0, $seen['options']['max_redirects'], 'Aucune redirection n\'est suivie.');

        // Un récepteur recalcule la signature sur t.corps brut : elle doit correspondre.
        self::assertMatchesRegularExpression('/^t=(\d+),v1=([0-9a-f]{64})$/', $headers['webhook-signature']);
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $headers['webhook-signature'], $m);
        self::assertSame($this->t0->getTimestamp(), (int) $m[1]);
        self::assertSame($delivery->getBody(), $seen['options']['body']);
        self::assertSame(WebhookSigner::signature(self::SECRET, (int) $m[1], $delivery->getBody()), $m[2]);

        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_DELIVERED, $delivery->getStatus());
        self::assertSame(1, $delivery->getAttempts());
        $attempts = $this->attempts($delivery);
        self::assertCount(1, $attempts);
        self::assertSame(200, $attempts[0]->getStatusCode());
        self::assertNull($attempts[0]->getError());
    }

    public function testFailedDeliveriesAreRetriedWithGrowingBackoffUntilSuccess(): void
    {
        $delivery = $this->delivery();
        $signatures = [];
        $statuses = [503, 500, 200];
        $dispatcher = $this->dispatcher(function (string $method, string $url, array $options) use (&$signatures, &$statuses) {
            $signatures[] = $this->headers($options)['webhook-signature'];
            return new MockResponse('', ['http_code' => array_shift($statuses)]);
        });

        // 1re tentative : 503. La livraison reste en attente, la suivante est programmée dans ~10 s (±20 %).
        $dispatcher->deliverDue(now: $this->t0);
        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
        self::assertSame(1, $delivery->getAttempts());
        $firstDelay = $delivery->getNextAttemptAt()->getTimestamp() - $this->t0->getTimestamp();
        self::assertGreaterThanOrEqual(8, $firstDelay);
        self::assertLessThanOrEqual(12, $firstDelay);

        // Avant l'échéance, rien n'est renvoyé.
        self::assertSame(0, $dispatcher->deliverDue(now: $this->t0->modify('+5 seconds')));

        // 2e tentative : 500, délai doublé (~20 s).
        $t1 = $delivery->getNextAttemptAt();
        $dispatcher->deliverDue(now: $t1);
        $this->em->refresh($delivery);
        $secondDelay = $delivery->getNextAttemptAt()->getTimestamp() - $t1->getTimestamp();
        self::assertGreaterThanOrEqual(16, $secondDelay);
        self::assertLessThanOrEqual(24, $secondDelay);

        // 3e tentative : succès.
        $dispatcher->deliverDue(now: $delivery->getNextAttemptAt());
        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_DELIVERED, $delivery->getStatus());
        self::assertSame(3, $delivery->getAttempts());

        $journal = $this->attempts($delivery);
        self::assertSame([503, 500, 200], array_map(static fn (WebhookDeliveryAttempt $a) => $a->getStatusCode(), $journal));
        self::assertSame(['Réponse HTTP 503', 'Réponse HTTP 500', null], array_map(static fn (WebhookDeliveryAttempt $a) => $a->getError(), $journal));
        self::assertCount(3, array_unique($signatures), 'Chaque tentative est re-signée avec son propre horodatage.');
    }

    public function testDeliveryIsAbandonedAfterTheMaximumNumberOfAttempts(): void
    {
        $delivery = $this->delivery();
        $dispatcher = $this->dispatcher(static fn () => new MockResponse('', ['http_code' => 500]));

        $now = $this->t0;
        for ($i = 0; $i < WebhookDispatcher::MAX_ATTEMPTS; ++$i) {
            self::assertSame(1, $dispatcher->deliverDue(now: $now), "tentative ".($i + 1));
            $this->em->refresh($delivery);
            $now = $delivery->getNextAttemptAt();
        }

        self::assertSame(WebhookDelivery::STATUS_FAILED, $delivery->getStatus());
        self::assertSame(WebhookDispatcher::MAX_ATTEMPTS, $delivery->getAttempts());
        self::assertSame(0, $dispatcher->deliverDue(now: $now->modify('+1 day')), 'Une livraison abandonnée n\'est plus rejouée.');
    }

    public function testTransportErrorsAreJournaledWithoutLeakingTheSecret(): void
    {
        $delivery = $this->delivery();
        $dispatcher = $this->dispatcher(static fn () => new MockResponse('', ['error' => 'connexion refusée']));

        $dispatcher->deliverDue(now: $this->t0);

        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
        $attempt = $this->attempts($delivery)[0];
        self::assertNull($attempt->getStatusCode());
        self::assertStringContainsString('transport', (string) $attempt->getError());
        self::assertStringNotContainsString(self::SECRET, (string) $attempt->getError());
    }

    public function testRedirectionsAreNotFollowedNorTreatedAsSuccess(): void
    {
        $delivery = $this->delivery();
        $dispatcher = $this->dispatcher(static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://10.0.0.5/interne']]));

        $dispatcher->deliverDue(now: $this->t0);

        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
        self::assertSame(302, $this->attempts($delivery)[0]->getStatusCode());
    }

    public function testPrivateTargetsAreRefusedAtDeliveryTimeEvenIfStoredInDatabase(): void
    {
        // Un abonnement ancien ou altéré en base ne doit jamais permettre d'atteindre le réseau interne.
        $calls = 0;
        $delivery = $this->delivery('https://10.0.0.5/interne');
        $dispatcher = $this->dispatcher(function () use (&$calls) {
            ++$calls;
            return new MockResponse('', ['http_code' => 200]);
        });

        $dispatcher->deliverDue(now: $this->t0);

        self::assertSame(0, $calls, 'Aucune requête n\'est partie vers l\'adresse privée.');
        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
        self::assertNotNull($this->attempts($delivery)[0]->getError());
    }

    public function testTwoWorkersNeverSendTheSameDelivery(): void
    {
        $this->delivery();
        $calls = 0;
        $competitor = null;
        $first = $this->dispatcher(function () use (&$calls, &$competitor) {
            ++$calls;
            // Pendant l'envoi du premier worker, un second passe : la livraison est réservée, il ne la voit pas.
            self::assertSame(0, $competitor->deliverDue(now: $this->t0->modify('+1 second')));
            return new MockResponse('', ['http_code' => 200]);
        });
        $competitor = $this->dispatcher(function () use (&$calls) {
            ++$calls;
            return new MockResponse('', ['http_code' => 200]);
        });

        self::assertSame(1, $first->deliverDue(now: $this->t0));
        self::assertSame(1, $calls, 'Un seul envoi, malgré deux workers.');
    }

    public function testAnAbandonedReservationBecomesDueAgain(): void
    {
        // Le worker meurt pendant l'envoi : la réservation expire et la livraison est reprise, pas perdue.
        $delivery = $this->delivery();
        $crashing = $this->dispatcher(static fn () => throw new \RuntimeException('processus tué'));
        try {
            $crashing->deliverDue(now: $this->t0);
            self::fail('L\'exception inattendue doit remonter.');
        } catch (\RuntimeException) {
        }

        $healthy = $this->dispatcher(static fn () => new MockResponse('', ['http_code' => 200]));
        self::assertSame(0, $healthy->deliverDue(now: $this->t0->modify('+30 seconds')), 'Encore réservée.');
        self::assertSame(1, $healthy->deliverDue(now: $this->t0->modify('+2 minutes')));
        $this->em->refresh($delivery);
        self::assertSame(WebhookDelivery::STATUS_DELIVERED, $delivery->getStatus());
    }

    public function testAnUnresponsiveSubscriberDoesNotDelayOthersInThePass(): void
    {
        [$greenhouse] = $this->greenhouse(1);
        $dead = $this->subscription($greenhouse, 'https://93.184.216.34/mort', WebhookEventType::values());
        $alive = $this->subscription($greenhouse, 'https://93.184.216.35/vivant', WebhookEventType::values());
        for ($i = 0; $i < 5; ++$i) {
            $this->em->persist(new WebhookDelivery($dead, 'evt_dead'.$i, 'humidity.below_setpoint', '{}', $this->t0));
        }
        $good = new WebhookDelivery($alive, 'evt_alive', 'humidity.below_setpoint', '{}', $this->t0->modify('+1 second'));
        $this->em->persist($good);
        $this->em->flush();

        $deadCalls = 0;
        $dispatcher = $this->dispatcher(function (string $method, string $url) use (&$deadCalls) {
            if (str_contains($url, '/mort')) {
                ++$deadCalls;
                return new MockResponse('', ['error' => 'délai dépassé']);
            }
            return new MockResponse('', ['http_code' => 200]);
        });

        $dispatcher->deliverDue(now: $this->t0->modify('+2 seconds'));

        self::assertSame(1, $deadCalls, 'L\'abonné défaillant n\'est tenté qu\'une fois par passe.');
        $this->em->refresh($good);
        self::assertSame(WebhookDelivery::STATUS_DELIVERED, $good->getStatus());
    }

    public function testASubscriptionWithALargeBacklogCannotFillThePass(): void
    {
        [$greenhouse] = $this->greenhouse(1);
        $noisy = $this->subscription($greenhouse, 'https://93.184.216.34/bruyant', WebhookEventType::values());
        $quiet = $this->subscription($greenhouse, 'https://93.184.216.35/calme', WebhookEventType::values());
        for ($i = 0; $i < 30; ++$i) {
            $this->em->persist(new WebhookDelivery($noisy, 'evt_noisy'.$i, 'humidity.below_setpoint', '{}', $this->t0));
        }
        $this->em->persist(new WebhookDelivery($quiet, 'evt_quiet', 'humidity.below_setpoint', '{}', $this->t0->modify('+1 minute')));
        $this->em->flush();

        $urls = [];
        $dispatcher = $this->dispatcher(function (string $method, string $url) use (&$urls) {
            $urls[] = $url;
            return new MockResponse('', ['http_code' => 200]);
        });

        // Même avec une passe de 12 livraisons, le calme passe malgré les 30 en retard du bruyant.
        $dispatcher->deliverDue(limit: 12, now: $this->t0->modify('+2 minutes'));

        self::assertContains('https://93.184.216.35/calme', $urls);
        self::assertSame(WebhookDispatcher::MAX_PER_SUBSCRIPTION_PER_PASS, count(array_filter($urls, static fn ($u) => str_contains($u, 'bruyant'))));
    }

    public function testEachAttemptIsSignedWithTheTimeOfItsOwnAttempt(): void
    {
        $this->delivery();
        $seen = null;
        $dispatcher = $this->dispatcher(function (string $method, string $url, array $options) use (&$seen) {
            $seen = (int) preg_replace('/^.*t=(\d+),.*$/', '$1', $this->headers($options)['webhook-signature']);
            return new MockResponse('', ['http_code' => 200]);
        });

        $before = time();
        $dispatcher->deliverDue();

        self::assertGreaterThanOrEqual($before, $seen);
        self::assertLessThanOrEqual(time(), $seen);
    }

    public function testDisabledSubscriptionsReceiveNothing(): void
    {
        $delivery = $this->delivery();
        $delivery->getSubscription()->disable();
        $this->em->flush();
        $dispatcher = $this->dispatcher(static fn () => new MockResponse('', ['http_code' => 200]));

        self::assertSame(0, $dispatcher->deliverDue(now: $this->t0));
    }

    public function testPublisherCreatesOneDeliveryPerMatchingSubscriptionAndHonoursCooldown(): void
    {
        [$greenhouse] = $this->greenhouse(1);
        $all = $this->subscription($greenhouse, self::URL, WebhookEventType::values());
        $this->subscription($greenhouse, self::URL, [WebhookEventType::IrrigationCommandCreated->value]);
        $publisher = new WebhookEventPublisher($this->em);

        $created = $publisher->publish($greenhouse, WebhookEventType::HumidityBelowSetpoint, ['value' => 41.5], $this->t0, 900);
        self::assertSame(1, $created, 'Seul l\'abonnement qui demande cet événement est concerné.');

        // Pendant la fenêtre de 15 minutes, pas de seconde alerte pour le même abonné...
        self::assertSame(0, $publisher->publish($greenhouse, WebhookEventType::HumidityBelowSetpoint, ['value' => 40.0], $this->t0->modify('+14 minutes'), 900));
        // ... ensuite oui. Les autres événements ne sont jamais limités.
        self::assertSame(1, $publisher->publish($greenhouse, WebhookEventType::HumidityBelowSetpoint, ['value' => 39.0], $this->t0->modify('+16 minutes'), 900));
        self::assertSame(2, $publisher->publish($greenhouse, WebhookEventType::IrrigationCommandCreated, ['commandId' => 1], $this->t0));

        $body = json_decode((string) $this->em->getRepository(WebhookDelivery::class)->findOneBy(['subscription' => $all], ['id' => 'ASC'])->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('humidity.below_setpoint', $body['type']);
        self::assertMatchesRegularExpression('/^evt_[0-9a-f-]{36}$/', $body['id']);
        self::assertSame($greenhouse->getId(), $body['greenhouseId']);
        self::assertSame(['value' => 41.5], $body['data']);
    }

    // --- aides ---------------------------------------------------------------------------------------------

    private function dispatcher(callable $responses): WebhookDispatcher
    {
        return new WebhookDispatcher($this->em, new MockHttpClient($responses), false);
    }

    private function delivery(string $url = self::URL): WebhookDelivery
    {
        [$greenhouse] = $this->greenhouse(1);
        $subscription = $this->subscription($greenhouse, $url, WebhookEventType::values());
        $delivery = new WebhookDelivery($subscription, 'evt_test-'.bin2hex(random_bytes(4)), 'humidity.below_setpoint', '{"type":"humidity.below_setpoint","data":{"value":41.5}}', $this->t0);
        $this->em->persist($delivery);
        $this->em->flush();

        return $delivery;
    }

    /** @param list<string> $events */
    private function subscription($greenhouse, string $url, array $events): WebhookSubscription
    {
        $subscription = new WebhookSubscription($greenhouse, $url, self::SECRET, $events);
        $this->em->persist($subscription);
        $this->em->flush();

        return $subscription;
    }

    /** @return list<WebhookDeliveryAttempt> */
    private function attempts(WebhookDelivery $delivery): array
    {
        return $this->em->getRepository(WebhookDeliveryAttempt::class)->findBy(['delivery' => $delivery], ['attemptNumber' => 'ASC']);
    }

    /** En-têtes d'une requête sortante, en minuscules (le client HTTP les normalise en liste de lignes). */
    private function headers(array $options): array
    {
        $headers = [];
        foreach ($options['normalized_headers'] ?? [] as $name => $lines) {
            $headers[$name] = preg_replace('/^[^:]+:\s*/', '', $lines[0]);
        }

        return $headers;
    }
}
