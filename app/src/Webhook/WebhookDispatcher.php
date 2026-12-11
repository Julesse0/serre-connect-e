<?php

namespace App\Webhook;

use App\Entity\WebhookDelivery;
use App\Entity\WebhookDeliveryAttempt;
use Doctrine\DBAL\ParameterType;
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
    /** Livraisons qu'un même abonnement peut occuper dans une passe : un gros retard chez l'un ne prive pas les autres. */
    public const MAX_PER_SUBSCRIPTION_PER_PASS = 10;
    private const TIMEOUT_SECONDS = 5;
    private const MAX_DURATION_SECONDS = 10;
    /** Durée de réservation d'UNE livraison : plus que le pire cas d'une tentative (MAX_DURATION_SECONDS), moins que le premier retry n'importe. */
    private const LEASE_SECONDS = 60;

    private readonly HttpClientInterface $client;

    public function __construct(
        private readonly EntityManagerInterface $em,
        HttpClientInterface $client,
        #[Autowire('%env(bool:WEBHOOK_ALLOW_PRIVATE_TARGETS)%')]
        bool $allowPrivateTargets = false,
    ) {
        $this->client = $allowPrivateTargets ? $client : new NoPrivateNetworkHttpClient($client);
    }

    /**
     * Traite les livraisons échues, une à une : chacune est réservée atomiquement juste avant son envoi
     * (deux workers ne prennent jamais la même) et signée avec l'heure de SA tentative, pas celle du début
     * de la passe. Un abonné qui échoue est mis de côté pour le reste de la passe : un point d'arrivée qui
     * ne répond pas coûte une tentative, pas dix secondes par livraison en attente.
     *
     * @param \DateTimeImmutable|null $now horloge imposée (tests) ; sinon l'heure réelle à chaque tentative
     * @return int nombre de livraisons tentées
     */
    public function deliverDue(int $limit = 50, ?\DateTimeImmutable $now = null): int
    {
        $clock = static fn (): \DateTimeImmutable => $now ?? new \DateTimeImmutable('@'.time());
        $attempted = 0;
        $suspended = [];

        foreach ($this->dueIds($limit, $clock()) as $id) {
            $delivery = $this->em->find(WebhookDelivery::class, $id);
            if ($delivery === null) {
                continue;
            }
            $subscriptionId = $delivery->getSubscription()->getId();
            if (isset($suspended[$subscriptionId]) || !$this->claim($delivery, $clock())) {
                continue;
            }

            $this->attempt($delivery, $clock());
            ++$attempted;
            if ($delivery->getStatus() === WebhookDelivery::STATUS_PENDING) {
                $suspended[$subscriptionId] = true;
            }
        }

        return $attempted;
    }

    /**
     * Identifiants des livraisons échues, au plus MAX_PER_SUBSCRIPTION_PER_PASS par abonnement, les plus
     * anciennes d'abord : un abonnement qui accumule du retard ne remplit pas à lui seul la passe.
     *
     * @return list<int>
     */
    private function dueIds(int $limit, \DateTimeImmutable $now): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM (
                 SELECT d.id, d.next_attempt_at,
                        ROW_NUMBER() OVER (PARTITION BY d.subscription_id ORDER BY d.next_attempt_at, d.id) AS rank
                 FROM webhook_delivery d
                 JOIN webhook_subscription s ON s.id = d.subscription_id
                 WHERE d.status = :pending AND d.next_attempt_at <= :now AND s.disabled_at IS NULL
             ) due
             WHERE rank <= :perSubscription
             ORDER BY next_attempt_at, id
             LIMIT :limit',
            ['pending' => WebhookDelivery::STATUS_PENDING, 'now' => self::toDb($now), 'perSubscription' => self::MAX_PER_SUBSCRIPTION_PER_PASS, 'limit' => $limit],
            ['perSubscription' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        ));
    }

    /**
     * Réservation atomique : `UPDATE ... WHERE next_attempt_at = <valeur lue>` ne réussit que pour un seul
     * worker. Si le processus meurt en cours d'envoi, la livraison redevient échue à la fin de la réservation.
     */
    private function claim(WebhookDelivery $delivery, \DateTimeImmutable $now): bool
    {
        $this->em->refresh($delivery);
        if ($delivery->getStatus() !== WebhookDelivery::STATUS_PENDING || $delivery->getNextAttemptAt() > $now) {
            return false;
        }

        $claimed = $this->em->getConnection()->executeStatement(
            'UPDATE webhook_delivery SET next_attempt_at = :lease WHERE id = :id AND status = :pending AND next_attempt_at = :expected',
            [
                'lease' => self::toDb($now->modify('+'.self::LEASE_SECONDS.' seconds')),
                'id' => $delivery->getId(),
                'pending' => WebhookDelivery::STATUS_PENDING,
                'expected' => self::toDb($delivery->getNextAttemptAt()),
            ],
        ) === 1;
        if ($claimed) {
            $this->em->refresh($delivery);
        }

        return $claimed;
    }

    private static function toDb(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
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
                'max_duration' => self::MAX_DURATION_SECONDS,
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
