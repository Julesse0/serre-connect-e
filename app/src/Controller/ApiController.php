<?php

namespace App\Controller;

use App\Dto\MeasurementInput;
use App\Dto\GreenhousePayload;
use App\Dto\SensorPayload;
use App\Dto\ActuatorPayload;
use App\Dto\HumiditySetpointPayload;
use App\Dto\IrrigationCommandPayload;
use App\Dto\IrrigationStatusPayload;
use App\Dto\MeasurementBatchPayload;
use App\Service\GreenhouseService;
use App\Service\SensorService;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpFoundation\Response;
use App\Entity\Actuator;
use App\Entity\Greenhouse;
use App\Entity\IrrigationCommand;
use App\Entity\Sensor;
use App\Enum\Granularity;
use App\Enum\IrrigationStatus;
use App\Enum\SensorType;
use App\Exception\InvalidBatchException;
use App\Repository\HumiditySetpointRepository;
use App\Repository\IrrigationCommandRepository;
use App\Repository\MeasurementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/v1')]
final class ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GreenhouseService $greenhouseService,
        private readonly SensorService $sensorService,
    ) {}

    #[Route('/greenhouses', methods: ['GET'])]
    public function listGreenhouses(Request $r): JsonResponse
    {
        [$page, $limit] = $this->pagination($r);
        $repo = $this->em->getRepository(Greenhouse::class);
        return $this->page($r, $repo->findBy([], ['id'=>'ASC'], $limit, ($page-1)*$limit), $page, $limit, $repo->count([]), fn(Greenhouse $g)=>$this->greenhouse($g));
    }

    #[Route('/greenhouses', methods: ['POST'])]
    public function createGreenhouse(#[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] GreenhousePayload $payload): JsonResponse
    {
        $g = $this->greenhouseService->create((string) $payload->name);
        return $this->created($this->greenhouse($g), '/v1/greenhouses/'.$g->getId());
    }

    #[Route('/greenhouses/{greenhouseId}', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function getGreenhouse(int $greenhouseId): JsonResponse { return $this->json($this->greenhouse($this->greenhouseService->get($greenhouseId))); }

    // Routes CRUD complémentaires au contrat initial, pour satisfaire l'exigence TP4.
    #[Route('/greenhouses/{greenhouseId}', methods: ['PUT'], requirements: ['greenhouseId'=>'\d+'])]
    public function updateGreenhouse(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] GreenhousePayload $payload): JsonResponse
    {
        return $this->json($this->greenhouse($this->greenhouseService->update($greenhouseId, (string) $payload->name)));
    }

    #[Route('/greenhouses/{greenhouseId}', methods: ['DELETE'], requirements: ['greenhouseId'=>'\d+'])]
    public function deleteGreenhouse(int $greenhouseId): JsonResponse { $this->greenhouseService->delete($greenhouseId); return new Response('', Response::HTTP_NO_CONTENT); }

    #[Route('/greenhouses/{greenhouseId}/sensors', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function listSensors(int $greenhouseId, Request $r): JsonResponse
    {
        $g=$this->greenhouseEntity($greenhouseId); [$page,$limit]=$this->pagination($r); $repo=$this->em->getRepository(Sensor::class);
        $criteria=['greenhouse'=>$g]; return $this->page($r, $repo->findBy($criteria,['id'=>'ASC'],$limit,($page-1)*$limit),$page,$limit,$repo->count($criteria),fn(Sensor $s)=>$this->sensor($s));
    }

    #[Route('/greenhouses/{greenhouseId}/sensors', methods: ['POST'], requirements: ['greenhouseId'=>'\d+'])]
    public function createSensor(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SensorPayload $payload): JsonResponse
    {
        $sensor = $this->sensorService->create($greenhouseId, (string) $payload->type, (string) $payload->hardwareId);
        return $this->created($this->sensor($sensor), '/v1/greenhouses/'.$greenhouseId.'/sensors/'.$sensor->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['GET'], requirements: ['greenhouseId'=>'\d+','sensorId'=>'\d+'])]
    public function getSensor(int $greenhouseId,int $sensorId): JsonResponse { return $this->json($this->sensor($this->sensorService->get($greenhouseId, $sensorId))); }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['PUT'], requirements: ['greenhouseId'=>'\d+','sensorId'=>'\d+'])]
    public function updateSensor(int $greenhouseId, int $sensorId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SensorPayload $payload): JsonResponse
    {
        $sensor = $this->sensorService->update($greenhouseId, $sensorId, (string) $payload->type, (string) $payload->hardwareId);
        return $this->json($this->sensor($sensor));
    }

    #[Route('/greenhouses/{greenhouseId}/sensors/{sensorId}', methods: ['DELETE'], requirements: ['greenhouseId'=>'\d+','sensorId'=>'\d+'])]
    public function deleteSensor(int $greenhouseId,int $sensorId): JsonResponse { $this->sensorService->delete($greenhouseId, $sensorId); return new Response('', Response::HTTP_NO_CONTENT); }

    #[Route('/greenhouses/{greenhouseId}/actuators', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function listActuators(int $greenhouseId,Request $r): JsonResponse
    {
        $g=$this->greenhouseEntity($greenhouseId); [$page,$limit]=$this->pagination($r); $repo=$this->em->getRepository(Actuator::class); $criteria=['greenhouse'=>$g];
        return $this->page($r, $repo->findBy($criteria,['id'=>'ASC'],$limit,($page-1)*$limit),$page,$limit,$repo->count($criteria),fn(Actuator $a)=>$this->actuator($a));
    }

    #[Route('/greenhouses/{greenhouseId}/actuators', methods: ['POST'], requirements: ['greenhouseId'=>'\d+'])]
    public function createActuator(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ActuatorPayload $payload): JsonResponse
    {
        $a = new Actuator($this->greenhouseEntity($greenhouseId), trim((string) $payload->hardwareId));
        $this->em->persist($a);
        $this->em->flush();
        return $this->created($this->actuator($a), '/v1/greenhouses/'.$greenhouseId.'/actuators/'.$a->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/measurements', methods: ['POST'], requirements: ['greenhouseId'=>'\d+'])]
    public function ingestMeasurements(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] MeasurementBatchPayload $payload, MeasurementRepository $measurements): JsonResponse
    {
        $inputs = [];
        foreach ($payload->measurements ?? [] as $i => $measurement) {
            try {
                $date = new \DateTimeImmutable($measurement['measuredAt']);
            } catch (\Throwable) {
                throw new InvalidBatchException("Date invalide à l'index $i.");
            }
            $value = (float) $measurement['value'];
            if (!is_finite($value)) {
                throw new InvalidBatchException("Valeur invalide à l'index $i.");
            }
            $inputs[] = new MeasurementInput((int) $measurement['sensorId'], $value, $date);
        }
        $count = $measurements->insertBatch($this->greenhouseEntity($greenhouseId), $inputs);
        return $this->json(['accepted' => $count], 201);
    }

    #[Route('/greenhouses/{greenhouseId}/measurements/latest', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function latestMeasurements(int $greenhouseId,MeasurementRepository $repo): JsonResponse
    {
        $items=array_map(fn($m)=>['sensorId'=>$m->sensorId,'type'=>$m->type->value,'value'=>$m->value,'measuredAt'=>$m->measuredAt->format('Y-m-d\TH:i:s\Z')],$repo->latestBySensor($this->greenhouseEntity($greenhouseId)));
        return $this->json(['items'=>$items]);
    }

    #[Route('/greenhouses/{greenhouseId}/measurements/history', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function measurementHistory(int $greenhouseId,Request $r,MeasurementRepository $repo): JsonResponse
    {
        try { $gran=Granularity::from((string)$r->query->get('granularity')); $from=new \DateTimeImmutable((string)$r->query->get('from')); $to=new \DateTimeImmutable((string)$r->query->get('to')); $type=$r->query->has('type')?SensorType::from((string)$r->query->get('type')):null; }
        catch(\Throwable) { throw new \InvalidArgumentException('granularity, from et to doivent être valides.'); }
        [$page,$limit]=$this->pagination($r); $data=$repo->history($this->greenhouseEntity($greenhouseId),$gran,$from,$to,$type,$page,$limit);
        return $this->json(['items'=>array_map(fn($m)=>['bucket'=>$m->bucket->format('Y-m-d\TH:i:s\Z'),'type'=>$m->type->value,'avg'=>$m->avg,'min'=>$m->min,'max'=>$m->max,'count'=>$m->count],$data->items),'page'=>$data->page,'limit'=>$data->limit,'total'=>$data->total,'links'=>$this->paginationLinks($r, $data->page, $data->limit, $data->total)]);
    }

    #[Route('/greenhouses/{greenhouseId}/humidity-setpoint', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function getSetpoint(int $greenhouseId,HumiditySetpointRepository $repo): JsonResponse
    {
        $g=$this->greenhouseEntity($greenhouseId); $s=$repo->current($g); if (!$s) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('Aucune consigne définie.'); return $this->json($this->setpoint($s));
    }

    #[Route('/greenhouses/{greenhouseId}/humidity-setpoint', methods: ['PUT'], requirements: ['greenhouseId'=>'\d+'])]
    public function putSetpoint(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] HumiditySetpointPayload $payload, HumiditySetpointRepository $repo): JsonResponse
    {
        $s = $repo->define($this->greenhouseEntity($greenhouseId), (float) $payload->value);
        return $this->json($this->setpoint($s));
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands', methods: ['GET'], requirements: ['greenhouseId'=>'\d+'])]
    public function listCommands(int $greenhouseId,Request $r): JsonResponse
    {
        $g=$this->greenhouseEntity($greenhouseId); [$page,$limit]=$this->pagination($r); $criteria=[];
        $qb=$this->em->getRepository(IrrigationCommand::class)->createQueryBuilder('c')->join('c.actuator','a')->where('a.greenhouse = :gh')->setParameter('gh',$g);
        if ($r->query->has('status')) { $st=IrrigationStatus::tryFrom((string)$r->query->get('status')); if(!$st) throw new \InvalidArgumentException('Statut invalide.'); $qb->andWhere('c.status = :status')->setParameter('status',$st); }
        $total=(int)(clone $qb)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult(); $items=$qb->select('c')->orderBy('c.id','ASC')->setFirstResult(($page-1)*$limit)->setMaxResults($limit)->getQuery()->getResult();
        return $this->page($r, $items,$page,$limit,$total,fn(IrrigationCommand $c)=>$this->command($c));
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands', methods: ['POST'], requirements: ['greenhouseId'=>'\d+'])]
    public function requestIrrigation(int $greenhouseId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] IrrigationCommandPayload $payload, IrrigationCommandRepository $repo): JsonResponse
    {
        $command = $repo->request($this->greenhouseEntity($greenhouseId), (int) $payload->durationSeconds);
        return $this->created($this->command($command), '/v1/greenhouses/'.$greenhouseId.'/irrigation-commands/'.$command->getId());
    }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands/{commandId}', methods: ['GET'], requirements: ['greenhouseId'=>'\d+','commandId'=>'\d+'])]
    public function getCommand(int $greenhouseId,int $commandId): JsonResponse { return $this->json($this->command($this->commandEntity($greenhouseId,$commandId))); }

    #[Route('/greenhouses/{greenhouseId}/irrigation-commands/{commandId}', methods: ['PATCH'], requirements: ['greenhouseId'=>'\d+','commandId'=>'\d+'])]
    public function updateCommand(int $greenhouseId, int $commandId, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] IrrigationStatusPayload $payload): JsonResponse
    {
        $status = IrrigationStatus::from((string) $payload->status);
        $command = $this->commandEntity($greenhouseId, $commandId);
        $command->transitionTo($status);
        $this->em->flush();
        return $this->json($this->command($command));
    }

    private function pagination(Request $r): array { $p=filter_var($r->query->get('page',1),FILTER_VALIDATE_INT); $l=filter_var($r->query->get('limit',50),FILTER_VALIDATE_INT); if(!$p||$p<1||!$l||$l<1||$l>100) throw new \InvalidArgumentException('page doit être >= 1 et limit compris entre 1 et 100.'); return [$p,$l]; }
    private function greenhouseEntity(int $id): Greenhouse { $e=$this->em->getRepository(Greenhouse::class)->find($id); if(!$e) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('Serre introuvable.'); return $e; }
    private function commandEntity(int $gid,int $cid): IrrigationCommand { $g=$this->greenhouseEntity($gid); $c=$this->em->getRepository(IrrigationCommand::class)->createQueryBuilder('c')->join('c.actuator','a')->where('c.id=:id')->andWhere('a.greenhouse=:gh')->setParameter('id',$cid)->setParameter('gh',$g)->getQuery()->getOneOrNullResult(); if(!$c) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('Commande introuvable dans cette serre.'); return $c; }
    private function greenhouse(Greenhouse $g): array { return ['id'=>$g->getId(),'name'=>$g->getName()]; }
    private function sensor(Sensor $s): array { return ['id'=>$s->getId(),'greenhouseId'=>$s->getGreenhouse()->getId(),'type'=>$s->getType()->value,'hardwareId'=>$s->getHardwareId()]; }
    private function actuator(Actuator $a): array { return ['id'=>$a->getId(),'greenhouseId'=>$a->getGreenhouse()->getId(),'hardwareId'=>$a->getHardwareId()]; }
    private function setpoint(\App\Entity\HumiditySetpoint $s): array { return ['greenhouseId'=>$s->getGreenhouse()->getId(),'value'=>$s->getValue(),'createdAt'=>$s->getCreatedAt()->format('Y-m-d\TH:i:s\Z')]; }
    private function command(IrrigationCommand $c): array { return ['id'=>$c->getId(),'actuatorId'=>$c->getActuator()->getId(),'status'=>$c->getStatus()->value,'durationSeconds'=>$c->getDurationSeconds(),'requestedAt'=>$c->getRequestedAt()->format('Y-m-d\TH:i:s\Z')]; }
    private function json(array $data,int $status=200): JsonResponse { return new JsonResponse($data,$status,['Content-Type'=>'application/json']); }
    private function created(array $data,string $location): JsonResponse { return new JsonResponse($data,201,['Content-Type'=>'application/json','Location'=>$location]); }
    private function page(Request $request, array $items, int $page, int $limit, int $total, callable $map): JsonResponse { return $this->json(['items'=>array_values(array_map($map,$items)),'page'=>$page,'limit'=>$limit,'total'=>$total,'links'=>$this->paginationLinks($request, $page, $limit, $total)]); }

    private function paginationLinks(Request $request, int $page, int $limit, int $total): array
    {
        $query = $request->query->all();
        $query['limit'] = $limit;
        $links = ['self' => $this->pageUrl($request->getPathInfo(), $query, $page)];
        if ($page > 1) { $links['previous'] = $this->pageUrl($request->getPathInfo(), $query, $page - 1); }
        if ($page * $limit < $total) { $links['next'] = $this->pageUrl($request->getPathInfo(), $query, $page + 1); }
        return $links;
    }

    private function pageUrl(string $path, array $query, int $page): string
    {
        $query['page'] = $page;
        return $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
