<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\Authentication\IdentityHandler;

use Tester\Assert;
use Nette\Security\IIdentity;
use Nette\Security\SimpleIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use SixtyEightPublishers\User\Tests\Fixtures\User;
use SixtyEightPublishers\User\Common\Entity\UserInterface;
use SixtyEightPublishers\User\Tests\Fixtures\RestrictedUser;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\User\Common\Entity\CredentialsFingerprintInterface;
use SixtyEightPublishers\User\Authentication\IdentityHandler\IdentityHandler;

require __DIR__ . '/../../bootstrap.php';

function createHandler(?object $user): IdentityHandler
{
	$em = new class($user) extends EntityManagerDecorator {
		public function __construct(
			private readonly ?object $user,
		) {
		}

		public function find($className, $id, $lockMode = NULL, $lockVersion = NULL): ?object
		{
			return $this->user;
		}
	};

	assert($em instanceof EntityManagerInterface);

	return new IdentityHandler($em);
}

/**
 * The identity stored in the session at the sign-in and restored on the next request.
 */
function signInAndRestore(object $userAtSignIn, ?object $userOnRequest = NULL): ?IIdentity
{
	$stored = createHandler(NULL)->sleepIdentity($userAtSignIn);
	Assert::type(SimpleIdentity::class, $stored);

	return createHandler($userOnRequest ?? $userAtSignIn)->wakeupIdentity(unserialize(serialize($stored)));
}

test('The user is restored', static function (): void {
	$user = new RestrictedUser(new Password('$2y$04$hash', FALSE));

	Assert::same($user, signInAndRestore($user));
});

test('A user without access is signed out', static function (): void {
	$user = new RestrictedUser(new Password('$2y$04$hash', FALSE));
	$stored = createHandler(NULL)->sleepIdentity($user);
	$user->access = FALSE;

	Assert::null(createHandler($user)->wakeupIdentity($stored));
});

test('Sessions from before a change of the password or the username are signed out', static function (): void {
	$user = new RestrictedUser(new Password('$2y$04$hash', FALSE));
	$stored = createHandler(NULL)->sleepIdentity($user);
	$user->password = new Password('$2y$04$another', FALSE);

	Assert::null(createHandler($user)->wakeupIdentity($stored));

	$stored = createHandler(NULL)->sleepIdentity($user);
	$user->username = 'jane';

	Assert::null(createHandler($user)->wakeupIdentity($stored));
});

test('A session from before the fingerprint was stored is signed out', static function (): void {
	$user = new User();

	Assert::null(createHandler($user)->wakeupIdentity(new SimpleIdentity($user->getId(), [])));
});

test('The fingerprint of the entity replaces the default one', static function (): void {
	$user = new class implements UserInterface, CredentialsFingerprintInterface {
		public string $stamp = 'a';

		public function getId(): string
		{
			return '1';
		}

		public function getRoles(): array
		{
			return [];
		}

		public function getCredentialsFingerprint(): string
		{
			return $this->stamp;
		}
	};

	$stored = createHandler(NULL)->sleepIdentity($user);
	Assert::same($user, createHandler($user)->wakeupIdentity($stored));

	$user->stamp = 'b';
	Assert::null(createHandler($user)->wakeupIdentity($stored));
});

test('A user without the credentials and without the fingerprint is not checked', static function (): void {
	$user = new class implements UserInterface {
		public function getId(): string
		{
			return '1';
		}

		public function getRoles(): array
		{
			return [];
		}
	};

	Assert::same($user, createHandler($user)->wakeupIdentity(new SimpleIdentity('1', [])));
});

test('A user that doesn\'t exist anymore is signed out', static function (): void {
	Assert::null(createHandler(NULL)->wakeupIdentity(new SimpleIdentity('1', [])));
});
