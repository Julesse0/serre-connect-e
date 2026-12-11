<?php

namespace App\Webhook;

use App\Entity\Greenhouse;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookSubscription;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Enregistre un événement dans la boîte d'envoi (une livraison par abonné concerné). L'envoi lui-même
 * est fait plus tard par {@see WebhookDispatcher} : une requête d'ingestion ne dépend jamais de la
 * disponibilité du serveur d'un abonné.
 */
final class WebhookEventPublisher
{
    /** Pour une même serre et un même abonné, au plus une alerte d'humidité par fenêtre de cette durée. */
    public const ALERT_COOLDOWN_SECONDS = 900;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return int nombre de livraisons créées */
    public function publish(Greenhouse $greenhouse, WebhookEventType $type, array $data, ?\DateTimeImmutable $now = null, int $cooldownSeconds = 0): int
    {
        $now ??= new \DateTimeImmutable('@'.time());
        $created = 0;
        $eventId = 'evt_'.Uuid::v4()->toRfc4122();
        $body = json_encode([
            'id' => $eventId,
            'type' => $type->value,
            'createdAt' => $now->format('Y-m-d\TH:i:s\Z'),
            'greenhouseId' => $greenhouse->getId(),
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        /** @var list<WebhookSubscription> $subscriptions */
        $subscriptions = $this->em->getRepository(WebhookSubscription::class)->findBy(['greenhouse' => $greenhouse, 'disabledAt' => null]);
        foreach ($subscriptions as $subscription) {
            if (!in_array($type->value, $subscription->getEvents(), true)) {
                continue;
            }
            if ($cooldownSeconds > 0 && $this->alreadyNotified($subscription, $type, $now->modify("-{$cooldownSeconds} seconds"))) {
                continue;
            }
            $this->em->persist(new WebhookDelivery($subscription, $eventId, $type->value, $body, $now));
            ++$created;
        }
        if ($created > 0) {
            $this->em->flush();
        }

        return $created;
    }

    private function alreadyNotified(WebhookSubscription $subscription, WebhookEventType $type, \DateTimeImmutable $since): bool
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(d.id) FROM App\Entity\WebhookDelivery d WHERE d.subscription = :s AND d.eventType = :t AND d.createdAt > :since'
        )->setParameters(['s' => $subscription, 't' => $type->value, 'since' => $since])->getSingleScalarResult() > 0;
    }
}
