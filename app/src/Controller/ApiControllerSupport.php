<?php

namespace App\Controller;

use App\Security\ApiUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Aides communes aux contrôleurs de l'API : contrôle de rôle, réponses JSON et pagination. */
trait ApiControllerSupport
{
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
