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
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly TokenStorageInterface $tokenStorage) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onException', 20],
            KernelEvents::RESPONSE => ['onResponse', -10],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (self::isDebugToolPath($request->getPathInfo())) {
            return;
        }

        $response = $event->getResponse();
        // S10 (alertes ZAP 10021 et 10037) : en-têtes de sécurité d'une API JSON
        // (OWASP REST Security Cheat Sheet) et suppression de la signature PHP.
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        // Alerte ZAP 90004 (ZAP 2.17) : les réponses ne peuvent pas être chargées par une autre
        // origine en mode no-cors (<img>, <script>). Les appels fetch du front, en CORS, ne sont
        // pas concernés.
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        $response->headers->remove('X-Powered-By');
        if (\PHP_SAPI !== 'cli' && !headers_sent()) {
            header_remove('X-Powered-By');
        }

        if (!str_starts_with($request->getPathInfo(), '/v1/')) {
            return;
        }

        $successor = preg_replace('#^/v1(?=/|$)#', '/v2', $request->getPathInfo());
        $response->headers->set('Deprecation', '@1794873600');
        $response->headers->set('Sunset', 'Wed, 17 Nov 2027 00:00:00 GMT');
        $response->headers->set('Link', sprintf('<%s>; rel="successor-version"', $successor));
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        // S10 (alerte ZAP 100001) : toute erreur, y compris hors /v1 (URL inconnue,
        // sondes /WEB-INF, /.env...), répond en application/problem+json. Avant, ces
        // chemins recevaient la page HTML de Symfony qui, en APP_ENV=dev, expose la
        // trace et les classes internes du framework.
        if (self::isDebugToolPath($request->getPathInfo())) {
            return;
        }

        $exception = $event->getThrowable();

        if ($exception instanceof AccessDeniedException && !$this->tokenStorage->getToken()?->getUser()) {
            // `RequestEvent::setResponse()` arrête la propagation de l'événement (voir sa source) : si on
            // répondait nous-mêmes ici, le firewall n'aurait plus jamais l'occasion d'invoquer son propre
            // entry_point. Pour une identité absente (access_control a refusé un visiteur anonyme), on laisse
            // donc faire : c'est JwtAuthenticator::start() qui répond 401. On ne construit notre propre 403
            // que lorsqu'une identité EST authentifiée mais n'a pas le rôle exigé (BFLA, API5, cas ci-dessous).
            return;
        }

        $status = match (true) {
            // BFLA (API5) : identité connue, mais aucun des rôles exigés par la fonction appelée.
            // AuthenticationException (jeton absent/invalide) est normalement déjà traduite en 401 par
            // JwtAuthenticator avant d'atteindre le contrôleur ; traitée ici aussi, par défense en profondeur,
            // pour ne jamais retomber sur un 500 si elle survenait ailleurs dans la pile.
            $exception instanceof AccessDeniedException => 403,
            $exception instanceof AuthenticationException => 401,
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
            401 => 'https://serre-connectee.example/problems/unauthorized',
            403 => 'https://serre-connectee.example/problems/forbidden',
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


    /** Outils de développement Symfony (profiler, barre de debug, aperçu des erreurs). */
    private static function isDebugToolPath(string $path): bool
    {
        return (bool) preg_match('#^/(_profiler|_wdt|_error)(/|$)#', $path);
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
