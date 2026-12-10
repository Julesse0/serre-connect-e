<?php

namespace App\Webhook;

use App\Entity\WebhookDelivery;
use App\Entity\WebhookDeliveryAttempt;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Livre les événements en attente, avec retries à backoff exponentiel et journal des tentatives.
 *
 * Chaque tentative envoie le même corps JSON, re-signé avec l'horodatage du moment : un retry tardif
 * n'est donc jamais refusé pour horodatage périmé, et `Webhook-Id` (identique d'une tentative à l'autre)
 * permet au récepteur de dédoublonner. Les redirections ne sont pas suivies, et les adresses privées
 * sont refusées au moment de la connexion (protection contre un DNS qui changerait après l'inscription).
 */
final class WebhookDispatcher
{
    public const MAX_ATTEMPTS = 6;
    /** Délai avant la tentative n+1 : 10 s, 20 s, 40 s, 80 s, 160 s (±20 %). */
    public const BASE_DELAY_SECONDS = 10;
    private const LEASE_SECONDS = 120;
    private const TIMEOUT_SECONDS = 5;

    private readonly HttpClientInterface $client;

    public function __construct(
        private readonly EntityManagerInterface $em,
        HttpClientInterface $client,
        #[Autowire('%env(bool:WEBHOOK_ALLOW_PRIVATE_TARGETS)%')]
        bool $allowPrivateTargets = false,
    ) {
        $this->client = $allowPrivateTargets ? $client : new NoPrivateNetworkHttpClient($client);
    }

    /** @return int nombre de livraisons traitées (réussies ou non) */
    public function deliverDue(int $limit = 50, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('@'.time());
        /** @var list<WebhookDelivery> $due */
        $due = $this->em->createQuery(
            'SELECT d, s FROM App\Entity\WebhookDelivery d JOIN d.subscription s
             WHERE d.status = :pending AND d.nextAttemptAt <= :now AND s.disabledAt IS NULL ORDER BY d.nextAttemptAt, d.id'
        )->setParameters(['pending' => WebhookDelivery::STATUS_PENDING, 'now' => $now])->setMaxResults($limit)->getResult();

        // Réservation : tant que ce worker travaille, un autre ne reprend pas les mêmes livraisons.
        foreach ($due as $delivery) {
            $delivery->lease($now->modify('+'.self::LEASE_SECONDS.' seconds'));
        }
        $this->em->flush();

        foreach ($due as $delivery) {
            $this->attempt($delivery, $now);
        }

        return count($due);
    }

    public function attempt(WebhookDelivery $delivery, \DateTimeImmutable $now): void
    {
        $subscription = $delivery->getSubscription();
        $body = $delivery->getBody();
        $timestamp = $now->getTimestamp();
        $started = microtime(true);
        $statusCode = null;
        $error = null;

        try {
            $response = $this->client->request('POST', $subscription->getUrl(), [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'SerreConnectee-Webhooks/1',
                    'Webhook-Id' => $delivery->getEventId(),
                    'Webhook-Signature' => WebhookSigner::header($subscription->getSecret(), $timestamp, $body),
                ],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS * 2,
                'max_redirects' => 0,
            ]);
            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                $error = 'Réponse HTTP '.$statusCode;
            }
        } catch (ExceptionInterface $exception) {
            // Le message ne contient ni le corps ni la signature ; on le borne pour le journal.
            $error = mb_substr('Échec de transport : '.$exception->getMessage(), 0, 200);
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        $success = $error === null;
        $attemptNumber = $delivery->getAttempts() + 1;
        $this->em->persist(new WebhookDeliveryAttempt($delivery, $attemptNumber, $now, $statusCode, $error, $durationMs));

        if ($success) {
            $delivery->markDelivered($now);
        } else {
            $delivery->markAttemptFailed(
                $now->modify('+'.self::backoffSeconds($attemptNumber).' seconds'),
                $attemptNumber >= self::MAX_ATTEMPTS,
            );
        }
        $this->em->flush();
    }

    /** Backoff exponentiel avec gigue : 10 s × 2^(n-1), ±20 %. */
    public static function backoffSeconds(int $attemptNumber): int
    {
        $base = self::BASE_DELAY_SECONDS * (2 ** max(0, $attemptNumber - 1));

        return (int) round($base * (0.8 + random_int(0, 400) / 1000));
    }
}
