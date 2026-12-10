<?php

namespace App\Controller;

use App\Dto\WebhookPayload;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookDeliveryAttempt;
use App\Entity\WebhookSubscription;
use App\Security\ApiUser;
use App\Service\WebhookService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Webhooks signés d'une serre (S12) : réservés à l'exploitant propriétaire. */
#[Route('/v1/greenhouses/{greenhouseId}/webhooks', requirements: ['greenhouseId' => ApiController::INT_ID_REQUIREMENT])]
final class WebhookController
{
    use ApiControllerSupport;

    private const ROLE_EXPLOITANT = 'ROLE_EXPLOITANT';

    public function __construct(private readonly WebhookService $webhooks) {}

    #[Route('', methods: ['GET'])]
    public function list(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->webhooks->list(
            $greenhouseId, $user->getUserIdentifier(), $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (WebhookSubscription $subscription) => $this->subscription($subscription));
    }

    #[Route('', methods: ['POST'])]
    public function create(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] WebhookPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        [$subscription, $secret] = $this->webhooks->subscribe($greenhouseId, $user->getUserIdentifier(), (string) $payload->url, $payload->events);

        $response = $this->created(
            $this->subscription($subscription) + ['secret' => $secret],
            '/v1/greenhouses/'.$greenhouseId.'/webhooks/'.$subscription->getId(),
        );
        // Le secret n'est montré qu'ici : ni cache ni rejeu.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/{webhookId}', methods: ['DELETE'], requirements: ['webhookId' => ApiController::INT_ID_REQUIREMENT])]
    public function delete(int $greenhouseId, int $webhookId, #[CurrentUser] ?ApiUser $user): Response
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $this->webhooks->unsubscribe($greenhouseId, $user->getUserIdentifier(), $webhookId);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/{webhookId}/deliveries', methods: ['GET'], requirements: ['webhookId' => ApiController::INT_ID_REQUIREMENT])]
    public function deliveries(int $greenhouseId, int $webhookId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->webhooks->deliveries(
            $greenhouseId, $user->getUserIdentifier(), $webhookId, $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (array $row) => $this->delivery($row['delivery'], $row['attempts']));
    }

    private function subscription(WebhookSubscription $subscription): array
    {
        return [
            'id' => $subscription->getId(),
            'greenhouseId' => $subscription->getGreenhouse()->getId(),
            'url' => $subscription->getUrl(),
            'events' => $subscription->getEvents(),
            'createdAt' => $subscription->getCreatedAt()->format('Y-m-d\\TH:i:s\\Z'),
        ];
    }

    /** @param list<WebhookDeliveryAttempt> $attempts */
    private function delivery(WebhookDelivery $delivery, array $attempts): array
    {
        $format = static fn (?\DateTimeImmutable $date): ?string => $date?->format('Y-m-d\\TH:i:s\\Z');

        return [
            'id' => $delivery->getId(),
            'eventId' => $delivery->getEventId(),
            'type' => $delivery->getEventType(),
            'status' => $delivery->getStatus(),
            'attemptCount' => $delivery->getAttempts(),
            'createdAt' => $format($delivery->getCreatedAt()),
            'nextAttemptAt' => $delivery->getStatus() === WebhookDelivery::STATUS_PENDING ? $format($delivery->getNextAttemptAt()) : null,
            'deliveredAt' => $format($delivery->getDeliveredAt()),
            'attempts' => array_map(static fn (WebhookDeliveryAttempt $a) => [
                'attempt' => $a->getAttemptNumber(),
                'attemptedAt' => $format($a->getAttemptedAt()),
                'statusCode' => $a->getStatusCode(),
                'error' => $a->getError(),
                'durationMs' => $a->getDurationMs(),
            ], $attempts),
        ];
    }
}
