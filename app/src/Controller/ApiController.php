<?php

namespace App\Controller;

use App\Dto\ActuatorPayload;
use App\Dto\GreenhousePayload;
use App\Dto\HumiditySetpointPayload;
use App\Dto\IrrigationCommandPayload;
use App\Dto\IrrigationStatusPayload;
use App\Dto\MeasurementBatchPayload;
use App\Dto\SensorPayload;
use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\HumiditySetpoint;
use App\Entity\IrrigationCommand;
use App\Entity\Sensor;
use App\Security\ApiUser;
use App\Service\ApiOperationsService;
use App\Service\GreenhouseService;
use App\Service\SensorService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Rôles et contrôle d'accès (voir docs/design.md « Autorisation ») :
 *   - ROLE_EXPLOITANT  : le maraîcher propriétaire d'une serre — CRUD de ses serres, capteurs,
 *     actionneurs, consigne et commandes d'arrosage.
 *   - ROLE_PASSERELLE  : la passerelle IoT d'une serre — ingestion des mesures uniquement.
 *   - ROLE_ACTIONNEUR  : un actionneur enregistré — lecture et mise à jour de ses propres commandes.
 *
 * Deux contrôles indépendants s'appliquent à chaque opération :
 *   - niveau fonction (BFLA, API5) : `requireRole()` vérifie que l'identité porte l'un des rôles
 *     exigés par la matrice ci-dessus → 403 sinon ;
 *   - niveau objet (BOLA, API1) : chaque service reçoit l'identité du demandeur (`sub`) et ne charge
 *     que les serres dont elle est propriétaire → 404 sur celles d'un autre; un actionneur est en plus
 *     limité à son `device_id` actif.
 */
#[Route('/v1')]
final class ApiController
{
    private const INT_ID_REQUIREMENT = '(?:[1-9]|[1-9]\\d{1,8}|1\\d{9}|20\\d{8}|21[0-3]\\d{7}|214[0-6]\\d{6}|2147[0-3]\\d{5}|21474[0-7]\\d{4}|214748[0-2]\\d{3}|2147483[0-5]\\d{2}|21474836[0-3]\\d|214748364[0-7])';

    private const ROLE_EXPLOITANT = 'ROLE_EXPLOITANT';
    private const ROLE_PASSERELLE = 'ROLE_PASSERELLE';
    private const ROLE_ACTIONNEUR = 'ROLE_ACTIONNEUR';

    public function __construct(
        private readonly GreenhouseService $greenhouses,
        private readonly SensorService $sensors,
        private readonly ApiOperationsService $operations,
    ) {}

    #[Route('/greenhouses', methods: ['GET'])]
    public function listGreenhouses(Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->operations->listGreenhouses(
            $user->getUserIdentifier(), $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (Greenhouse $item) => $this->greenhouse($item));
    }

    #[Route('/greenhouses', methods: ['POST'])]
    public function createGreenhouse(#[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] GreenhousePayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $greenhouse = $this->greenhouses->create($user->getUserIdentifier(), (string) $payload->name);
        return $this->created($this->greenhouse($greenhouse), '/v1/greenhouses/'.$greenhouse->getId());
    }

    #[Route('/greenhouses/{greenhouseId}', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function getGreenhouse(int $greenhouseId, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->json($this->greenhouse($this->greenhouses->get($greenhouseId, $user->getUserIdentifier())));
    }

    #[Route('/greenhouses/{greenhouseId}', methods: ['PUT'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function updateGreenhouse(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] GreenhousePayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->json($this->greenhouse($this->greenhouses->update($greenhouseId, $user->getUserIdentifier(), (string) $payload->name)));
    }

    #[Route('/greenhouses/{greenhouseId}', methods: ['DELETE'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function deleteGreenhouse(int $greenhouseId, #[CurrentUser] ?ApiUser $user): Response
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $this->greenhouses->delete($greenhouseId, $user->getUserIdentifier());
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/greenhouses/{greenhouseId}/sensors', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function listSensors(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->operations->listSensors(
            $greenhouseId, $user->getUserIdentifier(), $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (Sensor $item) => $this->sensor($item));
    }

    #[Route('/greenhouses/{greenhouseId}/sensors', methods: ['POST'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function createSensor(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SensorPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $sensor = $this->sensors->create($greenhouseId, $user->getUserIdentifier(), (string) $payload->type, (string) $payload->hardwareId);
        return $this->created($this->sensor($sensor), '/v1/greenhouses/'.$greenhouseId.'/sensors/'.$sensor->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'sensorId' => self::INT_ID_REQUIREMENT])]
    public function getSensor(int $greenhouseId, int $sensorId, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->json($this->sensor($this->sensors->get($greenhouseId, $user->getUserIdentifier(), $sensorId)));
    }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['PUT'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'sensorId' => self::INT_ID_REQUIREMENT])]
    public function updateSensor(int $greenhouseId, int $sensorId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SensorPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $sensor = $this->sensors->update($greenhouseId, $user->getUserIdentifier(), $sensorId, (string) $payload->type, (string) $payload->hardwareId);
        return $this->json($this->sensor($sensor));
    }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['DELETE'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'sensorId' => self::INT_ID_REQUIREMENT])]
    public function deleteSensor(int $greenhouseId, int $sensorId, #[CurrentUser] ?ApiUser $user): Response
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $this->sensors->delete($greenhouseId, $user->getUserIdentifier(), $sensorId);
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/greenhouses/{greenhouseId}/actuators', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function listActuators(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        return $this->page($request, $this->operations->listActuators(
            $greenhouseId, $user->getUserIdentifier(), $request->query->get('page', 1), $request->query->get('limit', 50),
        ), fn (Actuator $item) => $this->actuator($item));
    }

    #[Route('/greenhouses/{greenhouseId}/actuators', methods: ['POST'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function createActuator(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ActuatorPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $actuator = $this->operations->createActuator($greenhouseId, $user->getUserIdentifier(), (string) $payload->hardwareId);
        return $this->created($this->actuator($actuator), '/v1/greenhouses/'.$greenhouseId.'/actuators/'.$actuator->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/actuators/{actuatorId}', methods: ['DELETE'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'actuatorId' => self::INT_ID_REQUIREMENT])]
    public function revokeActuator(int $greenhouseId, int $actuatorId, #[CurrentUser] ?ApiUser $user): Response
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $this->operations->revokeActuator($greenhouseId, $user->getUserIdentifier(), $actuatorId);
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/greenhouses/{greenhouseId}/measurements', methods: ['POST'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function ingestMeasurements(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] MeasurementBatchPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_PASSERELLE);
        return $this->json(['accepted' => $this->operations->ingestMeasurements($greenhouseId, $user->getUserIdentifier(), $payload)], Response::HTTP_CREATED);
    }

    #[Route('/greenhouses/{greenhouseId}/measurements/latest', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function latestMeasurements(int $greenhouseId, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $items = array_map(fn ($measurement) => [
            'sensorId' => $measurement->sensorId,
            'type' => $measurement->type->value,
            'value' => $measurement->value,
            'measuredAt' => $measurement->measuredAt->format('Y-m-d\\TH:i:s\\Z'),
        ], $this->operations->latestMeasurements($greenhouseId, $user->getUserIdentifier()));
        return $this->json(['items' => $items]);
    }

    #[Route('/greenhouses/{greenhouseId}/measurements/history', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function measurementHistory(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $data = $this->operations->measurementHistory($greenhouseId, $user->getUserIdentifier(), $request->query->all());
        return $this->json([
            'items' => array_map(fn ($point) => [
                'bucket' => $point->bucket->format('Y-m-d\\TH:i:s\\Z'),
                'type' => $point->type->value,
                'avg' => $point->avg,
                'min' => $point->min,
                'max' => $point->max,
                'count' => $point->count,
            ], $data->items),
            'page' => $data->page,
            'limit' => $data->limit,
            'total' => $data->total,
            'links' => $this->paginationLinks($request, $data->page, $data->limit, $data->total),
        ]);
    }

    #[Route('/greenhouses/{greenhouseId}/humidity-setpoint', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function getSetpoint(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT, self::ROLE_ACTIONNEUR);
        $setpoint = $this->operations->currentSetpoint($greenhouseId, $user->getUserIdentifier(), $this->actuatorDeviceId($user));
        $response = $this->json($this->setpoint($setpoint));
        $response->headers->set('ETag', $this->computeSetpointEtag($setpoint));
        $response->isNotModified($request);
        return $response;
    }

    #[Route('/greenhouses/{greenhouseId}/humidity-setpoint', methods: ['PUT'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function putSetpoint(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] HumiditySetpointPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $ownerId = $user->getUserIdentifier();

        $current = $this->operations->latestSetpoint($greenhouseId, $ownerId);
        if ($current !== null) {
            $ifMatch = $request->headers->get('If-Match');
            if ($ifMatch === null) {
                throw new HttpException(Response::HTTP_PRECONDITION_REQUIRED, 'If-Match est obligatoire pour modifier une consigne existante.');
            }
            if (!$this->ifMatchContains($ifMatch, $this->computeSetpointEtag($current))) {
                throw new PreconditionFailedHttpException('La consigne a été modifiée depuis sa dernière lecture.');
            }
        }

        $updated = $this->operations->defineSetpoint($greenhouseId, $ownerId, (float) $payload->value);
        $response = $this->json($this->setpoint($updated));
        $response->headers->set('ETag', $this->computeSetpointEtag($updated));
        return $response;
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function listCommands(int $greenhouseId, Request $request, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT, self::ROLE_ACTIONNEUR);
        return $this->page($request, $this->operations->listCommands(
            $greenhouseId,
            $user->getUserIdentifier(),
            $request->query->get('status'),
            $request->query->get('page', 1),
            $request->query->get('limit', 50),
            $this->actuatorDeviceId($user),
        ), fn (IrrigationCommand $item) => $this->command($item));
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands', methods: ['POST'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT])]
    public function requestIrrigation(int $greenhouseId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] IrrigationCommandPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT);
        $command = $this->operations->requestIrrigation($greenhouseId, $user->getUserIdentifier(), (int) $payload->durationSeconds);
        return $this->created($this->command($command), '/v1/greenhouses/'.$greenhouseId.'/irrigation-commands/'.$command->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands/{commandId}', methods: ['GET'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'commandId' => self::INT_ID_REQUIREMENT])]
    public function getCommand(int $greenhouseId, int $commandId, #[CurrentUser] ?ApiUser $user): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_EXPLOITANT, self::ROLE_ACTIONNEUR);
        return $this->json($this->command($this->operations->command($greenhouseId, $user->getUserIdentifier(), $commandId, $this->actuatorDeviceId($user))));
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands/{commandId}', methods: ['PATCH'], requirements: ['greenhouseId' => self::INT_ID_REQUIREMENT, 'commandId' => self::INT_ID_REQUIREMENT])]
    public function updateCommand(int $greenhouseId, int $commandId, #[CurrentUser] ?ApiUser $user, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] IrrigationStatusPayload $payload): JsonResponse
    {
        $user = $this->requireRole($user, self::ROLE_ACTIONNEUR);
        return $this->json($this->command($this->operations->updateCommand($greenhouseId, $user->getUserIdentifier(), $commandId, (string) $payload->status, $this->actuatorDeviceId($user))));
    }

    /**
     * Niveau fonction (BFLA, API5) : l'identité est déjà authentifiée par le firewall sur /v1 (sinon 401
     * avant même d'atteindre le contrôleur) ; il reste à vérifier qu'elle porte l'un des rôles exigés par
     * cette opération, sans quoi l'accès est refusé avec 403, que l'objet visé existe ou non.
     */
    private function requireRole(?ApiUser $user, string ...$roles): ApiUser
    {
        if ($user === null || !$user->hasAnyRole(...$roles)) {
            throw new AccessDeniedException('Rôle insuffisant pour cette action.');
        }
        return $user;
    }

    private function actuatorDeviceId(ApiUser $user): ?int
    {
        if (!$user->hasAnyRole(self::ROLE_ACTIONNEUR)) {
            return null;
        }
        return $user->getDeviceId() ?? throw new AccessDeniedException('Identité d’actionneur absente.');
    }

    private function greenhouse(Greenhouse $greenhouse): array
    {
        return ['id' => $greenhouse->getId(), 'name' => $greenhouse->getName()];
    }

    private function sensor(Sensor $sensor): array
    {
        return ['id' => $sensor->getId(), 'greenhouseId' => $sensor->getGreenhouse()->getId(), 'type' => $sensor->getType()->value, 'hardwareId' => $sensor->getHardwareId()];
    }

    private function actuator(Actuator $actuator): array
    {
        return ['id' => $actuator->getId(), 'greenhouseId' => $actuator->getGreenhouse()->getId(), 'hardwareId' => $actuator->getHardwareId()];
    }

    private function setpoint(HumiditySetpoint $setpoint): array
    {
        return ['greenhouseId' => $setpoint->getGreenhouse()->getId(), 'value' => $setpoint->getValue(), 'createdAt' => $setpoint->getCreatedAt()->format('Y-m-d\\TH:i:s\\Z')];
    }

    private function computeSetpointEtag(HumiditySetpoint $setpoint): string
    {
        $id = $setpoint->getId() ?? throw new \LogicException('Une consigne doit être persistée avant de générer son ETag.');
        return sprintf('"setpoint-%d"', $id);
    }

    private function ifMatchContains(string $ifMatch, string $etag): bool
    {
        foreach (explode(',', $ifMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }
        return false;
    }

    private function command(IrrigationCommand $command): array
    {
        return ['id' => $command->getId(), 'actuatorId' => $command->getActuator()->getId(), 'status' => $command->getStatus()->value, 'durationSeconds' => $command->getDurationSeconds(), 'requestedAt' => $command->getRequestedAt()->format('Y-m-d\\TH:i:s\\Z')];
    }

    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Content-Type' => 'application/json']);
    }

    private function created(array $data, string $location): JsonResponse
    {
        return new JsonResponse($data, Response::HTTP_CREATED, ['Content-Type' => 'application/json', 'Location' => $location]);
    }

    private function page(Request $request, array $data, callable $map): JsonResponse
    {
        return $this->json([
            'items' => array_values(array_map($map, $data['items'])),
            'page' => $data['page'],
            'limit' => $data['limit'],
            'total' => $data['total'],
            'links' => $this->paginationLinks($request, $data['page'], $data['limit'], $data['total']),
        ]);
    }

    private function paginationLinks(Request $request, int $page, int $limit, int $total): array
    {
        $query = $request->query->all();
        $query['limit'] = $limit;
        $links = ['self' => $this->pageUrl($request->getPathInfo(), $query, $page)];
        if ($page > 1) {
            $links['previous'] = $this->pageUrl($request->getPathInfo(), $query, $page - 1);
        }
        if ($page * $limit < $total) {
            $links['next'] = $this->pageUrl($request->getPathInfo(), $query, $page + 1);
        }
        return $links;
    }

    private function pageUrl(string $path, array $query, int $page): string
    {
        $query['page'] = $page;
        return $path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
