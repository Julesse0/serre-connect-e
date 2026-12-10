<?php

namespace App\Service;

/** Lecture commune des paramètres `page` et `limit` des listes paginées. */
final class Pagination
{
    public const MAX_LIMIT = 100;

    /** @return array{0: int, 1: int} [page, limit] @throws \InvalidArgumentException */
    public static function parse(mixed $rawPage, mixed $rawLimit): array
    {
        $page = filter_var($rawPage, FILTER_VALIDATE_INT);
        $limit = filter_var($rawLimit, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1 || $page > 92233720368547759 || $limit === false || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('page doit être >= 1 et limit compris entre 1 et 100.');
        }
        return [$page, $limit];
    }

    /** @return array{items: list<mixed>, page: int, limit: int, total: int} */
    public static function data(array $items, int $page, int $limit, int $total): array
    {
        return ['items' => $items, 'page' => $page, 'limit' => $limit, 'total' => $total];
    }
}
