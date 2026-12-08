<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Authentication\Authenticator;

use Throwable;
use Nette\Security\IIdentity;
use Nette\Security\IdentityHandler;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Nette\Security\AuthenticationException;
use Doctrine\DBAL\Exception as DBALException;
use SixtyEightPublishers\User\Common\UserMapping;
use Nette\Security\Authenticator as AuthenticatorInterface;
use SixtyEightPublishers\User\Common\Logger\LoggerInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\User\Authentication\Entity\UserInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordInterface;
use SixtyEightPublishers\User\Common\Entity\AccessRestrictedUserInterface;
use SixtyEightPublishers\User\Common\Entity\Assigner\PasswordAssignerInterface;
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
		private readonly ?EntityManagerInterface $em = NULL,
		private readonly ?UserMapping $userMapping = NULL,
		private readonly ?LoggerInterface $logger = NULL,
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
			# a hash with another cost (e.g. of an older default) takes another time to verify, the failure takes at least the time of the current cost
			if (NULL !== $userPassword && TRUE === $this->passwordHashStrategy?->needRehash($userPassword->getValue())) {
				$this->spendPasswordVerificationTime();
			}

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

		$this->rehashPassword($user, $userPassword, $password);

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
	 * A hash with another cost than the current one (e.g. of an older default) is replaced after a successful sign-in.
	 * The rehash needs the entity manager and the mapping, the logger only logs a failure (without it the failure is not logged).
	 * A failure doesn't stop the sign-in.
	 */
	private function rehashPassword(UserInterface $user, PasswordInterface $userPassword, string $password): void
	{
		if (NULL === $this->passwordHashStrategy || NULL === $this->em || NULL === $this->userMapping || !$user instanceof PasswordAssignerInterface || !$this->passwordHashStrategy->needRehash($userPassword->getValue())) {
			return;
		}

		try {
			$hash = $this->passwordHashStrategy->hash($password);
			$metadata = $this->em->getClassMetadata($user::class);
			$idField = $metadata->getSingleIdentifierFieldName();
			$passwordField = $this->userMapping[UserMapping::FIELD_PASSWORD];

			# an update of the column only: doesn't flush other changes, a failure doesn't close the entity manager and a password changed meanwhile is kept
			$changed = $this->em->createQuery(sprintf('UPDATE %s u SET u.%s = :hash WHERE u.%s = :id AND u.%s = :current', $metadata->getName(), $passwordField, $idField, $passwordField))
				->setParameter('hash', $hash)
				->setParameter('current', $userPassword->getValue())
				->setParameter('id', $user->getId(), $metadata->getTypeOfField($idField))
				->execute();

			# another request (e.g. a concurrent sign-in) changed the hash meanwhile, the session gets the fingerprint of the stored one if the password matches it
			if (1 !== $changed) {
				# the column only, a refresh of the entity would drop other changes of it; the scalar is a PasswordInterface (the type of the field) or a string
				$hash = (string) ($this->em->createQuery(sprintf('SELECT u.%s AS hash FROM %s u WHERE u.%s = :id', $passwordField, $metadata->getName(), $idField))
					->setParameter('id', $user->getId(), $metadata->getTypeOfField($idField))
					->getScalarResult()[0]['hash'] ?? '');

				if ('' === $hash || !$this->passwordHashStrategy->verify($password, $hash)) {
					return;
				}
			}
		} catch (Throwable $e) {
			# the message of the cause only: the trace has the password in its arguments, a message of DBAL 2 the parameters of the query (hashes)
			while (NULL !== $e->getPrevious()) {
				$e = $e->getPrevious();
			}

			$this->logger?->error(sprintf('The password of the user "%s" was not rehashed: %s: %s', $user->getId(), $e::class, $e->getMessage()));

			return;
		}

		# the session gets the fingerprint of the stored hash (IdentityHandler), otherwise the next request would sign it out
		$user->setPassword(new Password($hash, FALSE));

		# the hash is stored already: a later flush doesn't write it again (e.g. over a password changed meanwhile), other changes of the entity are kept
		if ($this->em->contains($user)) {
			$this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($user), $passwordField, $metadata->getFieldValue($user, $passwordField));
		}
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
