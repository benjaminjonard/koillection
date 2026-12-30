<?php

declare(strict_types=1);

namespace App\Tests\App\Security;

use App\Repository\UserRepository;
use App\Security\OidcUserProvider;
use App\Tests\AppTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class OidcLoginTest extends AppTestCase
{
    use Factories;
    use ResetDatabase;

    private array $previousEnv = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            if (null === $value) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }

        parent::tearDown();
    }

    #[DataProvider('oidcPathsProvider')]
    public function test_oidc_paths_return_404_when_oidc_is_disabled(string $method, string $path): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: false);
        UserFactory::createOne();

        // Act
        $client->request($method, $path);

        // Assert
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public static function oidcPathsProvider(): \Iterator
    {
        yield [Request::METHOD_GET, '/oidc/start'];
        yield [Request::METHOD_GET, '/oidc/callback'];
        yield [Request::METHOD_GET, '/oidc/callback?code=frieren&state=frieren'];
        yield [Request::METHOD_POST, '/oidc/backchannel-logout'];
    }

    public function test_login_page_has_no_oidc_button_when_oidc_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: false);
        UserFactory::createOne();

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('.oidc-login a'));
        $this->assertCount(1, $crawler->filter('input[name="_password"]'));
    }

    public function test_login_page_has_oidc_button_when_oidc_is_enabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        UserFactory::createOne();

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertSame('Sign in with Keycloak', $crawler->filter('.oidc-login a')->text());
        $this->assertSame('/oidc/start', $crawler->filter('.oidc-login a')->attr('href'));
        $this->assertCount(1, $crawler->filter('input[name="_password"]'));
    }

    public function test_password_form_is_hidden_when_password_login_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true, passwordLoginEnabled: false);
        UserFactory::createOne();

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('input[name="_password"]'));
        $this->assertCount(1, $crawler->filter('.oidc-login a'));
    }

    public function test_password_login_is_refused_when_password_login_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true, passwordLoginEnabled: false);
        $client->followRedirects();
        $user = UserFactory::createOne(['username' => 'frieren', 'plainPassword' => '123456789aaaAAA']);

        // Act
        $crawler = $client->request(Request::METHOD_POST, '/', [
            '_login' => $user->getUsername(),
            '_password' => '123456789aaaAAA',
        ]);

        // Assert
        $this->assertRouteSame('app_security_login');
        $this->assertSame('Password login is disabled.', $crawler->filter('.error-helper')->text());
    }

    public function test_api_password_login_works_when_password_login_is_enabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        UserFactory::createOne(['username' => 'frieren', 'plainPassword' => '123456789aaaAAA']);

        // Act
        $client->request(Request::METHOD_POST, '/api/authentication_token', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['username' => 'frieren', 'password' => '123456789aaaAAA']));

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertArrayHasKey('token', json_decode($client->getResponse()->getContent(), true));
    }

    public function test_api_password_login_is_refused_when_password_login_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true, passwordLoginEnabled: false);
        UserFactory::createOne(['username' => 'frieren', 'plainPassword' => '123456789aaaAAA']);

        // Act
        $client->request(Request::METHOD_POST, '/api/authentication_token', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['username' => 'frieren', 'password' => '123456789aaaAAA']));

        // Assert
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertArrayNotHasKey('token', json_decode($client->getResponse()->getContent(), true));
    }

    public function test_first_connection_works_when_password_login_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true, passwordLoginEnabled: false);
        $client->followRedirects();

        // Act
        $client->request(Request::METHOD_GET, '/first-connection');
        $client->submitForm('Submit', [
            'user[username]' => 'frieren',
            'user[email]' => 'frieren@example.com',
            'user[plainPassword][first]' => 'password1234',
            'user[plainPassword][second]' => 'password1234',
            'user[timezone]' => 'Europe/Paris',
        ]);

        // Assert
        $this->assertRouteSame('app_collection_index');
    }

    public function test_profile_shows_link_button_when_account_is_not_linked(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $client->loginUser($user);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/profile');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('form[action="/profile/oidc/link"] button', 'Link with Keycloak');
        $this->assertCount(0, $crawler->filter('form[action="/profile/oidc/unlink"]'));
    }

    public function test_profile_has_no_oidc_block_when_oidc_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: false);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $client->loginUser($user);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/profile');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('form[action="/profile/oidc/link"]'));
    }

    public function test_link_starts_the_oidc_flow(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, '/profile');

        // Act
        $client->submit($crawler->filter('form[action="/profile/oidc/link"]')->form());

        // Assert
        $this->assertResponseRedirects('/oidc/start');
        $this->assertSame($user->getId(), $client->getRequest()->getSession()->get(OidcUserProvider::LINK_SESSION_KEY));
    }

    public function test_link_without_csrf_token_does_nothing(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $client->loginUser($user);

        // Act
        $client->request(Request::METHOD_POST, '/profile/oidc/link');

        // Assert
        $this->assertResponseRedirects('/profile');
        $this->assertNull($client->getRequest()->getSession()->get(OidcUserProvider::LINK_SESSION_KEY));
    }

    public function test_link_returns_404_when_oidc_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: false);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $client->loginUser($user);

        // Act
        $client->request(Request::METHOD_POST, '/profile/oidc/link');

        // Assert
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function test_profile_warns_before_unlink(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        $user = UserFactory::createOne(['username' => 'frieren', 'oidcSub' => 'd8b6e0d8-d69c-4e11-aa7f-4b72d0e285e3']);
        $client->loginUser($user);

        // Act
        $client->request(Request::METHOD_GET, '/profile');

        // Assert
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.content-block', 'Before you unlink your account, set a password in the form above.');
        $this->assertSelectorTextSame('form[action="/profile/oidc/unlink"] button', 'Unlink');
    }

    public function test_unlink_removes_the_oidc_sub(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: true);
        $user = UserFactory::createOne(['username' => 'frieren', 'oidcSub' => 'd8b6e0d8-d69c-4e11-aa7f-4b72d0e285e3']);
        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, '/profile');

        // Act
        $client->submit($crawler->filter('form[action="/profile/oidc/unlink"]')->form());

        // Assert
        $this->assertResponseRedirects('/profile');
        $this->assertNull(static::getContainer()->get(UserRepository::class)->find($user->getId())->getOidcSub());
    }

    public function test_unlink_returns_404_when_oidc_is_disabled(): void
    {
        // Arrange
        $client = $this->createClientWithEnv(oidcEnabled: false);
        $user = UserFactory::createOne(['username' => 'frieren', 'oidcSub' => 'd8b6e0d8-d69c-4e11-aa7f-4b72d0e285e3']);
        $client->loginUser($user);

        // Act
        $client->request(Request::METHOD_POST, '/profile/oidc/unlink');

        // Assert
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame('d8b6e0d8-d69c-4e11-aa7f-4b72d0e285e3', static::getContainer()->get(UserRepository::class)->find($user->getId())->getOidcSub());
    }

    private function createClientWithEnv(bool $oidcEnabled, bool $passwordLoginEnabled = true): KernelBrowser
    {
        $this->setEnv('OIDC_PROVIDER_URI', $oidcEnabled ? 'http://localhost:8082/realms/koillection' : '');
        $this->setEnv('OIDC_CLIENT_ID', $oidcEnabled ? 'koillection' : '');
        $this->setEnv('OIDC_CLIENT_SECRET', $oidcEnabled ? 'koillection-secret' : '');
        $this->setEnv('OIDC_PROVIDER_NAME', 'Keycloak');
        $this->setEnv('OIDC_AUTO_REGISTER', '1');
        $this->setEnv('PASSWORD_LOGIN_ENABLED', $passwordLoginEnabled ? '1' : '0');

        return static::createClient();
    }

    private function setEnv(string $name, string $value): void
    {
        if (!\array_key_exists($name, $this->previousEnv)) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
        }

        $_ENV[$name] = $value;
    }
}
