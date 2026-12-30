<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly class LoginConfiguration
{
    public function __construct(
        #[Autowire(env: 'OIDC_PROVIDER_URI')] private string $oidcProviderUri,
        #[Autowire(env: 'OIDC_CLIENT_ID')] private string $oidcClientId,
        #[Autowire(env: 'OIDC_PROVIDER_NAME')] private string $oidcProviderName,
        #[Autowire(env: 'bool:OIDC_AUTO_REGISTER')] private bool $oidcAutoRegister,
        #[Autowire(env: 'bool:PASSWORD_LOGIN_ENABLED')] private bool $passwordLoginEnabled
    ) {
    }

    public function isOidcEnabled(): bool
    {
        return '' !== trim($this->oidcProviderUri) && '' !== trim($this->oidcClientId);
    }

    public function getOidcProviderName(): string
    {
        return $this->oidcProviderName;
    }

    public function isOidcAutoRegisterEnabled(): bool
    {
        return $this->oidcAutoRegister;
    }

    public function isPasswordLoginEnabled(): bool
    {
        return $this->passwordLoginEnabled;
    }
}
