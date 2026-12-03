<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\Authentication\Authenticator;

use Tester\Assert;
use Nette\Security\IIdentity;
use Nette\Security\IdentityHandler;
use Nette\Security\AuthenticationException;
use Doctrine\ORM\Tools\Pagination\Paginator;
use SixtyEightPublishers\User\Common\UserMapping;
use Nette\Security\Authenticator as NetteAuthenticator;
use SixtyEightPublishers\User\Tests\Fixtures\RestrictedUser;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\DoctrineQueryObjects\QueryObjectInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordType;
use SixtyEightPublishers\User\Authentication\Authenticator\Authenticator;
use SixtyEightPublishers\User\Authentication\Query\AuthenticatorQueryObject;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ResultSet\ResultSetOptionsInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\DefaultPasswordHashStrategy;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface;
use SixtyEightPublishers\User\Authentication\Query\AuthenticatorQueryObjectFactoryInterface;

require __DIR__ . '/../../bootstrap.php';

PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));

/**
 * A strategy that counts the hashes: the time of a sign in of a user that doesn't exist.
 */
final class CountingHashStrategy implements PasswordHashStrategyInterface
{
	public int $hashes = 0;

	public function hash(string $password): string
	{
		++$this->hashes;

		return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
	}

	public function needRehash(string $password): bool
	{
		return FALSE;
	}

	public function verify(string $password, string $hash): bool
	{
		return password_verify($password, $hash);
	}
}

function createAuthenticator(?RestrictedUser $user, ?PasswordHashStrategyInterface $strategy = NULL): Authenticator
{
	$executableQueryObjectFactory = new class($user) implements ExecutableQueryObjectFactoryInterface {
		public function __construct(
			private readonly ?RestrictedUser $user,
		) {
		}

		public function create(QueryObjectInterface $queryObject, ?ResultSetOptionsInterface $resultSetOptions = NULL): ExecutableQueryObjectInterface
		{
			return new class($this->user) implements ExecutableQueryObjectInterface {
				public function __construct(
					private readonly ?RestrictedUser $user,
				) {
				}

				public function count(?Paginator $paginator = NULL): int
				{
					return NULL === $this->user ? 0 : 1;
				}

				public function fetch()
				{
					return NULL === $this->user ? [] : [$this->user];
				}

				public function fetchOne()
				{
					return $this->user;
				}
			};
		}
	};

	$queryObjectFactory = new class implements AuthenticatorQueryObjectFactoryInterface {
		public function create(string $username): QueryObjectInterface
		{
			# not executed, the executable query object is a stub
			return new AuthenticatorQueryObject($username, new UserMapping(RestrictedUser::class, []));
		}
	};

	$identityHandler = new class implements IdentityHandler {
		public function sleepIdentity(IIdentity $identity): IIdentity
		{
			return $identity;
		}

		public function wakeupIdentity(IIdentity $identity): ?IIdentity
		{
			return $identity;
		}
	};

	return new Authenticator($executableQueryObjectFactory, $queryObjectFactory, $identityHandler, $strategy);
}

function assertAuthenticationFails(Authenticator $authenticator, string $password, int $code): void
{
	$e = Assert::exception(static fn () => $authenticator->authenticate('john', $password), AuthenticationException::class);
	Assert::same($code, $e->getCode());
}

test('A user with access signs in', static function (): void {
	$user = new RestrictedUser(new Password('secret'));

	Assert::same($user, createAuthenticator($user)->authenticate('john', 'secret'));
});

test('A user without access doesn\'t sign in, a wrong password is reported first', static function (): void {
	$user = new RestrictedUser(new Password('secret'));
	$user->access = FALSE;

	assertAuthenticationFails(createAuthenticator($user), 'secret', NetteAuthenticator::NotApproved);
	assertAuthenticationFails(createAuthenticator($user), 'wrong', NetteAuthenticator::InvalidCredential);
});

test('A user that doesn\'t exist or has no password takes the time of a password verification', static function (): void {
	$strategy = new CountingHashStrategy();

	assertAuthenticationFails(createAuthenticator(NULL, $strategy), 'secret', NetteAuthenticator::IdentityNotFound);
	Assert::same(1, $strategy->hashes);

	assertAuthenticationFails(createAuthenticator(new RestrictedUser(NULL), $strategy), 'secret', NetteAuthenticator::InvalidCredential);
	Assert::same(2, $strategy->hashes);

	# an empty password is an authentication failure too, Nette Passwords can't hash it
	assertAuthenticationFails(createAuthenticator(NULL, new DefaultPasswordHashStrategy(['cost' => 4])), '', NetteAuthenticator::IdentityNotFound);
	assertAuthenticationFails(createAuthenticator(new RestrictedUser(NULL), new DefaultPasswordHashStrategy(['cost' => 4])), '', NetteAuthenticator::InvalidCredential);

	# an existing user verifies the hash itself
	assertAuthenticationFails(createAuthenticator(new RestrictedUser(new Password('secret')), $strategy), 'wrong', NetteAuthenticator::InvalidCredential);
	Assert::same(2, $strategy->hashes);
});
