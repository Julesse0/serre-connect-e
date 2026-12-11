<?php

namespace App\Controller;

use App\Dto\DeviceKeyPayload;
use App\Entity\DeviceApiKey;
use App\Security\ApiUser;
use App\Service\DeviceKeyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Administration des clés d'API des devices (S12) : réservée à l'exploitant propriétaire de la serre.
 * Une identité de device (clé d'API) n'a pas ce rôle : elle ne peut pas créer ni révoquer de clés.
 */
#[Route('/v1/greenhouses/{greenhouseId}/device-keys', requirements: ['greenhouseId' => ApiController::INT_ID_REQUIREMENT])]
final class DeviceKeyController
{
    use ApiControllerSupport;

    private const ROLE_EXPLOITANT = 'ROLE_EXPLOITANT';

    public function __construct(private readonly DeviceKeyService $keys) {}

    #[Route('', methods: ['GET'])]
    public function list(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->keys->list(
            $greenhouseId, $user->getUserIdentifier(), $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (DeviceApiKey $key) => $this->key($key));
    }

    #[Route('', methods: ['POST'])]
    public function create(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] DeviceKeyPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        [$key, $plain] = $this->keys->create($greenhouseId, $user->getUserIdentifier(), (string) $payload->label);

        $response = $this->created(
            $this->key($key) + ['apiKey' => $plain],
            '/v1/greenhouses/'.$greenhouseId.'/device-keys/'.$key->getId(),
        );
        // La clé en clair ne doit être ni mise en cache ni rejouée.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/{keyId}', methods: ['DELETE'], requirements: ['keyId' => ApiController::INT_ID_REQUIREMENT])]
    public function revoke(int $greenhouseId, int $keyId, #[CurrentUser] ?ApiUser $user): Response
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $this->keys->revoke($greenhouseId, $user->getUserIdentifier(), $keyId);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function key(DeviceApiKey $key): array
    {
        return [
            'id' => $key->getId(),
            'greenhouseId' => $key->getGreenhouse()->getId(),
            'label' => $key->getLabel(),
            'prefix' => $key->getPrefix(),
            'createdAt' => $key->getCreatedAt()->format('Y-m-d\\TH:i:s\\Z'),
            'revokedAt' => $key->getRevokedAt()?->format('Y-m-d\\TH:i:s\\Z'),
        ];
    }
}
