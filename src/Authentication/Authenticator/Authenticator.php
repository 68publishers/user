<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Authentication\Authenticator;

use Nette\Security\IIdentity;
use Nette\Security\IdentityHandler;
use Doctrine\ORM\NonUniqueResultException;
use Nette\Security\AuthenticationException;
use Doctrine\DBAL\Exception as DBALException;
use Nette\Security\Authenticator as AuthenticatorInterface;
use SixtyEightPublishers\User\Authentication\Entity\UserInterface;
use SixtyEightPublishers\User\Common\Entity\AccessRestrictedUserInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface;
use SixtyEightPublishers\User\Authentication\Query\AuthenticatorQueryObjectFactoryInterface;

final class Authenticator implements AuthenticatorInterface, IdentityHandler
{
	public function __construct(
		private readonly ExecutableQueryObjectFactoryInterface $executableQueryObjectFactory,
		private readonly AuthenticatorQueryObjectFactoryInterface $authenticatorQueryFactory,
		private readonly IdentityHandler $identityHandler,
		private readonly ?PasswordHashStrategyInterface $passwordHashStrategy = NULL,
	) {
	}

	public function authenticate(string $username, string $password): IIdentity
	{
		try {
			$user = $this->findUser($username);
		} catch (AuthenticationException $e) {
			if (self::IdentityNotFound === $e->getCode()) {
				$this->spendPasswordVerificationTime();
			}

			throw $e;
		}

		$userPassword = $user->getPassword();

		if (NULL === $userPassword) {
			$this->spendPasswordVerificationTime();
		}

		if (NULL === $userPassword || !$userPassword->verify($password)) {
			throw new AuthenticationException(sprintf(
				'Invalid password for user "%s"',
				$username
			), self::InvalidCredential);
		}

		# after the password, so the response doesn't tell anybody else whether the account exists
		if ($user instanceof AccessRestrictedUserInterface && !$user->hasAccess()) {
			throw new AuthenticationException(sprintf(
				'User "%s" has no access.',
				$username
			), self::NotApproved);
		}

		return $user;
	}

	public function sleepIdentity(IIdentity $identity): IIdentity
	{
		return $this->identityHandler->sleepIdentity($identity);
	}

	public function wakeupIdentity(IIdentity $identity): ?IIdentity
	{
		return $this->identityHandler->wakeupIdentity($identity);
	}

	/**
	 * @param string $username
	 *
	 * @return \SixtyEightPublishers\User\Authentication\Entity\UserInterface
	 * @throws \Nette\Security\AuthenticationException
	 */
	private function findUser(string $username): UserInterface
	{
		try {
			$user = $this->executableQueryObjectFactory->create($this->authenticatorQueryFactory->create($username))->fetchOne();
		} catch (NonUniqueResultException $e) {
			$e = new AuthenticationException(sprintf(
				'User\'s username field is not unique! Value was "%s"',
				$username
			), self::Failure, $e);
		} catch (DBALException $e) {
			$e = new AuthenticationException(sprintf(
				'DBAL throws unexpected exception, username value was "%s"',
				$username
			), self::Failure, $e);
		}

		if (isset($e)) {
			throw $e;
		}

		if (!isset($user)) {
			throw new AuthenticationException(sprintf(
				'User "%s" not found.',
				$username
			), self::IdentityNotFound);
		}

		return $user;
	}

	/**
	 * A user that doesn't exist (or has no password) takes as long as a wrong password, the time doesn't tell whether the account exists.
	 */
	private function spendPasswordVerificationTime(): void
	{
		# a fixed value, the hash of an empty password throws an exception (Nette Passwords), the time doesn't depend on the value
		$this->passwordHashStrategy?->hash('dummy password');
	}
}
