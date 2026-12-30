<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\LoginConfiguration;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

#[AsEventListener(event: CheckPassportEvent::class, priority: 1024)]
final readonly class PasswordLoginListener
{
    public function __construct(
        private LoginConfiguration $loginConfiguration
    ) {
    }

    public function __invoke(CheckPassportEvent $event): void
    {
        if ($this->loginConfiguration->isPasswordLoginEnabled()) {
            return;
        }

        if ($event->getPassport()->hasBadge(PasswordCredentials::class)) {
            throw new CustomUserMessageAuthenticationException('error.password_login_disabled');
        }
    }
}
