<?php

namespace App\Service;

use App\Entity\WebhookDelivery;
use App\Entity\WebhookDeliveryAttempt;
use App\Entity\WebhookSubscription;
use App\Webhook\WebhookEventType;
use App\Webhook\WebhookSigner;
use App\Webhook\WebhookUrlValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Abonnements aux webhooks d'une serre et consultation du journal des livraisons (S12). */
final class WebhookService
{
    public const MAX_ACTIVE_PER_GREENHOUSE = 10;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GreenhouseService $greenhouses,
        private readonly WebhookUrlValidator $urls,
    ) {}

    /** @param list<string>|null $events @return array{0: WebhookSubscription, 1: string} l'abonnement et son secret en clair */
    public function subscribe(int $greenhouseId, string $ownerId, string $url, ?array $events): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        $this->urls->validate($url);
        $active = $this->em->getRepository(WebhookSubscription::class)->count(['greenhouse' => $greenhouse, 'disabledAt' => null]);
        if ($active >= self::MAX_ACTIVE_PER_GREENHOUSE) {
            throw new \DomainException('Une serre ne peut pas avoir plus de '.self::MAX_ACTIVE_PER_GREENHOUSE.' webhooks actifs.');
        }

        $secret = WebhookSigner::generateSecret();
        $subscription = new WebhookSubscription($greenhouse, $url, $secret, array_values($events ?? WebhookEventType::values()));
        $this->em->persist($subscription);
        $this->em->flush();

        return [$subscription, $secret];
    }

    /** @return array{items: list<WebhookSubscription>, page: int, limit: int, total: int} */
    public function list(int $greenhouseId, string $ownerId, mixed $rawPage, mixed $rawLimit): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        [$page, $limit] = Pagination::parse($rawPage, $rawLimit);
        $repo = $this->em->getRepository(WebhookSubscription::class);
        $criteria = ['greenhouse' => $greenhouse, 'disabledAt' => null];

        return Pagination::data($repo->findBy($criteria, ['id' => 'ASC'], $limit, ($page - 1) * $limit), $page, $limit, $repo->count($criteria));
    }

    public function unsubscribe(int $greenhouseId, string $ownerId, int $webhookId): void
    {
        $this->subscription($greenhouseId, $ownerId, $webhookId)->disable();
        $this->em->flush();
    }

    /**
     * Journal des livraisons d'un abonnement, les plus récentes d'abord, avec chaque tentative.
     * @return array{items: list<array{delivery: WebhookDelivery, attempts: list<WebhookDeliveryAttempt>}>, page: int, limit: int, total: int}
     */
    public function deliveries(int $greenhouseId, string $ownerId, int $webhookId, mixed $rawPage, mixed $rawLimit): array
    {
        $subscription = $this->subscription($greenhouseId, $ownerId, $webhookId);
        [$page, $limit] = Pagination::parse($rawPage, $rawLimit);
        $repo = $this->em->getRepository(WebhookDelivery::class);

        $deliveries = $repo->findBy(['subscription' => $subscription], ['id' => 'DESC'], $limit, ($page - 1) * $limit);
        $attempts = [];
        if ($deliveries !== []) {
            /** @var list<WebhookDeliveryAttempt> $rows */
            $rows = $this->em->createQuery('SELECT a FROM App\Entity\WebhookDeliveryAttempt a WHERE a.delivery IN (:d) ORDER BY a.attemptNumber')
                ->setParameter('d', $deliveries)->getResult();
            foreach ($rows as $row) {
                $attempts[$row->getDelivery()->getId()][] = $row;
            }
        }

        return Pagination::data(
            array_map(static fn (WebhookDelivery $d) => ['delivery' => $d, 'attempts' => $attempts[$d->getId()] ?? []], $deliveries),
            $page,
            $limit,
            $repo->count(['subscription' => $subscription]),
        );
    }

    private function subscription(int $greenhouseId, string $ownerId, int $webhookId): WebhookSubscription
    {
        $subscription = $this->em->getRepository(WebhookSubscription::class)->findOneBy([
            'id' => $webhookId,
            'greenhouse' => $this->greenhouses->get($greenhouseId, $ownerId),
            'disabledAt' => null,
        ]);

        return $subscription ?? throw new NotFoundHttpException('Webhook introuvable dans cette serre.');
    }
}
