<?php

namespace App\Tests\Security;

use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;

/**
 * TP S8 — preuves des refus attendus : 401 (jeton absent, malformé, alg:none, signé par une autre clé,
 * expiré, mauvaise audience/émetteur), 403 (BFLA : rôle absent) et 404 (BOLA : objet d'un autre
 * utilisateur, en lecture et en écriture, y compris sur les sous-ressources et les listes).
 */
final class AuthenticationAuthorizationTest extends WebTestCase
{
    use JwtTestTokens;

    private AbstractBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    // --- 401 : vérification du jeton ---

    public function testRequestWithoutTokenIsRejected(): void
    {
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testRefusalReplacesNonOpaqueRequestId(): void
    {
        $this->client->request('GET', '/v1/greenhouses', [], [], ['HTTP_X_REQUEST_ID' => 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJhbGljZSJ9.signature']);

        self::assertProblem(401, $this->client);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $this->client->getResponse()->headers->get('X-Request-ID'));
    }

    public function testMalformedTokenIsRejected(): void
    {
        $this->authenticateAs($this->malformedToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testNoneAlgorithmTokenIsRejected(): void
    {
        $this->authenticateAs($this->noneAlgToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testTokenSignedByAnotherKeyIsRejected(): void
    {
        $this->authenticateAs($this->signedByAnotherKeyToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testExpiredTokenIsRejected(): void
    {
        $this->authenticateAs($this->expiredToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testTokenIssuedForAnotherAudienceIsRejected(): void
    {
        $this->authenticateAs($this->wrongAudienceToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    public function testTokenFromAnotherIssuerIsRejected(): void
    {
        $this->authenticateAs($this->wrongIssuerToken());
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(401, $this->client);
    }

    // --- 403 : autorisation au niveau fonction (BFLA, API5) ---

    public function testDeviceRoleCannotListGreenhouses(): void
    {
        $this->authenticateAs($this->token('device-1', ['ROLE_PASSERELLE']));
        $this->client->request('GET', '/v1/greenhouses');
        self::assertProblem(403, $this->client);
    }

    public function testExploitantCannotIngestMeasurements(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $this->authenticateAs($this->token('owner-a', ['ROLE_EXPLOITANT']));
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/measurements', ['measurements' => [['sensorId' => 1, 'value' => 1, 'measuredAt' => '2026-01-01T00:00:00Z']]]);
        self::assertProblem(403, $this->client);
    }

    public function testPasserelleCannotUpdateIrrigationCommandStatus(): void
    {
        [$greenhouse, $command] = $this->greenhouseWithPendingCommand('owner-a');
        $this->authenticateAs($this->token('owner-a', ['ROLE_PASSERELLE']));
        $this->client->jsonRequest('PATCH', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands/'.$command->getId(), ['status' => 'running']);
        self::assertProblem(403, $this->client);
    }

    public function testActuatorRoleCanUpdateIrrigationCommandStatus(): void
    {
        [$greenhouse, $command] = $this->greenhouseWithPendingCommand('owner-a');
        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR'], 3600, $command->getActuator()->getId()));
        $this->client->jsonRequest('PATCH', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands/'.$command->getId(), ['status' => 'running']);
        self::assertResponseIsSuccessful();
    }

    public function testActuatorCannotUpdateAnotherDevicesCommand(): void
    {
        [$greenhouse, $command] = $this->greenhouseWithPendingCommand('owner-a');
        $otherActuator = new Actuator($greenhouse, 'valve-'.bin2hex(random_bytes(5)));
        $this->em->persist($otherActuator);
        $this->em->flush();

        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR'], 3600, $otherActuator->getId()));
        $this->client->jsonRequest('PATCH', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands/'.$command->getId(), ['status' => 'running']);

        self::assertProblem(404, $this->client);
    }

    public function testActuatorCannotReplaySameStatusTransition(): void
    {
        [$greenhouse, $command] = $this->greenhouseWithPendingCommand('owner-a');
        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR'], 3600, $command->getActuator()->getId()));
        $path = '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands/'.$command->getId();

        $this->client->jsonRequest('PATCH', $path, ['status' => 'running']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PATCH', $path, ['status' => 'running']);

        self::assertProblem(409, $this->client);
    }

    public function testActuatorTokenWithoutDeviceIdentityIsRejected(): void
    {
        [$greenhouse] = $this->greenhouseWithPendingCommand('owner-a');
        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR']));
        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands');

        self::assertProblem(401, $this->client);
    }

    public function testActuatorCanOnlyListItsOwnCommands(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $firstActuator = new Actuator($greenhouse, 'valve-'.bin2hex(random_bytes(5)));
        $secondActuator = new Actuator($greenhouse, 'valve-'.bin2hex(random_bytes(5)));
        $this->em->persist($firstActuator);
        $this->em->persist($secondActuator);
        $firstCommand = new IrrigationCommand($firstActuator, 30);
        $secondCommand = new IrrigationCommand($secondActuator, 30);
        $this->em->persist($firstCommand);
        $this->em->persist($secondCommand);
        $this->em->flush();

        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR'], 3600, $firstActuator->getId()));
        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands');

        self::assertResponseIsSuccessful();
        $body = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame(1, $body['total']);
        self::assertSame($firstActuator->getId(), $body['items'][0]['actuatorId']);
    }

    public function testRevokedActuatorTokenCannotUpdateCommands(): void
    {
        [$greenhouse, $command] = $this->greenhouseWithPendingCommand('owner-a');
        $actuatorId = $command->getActuator()->getId();
        $this->authenticateAs($this->token('owner-a', ['ROLE_EXPLOITANT']));
        $this->client->request('DELETE', '/v1/greenhouses/'.$greenhouse->getId().'/actuators/'.$actuatorId);
        self::assertResponseStatusCodeSame(204);

        $this->authenticateAs($this->token('owner-a', ['ROLE_ACTIONNEUR'], 3600, $actuatorId));
        $this->client->jsonRequest('PATCH', '/v1/greenhouses/'.$greenhouse->getId().'/irrigation-commands/'.$command->getId(), ['status' => 'running']);

        self::assertProblem(404, $this->client);
    }

    // --- 404 : autorisation au niveau objet (BOLA, API1) ---

    public function testReadingAnotherOwnersGreenhouseIsNotFound(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $this->authenticateAs($this->token('owner-b', ['ROLE_EXPLOITANT']));
        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId());
        self::assertProblem(404, $this->client);
    }

    public function testWritingAnotherOwnersGreenhouseIsNotFound(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $this->authenticateAs($this->token('owner-b', ['ROLE_EXPLOITANT']));
        $this->client->jsonRequest('PUT', '/v1/greenhouses/'.$greenhouse->getId(), ['name' => 'Rebaptisée par un intrus']);
        self::assertProblem(404, $this->client);
    }

    public function testDeletingAnotherOwnersGreenhouseIsNotFound(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $this->authenticateAs($this->token('owner-b', ['ROLE_EXPLOITANT']));
        $this->client->request('DELETE', '/v1/greenhouses/'.$greenhouse->getId());
        self::assertProblem(404, $this->client);
    }

    public function testNestedResourceOfAnotherOwnerIsNotFound(): void
    {
        $greenhouse = $this->greenhouseOwnedBy('owner-a');
        $this->authenticateAs($this->token('owner-b', ['ROLE_EXPLOITANT']));
        $this->client->request('GET', '/v1/greenhouses/'.$greenhouse->getId().'/sensors');
        self::assertProblem(404, $this->client);
    }

    public function testDeviceRoleCannotActOnAnotherTenantsGreenhouse(): void
    {
        [$greenhouse] = $this->greenhouseWithPendingCommand('owner-a');
        $this->authenticateAs($this->token('owner-b', ['ROLE_PASSERELLE']));
        $this->client->jsonRequest('POST', '/v1/greenhouses/'.$greenhouse->getId().'/measurements', ['measurements' => [['sensorId' => 1, 'value' => 1, 'measuredAt' => '2026-01-01T00:00:00Z']]]);
        self::assertProblem(404, $this->client);
    }

    public function testGreenhouseListOnlyShowsOwnObjects(): void
    {
        $this->greenhouseOwnedBy('owner-a');
        $this->greenhouseOwnedBy('owner-a');
        $this->greenhouseOwnedBy('owner-b');

        $this->authenticateAs($this->token('owner-b', ['ROLE_EXPLOITANT']));
        $this->client->request('GET', '/v1/greenhouses');

        self::assertResponseIsSuccessful();
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['total']);
    }

    private function authenticateAs(string $token): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function greenhouseOwnedBy(string $ownerId): Greenhouse
    {
        $greenhouse = new Greenhouse($ownerId, 'Serre de '.$ownerId);
        $this->em->persist($greenhouse);
        $this->em->flush();
        return $greenhouse;
    }

    /** @return array{0: Greenhouse, 1: IrrigationCommand} */
    private function greenhouseWithPendingCommand(string $ownerId): array
    {
        $greenhouse = $this->greenhouseOwnedBy($ownerId);
        $actuator = new Actuator($greenhouse, 'valve-'.bin2hex(random_bytes(5)));
        $this->em->persist($actuator);
        $command = new IrrigationCommand($actuator, 60);
        $this->em->persist($command);
        $this->em->flush();
        return [$greenhouse, $command];
    }

    private static function assertProblem(int $status, AbstractBrowser $client): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString('application/problem+json', (string) $client->getResponse()->headers->get('Content-Type'));
        $problem = json_decode($client->getResponse()->getContent(), true);
        self::assertSame($status, $problem['status'] ?? null);
    }
}
