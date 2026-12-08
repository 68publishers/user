<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\Authentication\Authenticator;

use Tester\Assert;
use ReflectionMethod;
use Doctrine\ORM\Events;
use Doctrine\DBAL\Types\Type;
use Nette\Security\IIdentity;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\EventManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Security\IdentityHandler;
use Nette\Security\AuthenticationException;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use SixtyEightPublishers\User\Common\UserMapping;
use Doctrine\ORM\Tools\ResolveTargetEntityListener;
use Nette\Security\Authenticator as NetteAuthenticator;
use SixtyEightPublishers\User\Common\Entity\UserInterface;
use SixtyEightPublishers\User\Common\Logger\LoggerInterface;
use SixtyEightPublishers\User\Tests\Fixtures\RestrictedUser;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\DoctrineQueryObjects\QueryObjectInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordType;
use SixtyEightPublishers\User\Authentication\Authenticator\Authenticator;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordInterface;
use SixtyEightPublishers\User\Authentication\Query\AuthenticatorQueryObject;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectInterface;
use SixtyEightPublishers\User\Common\Entity\Assigner\PasswordAssignerInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ResultSet\ResultSetOptionsInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\DefaultPasswordHashStrategy;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface;
use SixtyEightPublishers\User\Authentication\Query\AuthenticatorQueryObjectFactoryInterface;
use SixtyEightPublishers\User\Authentication\Entity\UserInterface as AuthenticationUserInterface;
use SixtyEightPublishers\User\Authentication\IdentityHandler\IdentityHandler as UserIdentityHandler;

require __DIR__ . '/../../bootstrap.php';

if (!Type::hasType(PasswordInterface::class)) {
	Type::addType(PasswordInterface::class, PasswordType::class);
}

PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));

/**
 * A strategy that counts the hashes: the time of a sign in of a user that doesn't exist.
 */
final class CountingHashStrategy implements PasswordHashStrategyInterface
{
	public int $hashes = 0;

	public function __construct(
		private readonly bool $needRehash = FALSE,
	) {
	}

	public function hash(string $password): string
	{
		++$this->hashes;

		return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
	}

	public function needRehash(string $password): bool
	{
		return $this->needRehash;
	}

	public function verify(string $password, string $hash): bool
	{
		return password_verify($password, $hash);
	}
}

/**
 * An application entity with the password column.
 */
#[ORM\Entity]
#[ORM\Table(name: '"user"')]
class PersistedUser implements AuthenticationUserInterface, PasswordAssignerInterface
{
	#[ORM\Id]
	#[ORM\Column(type: 'string', length: 36)]
	private string $id = '0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51';

	#[ORM\Column(type: 'string')]
	private string $username = 'john';

	#[ORM\Column(type: PasswordInterface::class, nullable: TRUE)]
	private ?PasswordInterface $password = NULL;

	public function getId(): string
	{
		return $this->id;
	}

	public function getRoles(): array
	{
		return [];
	}

	public function getUsername(): string
	{
		return $this->username;
	}

	public function setUsername(string $username): void
	{
		$this->username = $username;
	}

	public function getPassword(): ?PasswordInterface
	{
		return $this->password;
	}

	public function setPassword(?PasswordInterface $password): void
	{
		$this->password = $password;
	}
}

final class ArrayLogger implements LoggerInterface
{
	public array $errors = [];

	public function error(string $message): void
	{
		$this->errors[] = $message;
	}

	public function notice(string $message): void
	{
	}

	public function info(string $message): void
	{
	}
}

/**
 * The user with the given hash in the database, loaded by the entity manager like the query of the authenticator does.
 *
 * @return array{EntityManager, PersistedUser}
 */
function createPersistedUser(string $hash): array
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new AttributeDriver([], TRUE));
	$config->setProxyDir(TEMP_PATH . '/proxies');
	$config->setProxyNamespace('Proxies');

	if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
		$config->enableNativeLazyObjects(TRUE);
	}

	# the identity handler loads the user by the interface
	$resolveTargetEntityListener = new ResolveTargetEntityListener();
	$resolveTargetEntityListener->addResolveTargetEntity(UserInterface::class, PersistedUser::class, []);
	$eventManager = new EventManager();
	$eventManager->addEventListener([Events::loadClassMetadata, Events::onClassMetadataNotFound], $resolveTargetEntityListener);

	$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => TRUE], NULL, $eventManager);
	$em = (new ReflectionMethod(EntityManager::class, '__construct'))->isPublic()
		? new EntityManager($connection, $config, $eventManager)
		: EntityManager::create($connection, $config, $eventManager); # protected constructor in older doctrine/orm 2 versions

	(new SchemaTool($em))->createSchema([$em->getClassMetadata(PersistedUser::class)]);

	# inserted directly, the hash is stored as it is
	$connection->insert('"user"', ['id' => '0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51', 'username' => 'john', 'password' => $hash]);

	return [$em, $em->find(PersistedUser::class, '0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51')];
}

function hashInDatabase(EntityManager $em): string
{
	return (string) $em->getConnection()->fetchOne('SELECT password FROM "user"');
}

/**
 * @param string[] $without the optional arguments of the constructor that are not passed
 */
function createAuthenticator(?AuthenticationUserInterface $user, ?PasswordHashStrategyInterface $strategy = NULL, ?EntityManager $em = NULL, ?LoggerInterface $logger = NULL, array $without = []): Authenticator
{
	$executableQueryObjectFactory = new class($user) implements ExecutableQueryObjectFactoryInterface {
		public function __construct(
			private readonly ?AuthenticationUserInterface $user,
		) {
		}

		public function create(QueryObjectInterface $queryObject, ?ResultSetOptionsInterface $resultSetOptions = NULL): ExecutableQueryObjectInterface
		{
			return new class($this->user) implements ExecutableQueryObjectInterface {
				public function __construct(
					private readonly ?AuthenticationUserInterface $user,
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

	$arguments = ['passwordHashStrategy' => $strategy, 'em' => $em, 'userMapping' => new UserMapping(PersistedUser::class, []), 'logger' => $logger];

	return new Authenticator($executableQueryObjectFactory, $queryObjectFactory, $identityHandler, ...array_diff_key($arguments, array_flip($without)));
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

	# a hash with another cost takes at least the time of the current cost too
	$strategy = new CountingHashStrategy(needRehash: TRUE);
	assertAuthenticationFails(createAuthenticator(new RestrictedUser(new Password('$2y$04$' . str_repeat('a', 53), FALSE)), $strategy), 'wrong', NetteAuthenticator::InvalidCredential);
	Assert::same(1, $strategy->hashes);
});

test('A wrong password of a hash with a lower cost takes as long as a user that doesn\'t exist', static function (): void {
	# the costs are lower than in an application (10 and 12) to keep the test fast, the ratio of the times is what matters
	$strategy = new DefaultPasswordHashStrategy(['cost' => 9]);
	$oldHash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 5]);
	$times = ['old' => [], 'none' => []];

	for ($i = 0; $i < 7; ++$i) {
		foreach (['old' => new RestrictedUser(new Password($oldHash, FALSE)), 'none' => NULL] as $key => $user) {
			$authenticator = createAuthenticator($user, $strategy);
			$start = hrtime(TRUE);
			Assert::exception(static fn () => $authenticator->authenticate('john', 'wrong'), AuthenticationException::class);
			$times[$key][] = hrtime(TRUE) - $start;
		}
	}

	$median = static function (array $values): float {
		sort($values);

		return (float) $values[intdiv(count($values), 2)];
	};

	$old = $median($times['old']);
	$none = $median($times['none']);

	Assert::true(max($old, $none) / min($old, $none) < 1.5, sprintf('Median of a wrong password %.1f ms, of a user that doesn\'t exist %.1f ms.', $old / 1e6, $none / 1e6));
});

test('A hash with a lower cost is rehashed after a successful sign-in, the session keeps its fingerprint', static function (): void {
	PasswordType::setPasswordHashStrategy($strategy = new DefaultPasswordHashStrategy(['cost' => 5]));
	[$em, $user] = createPersistedUser(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));

	Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));

	$hash = hashInDatabase($em);
	Assert::match('$2y$05$%a%', $hash);
	Assert::true(password_verify('secret', $hash));
	Assert::same($hash, $user->getPassword()->getValue());

	# the session of the sign-in is accepted on the next request (the user loaded from the database again)
	$handler = new UserIdentityHandler($em);
	$stored = $handler->sleepIdentity($user);
	$em->clear();
	Assert::type(PersistedUser::class, $handler->wakeupIdentity($stored));

	PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));
});

test('A write of the user keeps a stored hash with an outdated cost, the next sign-in rehashes it', static function (): void {
	PasswordType::setPasswordHashStrategy($strategy = new DefaultPasswordHashStrategy(['cost' => 5]));
	[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));

	# e.g. a form that sets the loaded value again, the column is in the update
	$user->setPassword(new Password($user->getPassword()->getValue(), FALSE));
	$em->flush();
	Assert::same($hash, hashInDatabase($em));

	Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));
	Assert::match('$2y$05$%a%', hashInDatabase($em));

	PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));
});

test('A hash with the current cost is not changed', static function (): void {
	$strategy = new DefaultPasswordHashStrategy(['cost' => 4]);
	[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));

	Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));
	Assert::same($hash, hashInDatabase($em));
	Assert::same($hash, $user->getPassword()->getValue());
});

test('A password changed meanwhile is not overwritten', static function (): void {
	$strategy = new DefaultPasswordHashStrategy(['cost' => 5]);
	[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
	$em->getConnection()->executeStatement('UPDATE "user" SET password = ?', [$changed = password_hash('another', PASSWORD_BCRYPT, ['cost' => 5])]);

	Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));
	Assert::same($changed, hashInDatabase($em));
	Assert::same($hash, $user->getPassword()->getValue());
});

test('A failure of the rehash doesn\'t stop the sign-in', static function (): void {
	$strategy = new DefaultPasswordHashStrategy(['cost' => 5]);
	[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
	$em->getConnection()->executeStatement('DROP TABLE "user"');

	Assert::same($user, createAuthenticator($user, $strategy, $em, $logger = new ArrayLogger())->authenticate('john', 'secret'));
	Assert::count(1, $logger->errors);
	Assert::contains('was not rehashed', $logger->errors[0]);
	Assert::contains('no such table', $logger->errors[0]);
	Assert::notContains('secret', $logger->errors[0]);
	Assert::notContains('$2y$', $logger->errors[0]);

	# the session gets the fingerprint of the hash that is still stored, the entity manager is usable
	Assert::same($hash, $user->getPassword()->getValue());
	Assert::true($em->isOpen());
});

test('A concurrent sign-in that rehashed the password meanwhile keeps the fingerprint of the session', static function (): void {
	PasswordType::setPasswordHashStrategy($strategy = new DefaultPasswordHashStrategy(['cost' => 5]));
	[$em, $user] = createPersistedUser(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));

	# another request signed in and rehashed the password after this one loaded the user
	$em->getConnection()->executeStatement('UPDATE "user" SET password = ?', [$rehashed = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 5])]);

	Assert::same($user, createAuthenticator($user, $strategy, $em, $logger = new ArrayLogger())->authenticate('john', 'secret'));
	Assert::same($rehashed, hashInDatabase($em));
	Assert::same($rehashed, $user->getPassword()->getValue());
	Assert::same([], $logger->errors);

	# the session of the sign-in is accepted on the next request (the user loaded from the database again)
	$handler = new UserIdentityHandler($em);
	$stored = $handler->sleepIdentity($user);
	$em->clear();
	Assert::type(PersistedUser::class, $handler->wakeupIdentity($stored));

	PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));
});

test('A flush after the rehash doesn\'t overwrite a password changed meanwhile, other changes of the user are written', static function (): void {
	PasswordType::setPasswordHashStrategy($strategy = new DefaultPasswordHashStrategy(['cost' => 5]));

	# the update of the rehash changed the row; the row was rehashed by a concurrent sign-in
	foreach ([FALSE, TRUE] as $concurrent) {
		[$em, $user] = createPersistedUser(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));

		if ($concurrent) {
			$em->getConnection()->executeStatement('UPDATE "user" SET password = ?', [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 5])]);
		}

		Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));

		# another request resets the password after the sign-in, this one flushes later
		$em->getConnection()->executeStatement('UPDATE "user" SET password = ?', [$reset = password_hash('another', PASSWORD_BCRYPT, ['cost' => 5])]);
		$user->setUsername('jane');
		$em->flush();

		Assert::same($reset, hashInDatabase($em), $concurrent ? 'concurrent' : 'updated');
		Assert::same('jane', $em->getConnection()->fetchOne('SELECT username FROM "user"'));
	}

	# a user that is not managed by the entity manager is rehashed without an entry in its unit of work
	[$em, $user] = createPersistedUser(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
	$em->clear();
	Assert::same($user, createAuthenticator($user, $strategy, $em)->authenticate('john', 'secret'));
	Assert::match('$2y$05$%a%', hashInDatabase($em));
	Assert::same([], $em->getUnitOfWork()->getOriginalEntityData($user));

	PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));
});

test('The authenticator without the services for the rehash signs the user in and keeps the hash', static function (): void {
	$strategy = new DefaultPasswordHashStrategy(['cost' => 5]);

	# the constructor of 0.7.1, without the entity manager, the mapping and the logger
	[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
	Assert::same($user, createAuthenticator($user, $strategy, $em, NULL, ['em', 'userMapping', 'logger'])->authenticate('john', 'secret'));
	Assert::same($hash, hashInDatabase($em));
	Assert::same($hash, $user->getPassword()->getValue());

	# a missing service is not an error
	foreach ([['em'], ['userMapping']] as $without) {
		[$em, $user] = createPersistedUser($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
		Assert::same($user, createAuthenticator($user, $strategy, $em, $logger = new ArrayLogger(), $without)->authenticate('john', 'secret'));
		Assert::same($hash, hashInDatabase($em));
		Assert::same($hash, $user->getPassword()->getValue());
		Assert::same([], $logger->errors, implode(', ', $without));
	}
});
