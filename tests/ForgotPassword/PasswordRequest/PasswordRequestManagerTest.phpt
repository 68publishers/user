<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\ForgotPassword\PasswordRequest;

use Tester\Assert;
use ReflectionMethod;
use Nette\Http\Request;
use Doctrine\ORM\Events;
use Nette\Http\UrlScript;
use Psr\Log\AbstractLogger;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\ResolveTargetEntityListener;
use SixtyEightPublishers\User\Tests\Fixtures\Restricted\User;
use SixtyEightPublishers\DoctrinePersistence\TransactionFactory;
use SixtyEightPublishers\DoctrinePersistence\TransactionTracker;
use SixtyEightPublishers\User\ForgotPassword\Entity\UserInterface;
use SixtyEightPublishers\DoctrineQueryObjects\QueryObjectInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordType;
use SixtyEightPublishers\User\ForgotPassword\Entity\PasswordRequest;
use SixtyEightPublishers\DoctrinePersistence\FinallyCallbackQueueInvoker;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ResultSet\ResultSetOptionsInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface;
use SixtyEightPublishers\User\ForgotPassword\PasswordRequest\PasswordRequestManager;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\DefaultPasswordHashStrategy;
use SixtyEightPublishers\User\ForgotPassword\Exception\PasswordRequestProcessException;
use SixtyEightPublishers\User\ForgotPassword\Query\FindPasswordRequestByIdsQueryObject;
use SixtyEightPublishers\DoctrinePersistence\TransactionExtender\ErrorLogTransactionExtender;
use SixtyEightPublishers\User\ForgotPassword\Query\FindPasswordRequestByIdsQueryObjectFactoryInterface;

require __DIR__ . '/../../bootstrap.php';

if (!Type::hasType('uuid')) {
	Type::addType('uuid', GuidType::class);
}

PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 4]));

function createEntityManager(): EntityManager
{
	$driver = new AttributeDriver([__DIR__ . '/../../../src/ForgotPassword/Entity', __DIR__ . '/../../Fixtures/Restricted'], TRUE);

	$config = new Configuration();
	$config->setMetadataDriverImpl($driver);
	$config->setProxyDir(TEMP_PATH . '/proxies');
	$config->setProxyNamespace('Proxies');
	$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, TRUE));

	if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
		$config->enableNativeLazyObjects(TRUE);
	}

	$resolveTargetEntityListener = new ResolveTargetEntityListener();
	$resolveTargetEntityListener->addResolveTargetEntity(UserInterface::class, User::class, []);
	$eventManager = new EventManager();
	$eventManager->addEventListener([Events::loadClassMetadata, Events::onClassMetadataNotFound], $resolveTargetEntityListener);

	$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => TRUE], NULL, $eventManager);
	$em = (new ReflectionMethod(EntityManager::class, '__construct'))->isPublic()
		? new EntityManager($connection, $config, $eventManager)
		: EntityManager::create($connection, $config, $eventManager); # protected constructor in older doctrine/orm 2 versions

	(new SchemaTool($em))->createSchema([$em->getClassMetadata(User::class), $em->getClassMetadata(PasswordRequest::class)]);

	return $em;
}

final class ArrayLogger extends AbstractLogger
{
	public array $records = [];

	public function log($level, $message, array $context = []): void
	{
		$this->records[] = [$level, (string) $message];
	}
}

/**
 * The manager with a stub of the query (finds the request by its ID) and the error log of transactions.
 */
function createManager(EntityManager $em, ?Request $httpRequest = NULL, ?ArrayLogger $logger = NULL): PasswordRequestManager
{
	$executableQueryObjectFactory = new class($em) implements ExecutableQueryObjectFactoryInterface {
		public function __construct(
			private readonly EntityManager $em,
		) {
		}

		public function create(QueryObjectInterface $queryObject, ?ResultSetOptionsInterface $resultSetOptions = NULL): ExecutableQueryObjectInterface
		{
			$request = $this->em->find(PasswordRequest::class, (fn () => $this->passwordRequestId)->call($queryObject));

			return new class($request) implements ExecutableQueryObjectInterface {
				public function __construct(
					private readonly ?PasswordRequest $request,
				) {
				}

				public function count(?Paginator $paginator = NULL): int
				{
					return NULL === $this->request ? 0 : 1;
				}

				public function fetch()
				{
					return NULL === $this->request ? [] : [$this->request];
				}

				public function fetchOne()
				{
					return $this->request;
				}
			};
		}
	};

	$findQueryFactory = new class implements FindPasswordRequestByIdsQueryObjectFactoryInterface {
		public function create($userId, $passwordRequestId): QueryObjectInterface
		{
			return new FindPasswordRequestByIdsQueryObject($userId, $passwordRequestId);
		}
	};

	$transactionFactory = new TransactionFactory($em, new FinallyCallbackQueueInvoker(), new TransactionTracker());
	$transactionFactory->addTransactionExtender(new ErrorLogTransactionExtender($logger ?? new ArrayLogger()));

	return new PasswordRequestManager(
		$transactionFactory,
		new DefaultPasswordHashStrategy(['cost' => 4]),
		$executableQueryObjectFactory,
		$findQueryFactory,
		$httpRequest,
	);
}

/**
 * @return array{EntityManager, User, PasswordRequest}
 */
function createRequest(): array
{
	$em = createEntityManager();
	$user = new User('0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51', 'john@example.com');
	$request = new PasswordRequest($user);
	$em->persist($user);
	$em->persist($request);
	$em->flush();

	return [$em, $user, $request];
}

function statusInDatabase(EntityManager $em, PasswordRequest $request): string
{
	return (string) $em->getConnection()->fetchOne('SELECT status FROM password_request WHERE id = ?', [(string) $request->getId()]);
}

test('The reset completes the request and sets the password', static function (): void {
	[$em, $user, $request] = createRequest();

	createManager($em)->reset($request, 'new-password');

	Assert::same(PasswordRequest::STATUS_COMPLETED, statusInDatabase($em, $request));
	Assert::true($user->password->verify('new-password'));
});

test('A request completed meanwhile by a concurrent reset is not completed again', static function (): void {
	[$em, $user, $request] = createRequest();
	$manager = createManager($em, logger: $logger = new ArrayLogger());

	# another request with the same link completed it after this one loaded it
	$em->getConnection()->executeStatement('UPDATE password_request SET status = ? WHERE id = ?', [PasswordRequest::STATUS_COMPLETED, (string) $request->getId()]);

	Assert::exception(static fn () => $manager->reset($request, 'attacker-password'), PasswordRequestProcessException::class);
	Assert::null($user->password);

	# a link used a second time is an expected outcome, not an error
	Assert::same([], $logger->records);
});

test('An unexpected error of the reset is still logged', static function (): void {
	[$em, , $request] = createRequest();
	$manager = createManager($em, logger: $logger = new ArrayLogger());

	$em->getConnection()->executeStatement('DROP TABLE password_request');

	Assert::exception(static fn () => $manager->reset($request, 'new-password'), PasswordRequestProcessException::class);
	Assert::count(1, $logger->records);
	Assert::same('error', $logger->records[0][0]);
});

test('A request of a user without access is not usable', static function (): void {
	[$em, $user, $request] = createRequest();
	$manager = createManager($em);

	Assert::same($request, $manager->findRequest($user->getId(), $request->getId()));

	$user->active = FALSE;

	Assert::exception(static fn () => $manager->findRequest($user->getId(), $request->getId()), PasswordRequestProcessException::class);
});

test('The cancellation cancels the request and stores the device of the request', static function (): void {
	[$em, , $request] = createRequest();

	createManager($em, new Request(new UrlScript('http://localhost/'), remoteAddress: '203.0.113.7'))->cancel($request);

	Assert::same(PasswordRequest::STATUS_CANCELED, statusInDatabase($em, $request));
	Assert::same('203.0.113.7', $request->getResetDeviceInfo()->getIp());
});
