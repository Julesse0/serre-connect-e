<?php

namespace App\EventSubscriber;

use App\Security\ApiUser;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ApiSecuritySubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire(service: 'limiter.api')]
        private readonly RateLimiterFactory $apiLimiter,
        private readonly TokenStorageInterface $tokens,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => ['authorizeAndLimit', 0],
            KernelEvents::RESPONSE => ['logSecurityRefusal', -20],
        ];
    }

    public function authorizeAndLimit(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        $key = is_object($user) && method_exists($user, 'getUserIdentifier')
            ? 'user:'.hash('sha256', $user->getUserIdentifier())
            : 'ip:'.($request->getClientIp() ?? 'unknown');
        if ($user instanceof ApiUser && $user->getApiKeyId() !== null) {
            // Un device a son propre quota : 20 passerelles d'un même maraîcher ne se limitent pas entre elles.
            $key = 'apikey:'.$user->getApiKeyId();
        }
        $limit = $this->apiLimiter->create($key)->consume(1);
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            throw new TooManyRequestsHttpException($retryAfter, 'Trop de requêtes.', null, 0, ['Retry-After' => (string) $retryAfter]);
        }
    }

    public function logSecurityRefusal(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $status = $event->getResponse()->getStatusCode();
        if (!str_starts_with($request->getPathInfo(), '/v1/') || !in_array($status, [401, 403, 429], true)) {
            return;
        }

        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        $identifier = is_object($user) && method_exists($user, 'getUserIdentifier')
            ? 'sha256:'.hash('sha256', $user->getUserIdentifier())
            : 'anonymous';
        $requestId = (string) $request->headers->get('X-Request-ID', '');
        $requestId = preg_match('/\A(?:[a-fA-F0-9]{32}|[a-fA-F0-9]{8}(?:-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12})\z/', $requestId) === 1
            ? $requestId
            : bin2hex(random_bytes(16));
        $event->getResponse()->headers->set('X-Request-ID', $requestId);
        error_log((string) json_encode([
            'event' => 'api_security_refusal',
            'status' => $status,
            'user' => $identifier,
            'route' => $request->attributes->get('_route', $request->getPathInfo()),
            'request_id' => $requestId,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
