<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\LoginConfiguration;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[AsEventListener(event: 'kernel.request', priority: 16)]
final readonly class OidcDisabledListener
{
    public function __construct(
        private LoginConfiguration $loginConfiguration
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if ($this->loginConfiguration->isOidcEnabled()) {
            return;
        }

        if (str_starts_with((string) $event->getRequest()->attributes->get('_route'), '_oidc_login_')) {
            throw new NotFoundHttpException();
        }
    }
}
