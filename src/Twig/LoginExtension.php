<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\LoginConfiguration;
use Twig\Attribute\AsTwigFunction;

readonly class LoginExtension
{
    public function __construct(
        private LoginConfiguration $loginConfiguration
    ) {
    }

    #[AsTwigFunction('isPasswordLoginEnabled')]
    public function isPasswordLoginEnabled(): bool
    {
        return $this->loginConfiguration->isPasswordLoginEnabled();
    }

    #[AsTwigFunction('isOidcEnabled')]
    public function isOidcEnabled(): bool
    {
        return $this->loginConfiguration->isOidcEnabled();
    }

    #[AsTwigFunction('oidcProviderName')]
    public function oidcProviderName(): string
    {
        return $this->loginConfiguration->getOidcProviderName();
    }
}
