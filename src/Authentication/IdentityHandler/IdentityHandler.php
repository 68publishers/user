<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Authentication\IdentityHandler;

use Nette\Security\IIdentity;
use Nette\Security\SimpleIdentity;
use Doctrine\ORM\EntityManagerInterface;
use SixtyEightPublishers\User\Common\Entity\UserInterface;
use Nette\Security\IdentityHandler as IdentityHandlerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use SixtyEightPublishers\User\Authentication\Event\IdentityNotFoundEvent;
use SixtyEightPublishers\User\Common\Entity\AccessRestrictedUserInterface;
use SixtyEightPublishers\User\Common\Entity\CredentialsFingerprintInterface;
use SixtyEightPublishers\User\Common\Entity\Accessor\PasswordAccessorInterface;
use SixtyEightPublishers\User\Common\Entity\Accessor\UsernameAccessorInterface;

/**
 * The session keeps the ID of the user and the fingerprint of the credentials, the user is loaded on every request. The identity is rejected
 * (the user is signed out) if the user doesn't exist, has no access (`AccessRestrictedUserInterface`) or the credentials changed since the sign-in:
 * a reset or a change of the password (or of the username) signs out the other sessions of the user.
 */
final class IdentityHandler implements IdentityHandlerInterface
{
	public const CREDENTIALS_FINGERPRINT = 'credentials_fingerprint';

	public function __construct(
		private readonly EntityManagerInterface $em,
		private readonly ?EventDispatcherInterface $eventDispatcher = NULL
	) {
	}

	public function sleepIdentity(IIdentity $identity): IIdentity
	{
		if ($identity instanceof UserInterface) {
			$fingerprint = $this->getCredentialsFingerprint($identity);
			$identity = new SimpleIdentity((string) $identity->getId(), $identity->getRoles(), NULL !== $fingerprint ? [
				self::CREDENTIALS_FINGERPRINT => $fingerprint,
			] : []);
		}

		return $identity;
	}

	public function wakeupIdentity(IIdentity $identity): ?IIdentity
	{
		if ($identity instanceof UserInterface) {
			return $identity;
		}

		$user = $this->em->find(UserInterface::class, $identity->getId());

		if (!$user instanceof UserInterface) {
			$this->eventDispatcher?->dispatch(new IdentityNotFoundEvent($identity));

			return NULL;
		}

		if ($user instanceof AccessRestrictedUserInterface && !$user->hasAccess()) {
			return NULL;
		}

		$fingerprint = $this->getCredentialsFingerprint($user);
		$storedFingerprint = $identity instanceof SimpleIdentity ? ($identity->getData()[self::CREDENTIALS_FINGERPRINT] ?? NULL) : NULL;

		# a session from before the fingerprint was stored is signed out too
		if (NULL !== $fingerprint && (!is_string($storedFingerprint) || !hash_equals($fingerprint, $storedFingerprint))) {
			return NULL;
		}

		return $user;
	}

	private function getCredentialsFingerprint(UserInterface $user): ?string
	{
		if ($user instanceof CredentialsFingerprintInterface) {
			return hash('sha256', $user->getCredentialsFingerprint());
		}

		if (!$user instanceof UsernameAccessorInterface || !$user instanceof PasswordAccessorInterface) {
			return NULL;
		}

		return hash('sha256', $user->getUsername() . "\0" . $user->getPassword()?->getValue());
	}
}
