<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements AttributesBasedUserProviderInterface<User>
 */
readonly class OidcUserProvider implements AttributesBasedUserProviderInterface
{
    public const string LINK_SESSION_KEY = 'oidc_link_user_id';

    private const string USERNAME_PATTERN = '/^[a-z\d_]{2,32}$/i';

    public function __construct(
        private UserRepository $userRepository,
        private ManagerRegistry $managerRegistry,
        private LoginConfiguration $loginConfiguration,
        private RequestStack $requestStack,
        private Security $security,
        private TranslatorInterface $translator,
        private ValidatorInterface $validator
    ) {
    }

    #[\Override]
    public function loadUserByIdentifier(string $identifier, array $attributes = []): UserInterface
    {
        $linkingUser = $this->getLinkingUser();
        if ($linkingUser instanceof User) {
            return $this->link($linkingUser, $identifier);
        }

        if (0 === $this->userRepository->count([])) {
            throw new CustomUserMessageAuthenticationException('error.oidc.no_user');
        }

        $user = $this->userRepository->findOneBy(['oidcSub' => $identifier]);
        if ($user instanceof User) {
            if (false === $user->isEnabled()) {
                throw new CustomUserMessageAuthenticationException('error.user_not_enabled');
            }

            return $user;
        }

        if (!$this->loginConfiguration->isOidcAutoRegisterEnabled()) {
            throw new CustomUserMessageAuthenticationException('error.oidc.account_not_found');
        }

        return $this->register($identifier, $attributes);
    }

    #[\Override]
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        $refreshedUser = $this->userRepository->find($user->getId());
        if (!$refreshedUser instanceof User) {
            throw new UserNotFoundException();
        }

        return $refreshedUser;
    }

    #[\Override]
    public function supportsClass(string $class): bool
    {
        return User::class === $class || is_subclass_of($class, User::class);
    }

    private function getLinkingUser(): ?User
    {
        $session = $this->requestStack->getSession();
        $userId = $session->remove(self::LINK_SESSION_KEY);
        $currentUser = $this->security->getUser();

        if (null === $userId || !$currentUser instanceof User || $currentUser->getId() !== $userId) {
            return null;
        }

        return $currentUser;
    }

    private function link(User $user, string $sub): User
    {
        $session = $this->requestStack->getSession();
        $owner = $this->userRepository->findOneBy(['oidcSub' => $sub]);

        if ($owner instanceof User && $owner->getId() !== $user->getId()) {
            $session->getFlashBag()->add('error', $this->translator->trans('error.oidc.already_linked'));

            return $user;
        }

        $user->setOidcSub($sub);
        $this->managerRegistry->getManager()->flush();
        $session->getFlashBag()->add('notice', $this->translator->trans('message.oidc.linked'));

        return $user;
    }

    private function register(string $sub, array $claims): User
    {
        $email = $claims['email'] ?? null;
        if (!\is_string($email) || '' === trim($email)) {
            throw new CustomUserMessageAuthenticationException('error.oidc.email_missing');
        }

        $emailVerified = $claims['email_verified'] ?? null;
        if (true !== $emailVerified && 'true' !== $emailVerified) {
            throw new CustomUserMessageAuthenticationException('error.oidc.email_not_verified');
        }

        if (\count($this->validator->validatePropertyValue(User::class, 'email', $email)) > 0) {
            throw new CustomUserMessageAuthenticationException('error.oidc.email_invalid');
        }

        if (null !== $this->userRepository->findOneByEmailIgnoringCase($email)) {
            throw new CustomUserMessageAuthenticationException('error.oidc.email_already_used');
        }

        $username = $claims['preferred_username'] ?? null;
        $username = \is_string($username) ? explode('@', $username)[0] : '';
        if (1 !== preg_match(self::USERNAME_PATTERN, $username)) {
            throw new CustomUserMessageAuthenticationException('error.oidc.username_invalid');
        }

        if (null !== $this->userRepository->findOneBy(['username' => $username])) {
            throw new CustomUserMessageAuthenticationException('error.oidc.username_already_used');
        }

        $user = new User()
            ->setUsername($username)
            ->setEmail($email)
            ->setPlainPassword(bin2hex(random_bytes(32)))
            ->setTimezone(date_default_timezone_get())
            ->setOidcSub($sub)
            ->setEnabled(true)
        ;

        try {
            $this->managerRegistry->getManager()->persist($user);
            $this->managerRegistry->getManager()->flush();
        } catch (UniqueConstraintViolationException) {
            $this->managerRegistry->resetManager();
            $existingUser = $this->managerRegistry->getRepository(User::class)->findOneBy(['oidcSub' => $sub]);

            if (!$existingUser instanceof User) {
                throw new CustomUserMessageAuthenticationException('error.oidc.registration_failed');
            }

            return $existingUser;
        }

        return $user;
    }
}
