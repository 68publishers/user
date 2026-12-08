<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\ForgotPassword\Control;

use Tester\Assert;
use Nette\Security\User;
use Nette\Security\IIdentity;
use Nette\Application\UI\Form;
use Nette\Security\UserStorage;
use Nette\Security\Authenticator;
use Nette\Security\SimpleIdentity;
use Nette\Security\AuthenticationException;
use SixtyEightPublishers\User\Common\Logger\LoggerInterface;
use SixtyEightPublishers\User\ForgotPassword\Entity\UserInterface;
use SixtyEightPublishers\User\ForgotPassword\Entity\PasswordRequest;
use SixtyEightPublishers\User\Tests\Fixtures\Restricted\User as UserEntity;
use SixtyEightPublishers\User\ForgotPassword\Entity\PasswordRequestInterface;
use SixtyEightPublishers\User\ForgotPassword\Mail\PasswordHasBeenResetEmailInterface;
use SixtyEightPublishers\User\ForgotPassword\Control\ResetPassword\ResetPasswordControl;
use SixtyEightPublishers\User\ForgotPassword\PasswordRequest\PasswordRequestManagerInterface;

require __DIR__ . '/../../bootstrap.php';

final class ArrayLogger implements LoggerInterface
{
	public array $records = [];

	public function error(string $message): void
	{
		$this->records[] = ['error', $message];
	}

	public function notice(string $message): void
	{
		$this->records[] = ['notice', $message];
	}

	public function info(string $message): void
	{
		$this->records[] = ['info', $message];
	}
}

final class MemoryUserStorage implements UserStorage
{
	private ?IIdentity $identity = NULL;

	public function saveAuthentication(IIdentity $identity): void
	{
		$this->identity = $identity;
	}

	public function clearAuthentication(bool $clearIdentity): void
	{
		$this->identity = NULL;
	}

	public function getState(): array
	{
		return [NULL !== $this->identity, $this->identity, NULL];
	}

	public function setExpiration(?string $expire, bool $clearIdentity): void
	{
	}
}

/**
 * The control after a successful reset of the password, the authenticator answers the automatic sign-in.
 *
 * @return array{ResetPasswordControl, User, ArrayLogger, PasswordRequestInterface[]}
 */
function createControl(Authenticator $authenticator, array &$succeeded): array
{
	$request = new PasswordRequest(new UserEntity('0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51', 'john@example.com'));

	$manager = new class implements PasswordRequestManagerInterface {
		public function findRequest($uid, $rid): PasswordRequestInterface
		{
			throw new \LogicException('Not implemented.');
		}

		public function reset(PasswordRequestInterface $passwordRequest, string $password): void
		{
		}

		public function cancel(PasswordRequestInterface $passwordRequest): void
		{
		}
	};

	$email = new class implements PasswordHasBeenResetEmailInterface {
		public function send(UserInterface $user): void
		{
		}
	};

	$user = new User(storage: new MemoryUserStorage(), authenticator: $authenticator);
	$control = new ResetPasswordControl($request, $logger = new ArrayLogger(), $email, $manager, $user);
	$control->setAutoLogin(TRUE);
	$control->onSuccess[] = static function (PasswordRequestInterface $request) use (&$succeeded): void {
		$succeeded[] = $request;
	};

	return [$control, $user, $logger, $request];
}

function submit(ResetPasswordControl $control): void
{
	# a submitted form without a presenter
	$form = new class extends Form {
		public function isAnchored(): bool
		{
			return TRUE;
		}

		protected function receiveHttpData(): ?array
		{
			return ['password' => 'new-password'];
		}
	};

	$form->addPassword('password');
	$control->processForm($form);
}

test('The user is signed in after the reset', static function (): void {
	$succeeded = [];
	[$control, $user, , $request] = createControl(new class implements Authenticator {
		public function authenticate(string $username, string $password): IIdentity
		{
			return new SimpleIdentity($username . ':' . $password);
		}
	}, $succeeded);

	submit($control);

	Assert::same([$request], $succeeded);
	Assert::true($user->isLoggedIn());
	Assert::same('john@example.com:new-password', $user->getId());
});

test('A user that can\'t sign in (e.g. the sign-in by password is disabled) completes the reset without the sign-in', static function (): void {
	$succeeded = [];
	[$control, $user, $logger, $request] = createControl(new class implements Authenticator {
		public function authenticate(string $username, string $password): IIdentity
		{
			throw new AuthenticationException(sprintf('User "%s" not found.', $username), self::IdentityNotFound);
		}
	}, $succeeded);

	submit($control);

	Assert::same([$request], $succeeded);
	Assert::false($user->isLoggedIn());
	Assert::same('info', end($logger->records)[0]);
	Assert::contains('was not signed in', end($logger->records)[1]);
});

test('A failure of the sign-in after the reset (e.g. of the database) is logged as an error', static function (): void {
	$codes = [
		Authenticator::IdentityNotFound => 'info',
		Authenticator::NotApproved => 'info',
		Authenticator::InvalidCredential => 'error',
		Authenticator::Failure => 'error',
	];

	foreach ($codes as $code => $level) {
		$succeeded = [];
		[$control, $user, $logger, $request] = createControl(new class($code) implements Authenticator {
			public function __construct(
				private readonly int $code,
			) {
			}

			public function authenticate(string $username, string $password): IIdentity
			{
				throw new AuthenticationException('DBAL throws unexpected exception', $this->code);
			}
		}, $succeeded);

		submit($control);

		Assert::same([$request], $succeeded);
		Assert::false($user->isLoggedIn());
		Assert::same([$level, 'User john@example.com was not signed in after the reset of the password: DBAL throws unexpected exception'], end($logger->records), (string) $code);
	}
});
