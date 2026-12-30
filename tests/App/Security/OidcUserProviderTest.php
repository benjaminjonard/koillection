<?php

declare(strict_types=1);

namespace App\Tests\App\Security;

use App\Entity\User;
use App\Enum\RoleEnum;
use App\Repository\UserRepository;
use App\Security\LoginConfiguration;
use App\Security\OidcUserProvider;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class OidcUserProviderTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const string SUB = 'd8b6e0d8-d69c-4e11-aa7f-4b72d0e285e3';

    private Session $session;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        static::getContainer()->get(RequestStack::class)->push($request);
    }

    public function test_linked_user_is_loaded(): void
    {
        // Arrange
        $user = UserFactory::createOne(['username' => 'frieren', 'oidcSub' => self::SUB]);

        // Act
        $loadedUser = $this->createProvider()->loadUserByIdentifier(self::SUB, ['email' => 'frieren@example.com']);

        // Assert
        $this->assertSame($user->getId(), $loadedUser->getId());
    }

    public function test_disabled_linked_user_is_refused(): void
    {
        // Arrange
        UserFactory::createOne(['oidcSub' => self::SUB, 'enabled' => false]);

        // Act & Assert
        $this->assertRefused('error.user_not_enabled', $this->createProvider(), []);
    }

    public function test_login_is_refused_when_no_user_exists(): void
    {
        // Act & Assert
        $this->assertRefused('error.oidc.no_user', $this->createProvider(), $this->claims());
        $this->assertSame(0, static::getContainer()->get(UserRepository::class)->count([]));
    }

    public function test_unknown_sub_is_refused_when_auto_register_is_disabled(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.account_not_found', $this->createProvider(autoRegister: false), $this->claims());
    }

    public function test_unknown_sub_creates_an_account(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act
        $user = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims());

        // Assert
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('frieren', $user->getUsername());
        $this->assertSame('frieren@example.com', $user->getEmail());
        $this->assertSame(self::SUB, $user->getOidcSub());
        $this->assertTrue($user->isEnabled());
        $this->assertSame([RoleEnum::ROLE_USER], $user->getRoles());
        $this->assertNotNull($user->getPassword());
        $this->assertStringStartsWith('$', $user->getPassword());
        $this->assertSame(2, static::getContainer()->get(UserRepository::class)->count([]));
    }

    public function test_two_accounts_get_two_different_passwords(): void
    {
        // Arrange
        UserFactory::createOne();
        $provider = $this->createProvider();

        // Act
        $frieren = $provider->loadUserByIdentifier(self::SUB, $this->claims());
        $fern = $provider->loadUserByIdentifier('another-sub', ['email' => 'fern@example.com', 'email_verified' => true, 'preferred_username' => 'fern']);

        // Assert
        $this->assertNotSame($frieren->getPassword(), $fern->getPassword());
    }

    public function test_username_is_cut_before_at_sign(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act
        $user = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims(['preferred_username' => 'frieren@example.com']));

        // Assert
        $this->assertSame('frieren', $user->getUsername());
    }

    public function test_registration_is_refused_without_email(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.email_missing', $this->createProvider(), $this->claims(['email' => null]));
    }

    public function test_registration_is_refused_when_email_is_used(): void
    {
        // Arrange
        UserFactory::createOne(['email' => 'frieren@example.com']);

        // Act & Assert
        $this->assertRefused('error.oidc.email_already_used', $this->createProvider(), $this->claims());
    }

    public function test_registration_is_refused_when_email_is_not_verified(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.email_not_verified', $this->createProvider(), $this->claims(['email_verified' => false]));
    }

    public function test_registration_is_refused_when_email_verified_is_missing(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.email_not_verified', $this->createProvider(), $this->claims(['email_verified' => null]));
    }

    public function test_email_verified_sent_as_string_is_accepted(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act
        $user = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims(['email_verified' => 'true']));

        // Assert
        $this->assertSame('frieren@example.com', $user->getEmail());
    }

    public function test_registration_is_refused_with_invalid_email(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.email_invalid', $this->createProvider(), $this->claims(['email' => 'frieren']));
    }

    public function test_registration_is_refused_when_email_is_used_with_another_case(): void
    {
        // Arrange
        UserFactory::createOne(['email' => 'frieren@example.com']);

        // Act & Assert
        $this->assertRefused('error.oidc.email_already_used', $this->createProvider(), $this->claims(['email' => 'Frieren@Example.com']));
    }

    public function test_registration_is_refused_without_preferred_username(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.username_invalid', $this->createProvider(), $this->claims(['preferred_username' => null]));
    }

    public function test_registration_is_refused_with_invalid_username(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act & Assert
        $this->assertRefused('error.oidc.username_invalid', $this->createProvider(), $this->claims(['preferred_username' => 'frieren.elf']));
    }

    public function test_registration_is_refused_when_username_is_used(): void
    {
        // Arrange
        UserFactory::createOne(['username' => 'frieren']);

        // Act & Assert
        $this->assertRefused('error.oidc.username_already_used', $this->createProvider(), $this->claims());
    }

    public function test_logged_in_user_links_sub(): void
    {
        // Arrange
        $user = UserFactory::createOne(['username' => 'frieren']);
        $this->logIn($user);
        $this->session->set(OidcUserProvider::LINK_SESSION_KEY, $user->getId());

        // Act
        $loadedUser = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims());

        // Assert
        $this->assertSame($user->getId(), $loadedUser->getId());
        $this->assertSame(self::SUB, static::getContainer()->get(UserRepository::class)->find($user->getId())->getOidcSub());
        $this->assertFalse($this->session->has(OidcUserProvider::LINK_SESSION_KEY));
        $this->assertCount(1, $this->session->getFlashBag()->get('notice'));
    }

    public function test_link_is_refused_when_sub_belongs_to_another_user(): void
    {
        // Arrange
        UserFactory::createOne(['oidcSub' => self::SUB]);
        $user = UserFactory::createOne(['username' => 'frieren']);
        $this->logIn($user);
        $this->session->set(OidcUserProvider::LINK_SESSION_KEY, $user->getId());

        // Act
        $loadedUser = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims());

        // Assert
        $this->assertSame($user->getId(), $loadedUser->getId());
        $this->assertNull(static::getContainer()->get(UserRepository::class)->find($user->getId())->getOidcSub());
        $this->assertCount(1, $this->session->getFlashBag()->get('error'));
    }

    public function test_link_request_of_another_user_is_ignored(): void
    {
        // Arrange
        $otherUser = UserFactory::createOne();
        $user = UserFactory::createOne(['username' => 'frieren']);
        $this->logIn($user);
        $this->session->set(OidcUserProvider::LINK_SESSION_KEY, $otherUser->getId());

        // Act & Assert
        $this->assertRefused('error.oidc.email_already_used', $this->createProvider(), $this->claims(['email' => $user->getEmail()]));
        $this->assertNull(static::getContainer()->get(UserRepository::class)->find($otherUser->getId())->getOidcSub());
    }

    public function test_concurrent_registration_of_the_same_sub_returns_the_created_account(): void
    {
        // Arrange
        UserFactory::createOne();
        $concurrentUserId = $this->insertUserBeforeNextFlush('frieren', 'frieren@example.com', self::SUB);

        // Act
        $user = $this->createProvider()->loadUserByIdentifier(self::SUB, $this->claims());

        // Assert
        $this->assertSame($concurrentUserId, $user->getId());
    }

    public function test_concurrent_registration_of_another_sub_is_refused(): void
    {
        // Arrange
        UserFactory::createOne();
        $this->insertUserBeforeNextFlush('frieren', 'fern@example.com', 'another-sub');

        // Act & Assert
        $this->assertRefused('error.oidc.registration_failed', $this->createProvider(), $this->claims());
    }

    private function insertUserBeforeNextFlush(string $username, string $email, string $sub): string
    {
        $entityManager = static::getContainer()->get(ManagerRegistry::class)->getManager();
        $connection = $entityManager->getConnection();
        $row = array_map(
            static fn (mixed $value): mixed => \is_bool($value) ? (int) $value : $value,
            $connection->fetchAssociative('SELECT * FROM koi_user LIMIT 1')
        );
        $id = Uuid::v7()->toRfc4122();
        $row = array_merge($row, [
            'id' => $id,
            'username' => $username,
            'email' => $email,
            'oidc_sub' => $sub,
            'avatar' => null,
            'collections_display_configuration_id' => null,
            'wishlists_display_configuration_id' => null,
            'albums_display_configuration_id' => null,
        ]);

        $listener = new class($connection, $row) {
            private bool $done = false;

            public function __construct(private readonly Connection $connection, private readonly array $row)
            {
            }

            public function preFlush(): void
            {
                if (!$this->done) {
                    $this->done = true;
                    $this->connection->insert('koi_user', $this->row);
                }
            }
        };
        $entityManager->getEventManager()->addEventListener([Events::preFlush], $listener);

        return $id;
    }

    private function createProvider(bool $autoRegister = true): OidcUserProvider
    {
        $container = static::getContainer();

        return new OidcUserProvider(
            $container->get(UserRepository::class),
            $container->get(ManagerRegistry::class),
            new LoginConfiguration('http://localhost:8082/realms/koillection', 'koillection', 'Keycloak', $autoRegister, true),
            $container->get(RequestStack::class),
            $container->get(Security::class),
            $container->get(TranslatorInterface::class),
            $container->get(ValidatorInterface::class)
        );
    }

    private function claims(array $overrides = []): array
    {
        return array_filter(array_merge([
            'sub' => self::SUB,
            'email' => 'frieren@example.com',
            'email_verified' => true,
            'preferred_username' => 'frieren',
        ], $overrides), static fn ($value): bool => null !== $value);
    }

    private function logIn(User $user): void
    {
        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function assertRefused(string $messageKey, OidcUserProvider $provider, array $claims): void
    {
        try {
            $provider->loadUserByIdentifier(self::SUB, $claims);
            $this->fail('The login was not refused.');
        } catch (CustomUserMessageAuthenticationException $customUserMessageAuthenticationException) {
            $this->assertSame($messageKey, $customUserMessageAuthenticationException->getMessageKey());
        }
    }
}
