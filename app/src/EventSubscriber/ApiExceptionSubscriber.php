<?php

namespace App\EventSubscriber;

use App\Exception\BatchTooLargeException;
use App\Exception\InvalidBatchException;
use App\Exception\NoActuatorException;
use App\Exception\SensorNotFoundException;
use App\Exception\TooManySensorsException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onException', 20],
            KernelEvents::RESPONSE => ['onResponse', -10],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/v1/')) {
            return;
        }

        $successor = preg_replace('#^/v1(?=/|$)#', '/v2', $request->getPathInfo());
        $response = $event->getResponse();
        $response->headers->set('Deprecation', '@1794873600');
        $response->headers->set('Sunset', 'Wed, 17 Nov 2027 00:00:00 GMT');
        $response->headers->set('Link', sprintf('<%s>; rel="successor-version"', $successor));
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/v1')) {
            return;
        }

        $exception = $event->getThrowable();
        if ($exception instanceof AccessDeniedException) {
            return;
        }
        $status = match (true) {
            $exception instanceof BatchTooLargeException,
            $this->isBatchTooLargeValidation($exception) => 413,
            $exception instanceof ValidationFailedException => 400,
            $exception instanceof InvalidBatchException,
            $exception instanceof \InvalidArgumentException,
            $exception instanceof \JsonException,
            $exception instanceof ExtraAttributesException,
            $exception instanceof BadRequestHttpException => 400,
            $exception instanceof SensorNotFoundException => 404,
            $exception instanceof TooManySensorsException,
            $exception instanceof NoActuatorException,
            $exception instanceof \DomainException,
            $exception instanceof UniqueConstraintViolationException => 409,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => 500,
        };

        if ($status < 400 || $status > 599) {
            $status = 500;
        }

        if ($status >= 500) {
            // error_log écrit côté serveur ; la trace reste absente de la réponse HTTP.
            error_log(sprintf(
                "Erreur API non gérée [%s %s]: %s",
                $request->getMethod(),
                $request->getPathInfo(),
                (string) $exception,
            ));
        }

        $titles = [
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
            404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict',
            412 => 'Precondition Failed', 428 => 'Precondition Required',
            413 => 'Content Too Large', 415 => 'Unsupported Media Type',
            422 => 'Unprocessable Content', 429 => 'Too Many Requests',
            500 => 'Internal Server Error', 503 => 'Service Unavailable',
        ];
        $title = $titles[$status] ?? ($status >= 500 ? 'Server Error' : 'Request Error');
        $type = match ($status) {
            400, 422 => 'https://serre-connectee.example/problems/validation',
            401, 403 => 'https://serre-connectee.example/problems/authentication',
            404 => 'https://serre-connectee.example/problems/not-found',
            409 => 'https://serre-connectee.example/problems/conflict',
            413 => 'https://serre-connectee.example/problems/batch-too-large',
            default => $status >= 500 ? 'https://serre-connectee.example/problems/internal' : 'https://serre-connectee.example/problems/request',
        };

        $body = [
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'detail' => $status >= 500 ? 'Une erreur interne est survenue.' : $this->safeDetail($exception, $status),
            'instance' => $request->getPathInfo(),
        ];
        $errors = $this->validationErrors($exception);
        if ($status === 400 && $errors === []) {
            if ($exception instanceof BadRequestHttpException) {
                $errors[] = ['pointer' => '/', 'detail' => 'Le JSON est invalide, incomplet ou contient un champ inconnu.'];
            } elseif ($exception instanceof \InvalidArgumentException || $exception instanceof InvalidBatchException) {
                $errors[] = ['pointer' => '/', 'detail' => $exception->getMessage()];
            }
        }
        if ($status === 400 && $exception instanceof ExtraAttributesException) {
            foreach ($exception->getExtraAttributes() as $attribute) {
                $errors[] = [
                    'pointer' => '/' . str_replace(['~', '/'], ['~0', '~1'], $attribute),
                    'detail' => 'Champ inconnu.',
                ];
            }
        }
        if ($status === 400) {
            $body['errors'] = $errors;
        }

        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
        $headers['Content-Type'] = 'application/problem+json';
        $event->setResponse(new JsonResponse($body, $status, $headers));
    }


    private function isBatchTooLargeValidation(\Throwable $exception): bool
    {
        $current = $exception;
        while ($current !== null) {
            if ($current instanceof ValidationFailedException) {
                foreach ($current->getViolations() as $violation) {
                    if (str_contains($violation->getMessage(), '5000 mesures')) {
                        return true;
                    }
                }
            }
            $current = $current->getPrevious();
        }
        return false;
    }

    private function validationErrors(\Throwable $exception): array
    {
        $current = $exception;
        while ($current !== null) {
            if ($current instanceof ValidationFailedException) {
                $errors = [];
                foreach ($current->getViolations() as $violation) {
                    $errors[] = [
                        'pointer' => '/' . str_replace(['[', ']', '.'], ['/', '', '/'], ltrim($violation->getPropertyPath(), '.')),
                        'detail' => $violation->getMessage(),
                    ];
                }
                return $errors;
            }
            $current = $current->getPrevious();
        }
        return [];
    }

    private function safeDetail(\Throwable $exception, int $status): string
    {
        if ($status >= 500) {
            return 'Une erreur interne est survenue.';
        }
        if ($exception instanceof HttpExceptionInterface && $status === 404) {
            return 'La ressource demandée est introuvable.';
        }
        if ($status === 413) {
            return 'Un lot ne peut pas dépasser 5000 mesures.';
        }
        return $exception->getMessage() !== '' ? $exception->getMessage() : 'La requête ne peut pas être traitée.';
    }
}
