<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\ForgotPassword\PasswordRequest;

use Nette\SmartObject;
use Nette\Http\IRequest;
use Doctrine\ORM\EntityManagerInterface;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\DoctrinePersistence\Badge\NonLoggableErrorBadge;
use SixtyEightPublishers\DoctrinePersistence\TransactionFactoryInterface;
use SixtyEightPublishers\User\Common\Entity\AccessRestrictedUserInterface;
use SixtyEightPublishers\DoctrinePersistence\Context\ErrorContextInterface;
use SixtyEightPublishers\User\ForgotPassword\Entity\PasswordRequestInterface;
use SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface;
use SixtyEightPublishers\User\ForgotPassword\Exception\PasswordRequestProcessException;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface;
use SixtyEightPublishers\User\ForgotPassword\Query\FindPasswordRequestByIdsQueryObjectFactoryInterface;

class PasswordRequestManager implements PasswordRequestManagerInterface
{
	use SmartObject;

	/** @var \SixtyEightPublishers\DoctrinePersistence\TransactionFactoryInterface  */
	private $transactionFactory;

	/** @var \SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface  */
	private $passwordHashStrategy;

	/** @var \SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface  */
	private $executableQueryObjectFactory;

	/** @var \SixtyEightPublishers\User\ForgotPassword\Query\FindPasswordRequestByIdsQueryObjectFactoryInterface  */
	private $findPasswordRequestByIdsQueryFactory;

	/** @var \Nette\Http\IRequest|NULL */
	private $httpRequest;

	/**
	 * @param \SixtyEightPublishers\DoctrinePersistence\TransactionFactoryInterface                               $transactionFactory
	 * @param \SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface                $passwordHashStrategy
	 * @param \SixtyEightPublishers\DoctrineQueryObjects\ExecutableQueryObjectFactoryInterface                    $executableQueryObjectFactory
	 * @param \SixtyEightPublishers\User\ForgotPassword\Query\FindPasswordRequestByIdsQueryObjectFactoryInterface $findPasswordRequestByIdsQueryFactory
	 * @param \Nette\Http\IRequest|NULL                                                                           $httpRequest
	 */
	public function __construct(TransactionFactoryInterface $transactionFactory, PasswordHashStrategyInterface $passwordHashStrategy, ExecutableQueryObjectFactoryInterface $executableQueryObjectFactory, FindPasswordRequestByIdsQueryObjectFactoryInterface $findPasswordRequestByIdsQueryFactory, ?IRequest $httpRequest = NULL)
	{
		$this->httpRequest = $httpRequest;
		$this->transactionFactory = $transactionFactory;
		$this->passwordHashStrategy = $passwordHashStrategy;
		$this->executableQueryObjectFactory = $executableQueryObjectFactory;
		$this->findPasswordRequestByIdsQueryFactory = $findPasswordRequestByIdsQueryFactory;
	}

	/**
	 * {@inheritdoc}
	 */
	public function findRequest($uid, $rid): PasswordRequestInterface
	{
		$request = $this->executableQueryObjectFactory->create($this->findPasswordRequestByIdsQueryFactory->create($uid, $rid))->fetchOne();

		# a request of a user without access (e.g. deactivated after the request) is not usable
		if (!$request instanceof PasswordRequestInterface || ($request->getUser() instanceof AccessRestrictedUserInterface && !$request->getUser()->hasAccess())) {
			throw PasswordRequestProcessException::missingRequest($uid, $rid);
		}

		if (TRUE === $request->isExpired()) {
			throw PasswordRequestProcessException::expiredRequest($request->getUser()->getId(), $request->getId());
		}

		return $request;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws \Throwable
	 */
	public function reset(PasswordRequestInterface $passwordRequest, string $password): void
	{
		$transaction = $this->transactionFactory->create(function (EntityManagerInterface $em, PasswordRequestInterface $passwordRequest, string $password) {
			$user = $passwordRequest->getUser();

			# only one of concurrent requests with the same link completes the request (the row is locked until the end of the transaction)
			if (!$this->complete($em, $passwordRequest)) {
				throw PasswordRequestProcessException::missingRequest($user->getId(), $passwordRequest->getId());
			}

			if ($this->passwordHashStrategy->needRehash($password)) {
				$password = $this->passwordHashStrategy->hash($password);
			}

			$passwordRequest->getResetDeviceInfo()->fill($this->httpRequest);
			$passwordRequest->setStatus($passwordRequest::STATUS_COMPLETED);
			$user->setPassword(new Password($password));

			$em->persist($passwordRequest);
			$em->persist($user);

			return $user;
		});

		$transaction->error(static function (ErrorContextInterface $context) use ($passwordRequest) {
			$e = $context->getError();

			# the link was already used (e.g. a double submit), an expected outcome that is not logged as an error
			if ($e instanceof PasswordRequestProcessException) {
				$context->addBadges(new NonLoggableErrorBadge($e));

				return;
			}

			throw new PasswordRequestProcessException($passwordRequest->getUser()->getId(), $passwordRequest->getId(), $e->getMessage(), 0, $e);
		});

		$transaction->withArguments([
			'passwordRequest' => $passwordRequest,
			'password' => $password,
		])->run();
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws \Throwable
	 */
	public function cancel(PasswordRequestInterface $passwordRequest): void
	{
		$transaction = $this->transactionFactory->create(function (EntityManagerInterface $em, PasswordRequestInterface $passwordRequest) {
			$passwordRequest->getResetDeviceInfo()->fill($this->httpRequest);
			$passwordRequest->setStatus($passwordRequest::STATUS_CANCELED);

			$em->persist($passwordRequest);

			return $passwordRequest;
		});

		$transaction->error(static function (ErrorContextInterface $context) use ($passwordRequest) {
			$e = $context->getError();

			if (!$e instanceof PasswordRequestProcessException) {
				throw new PasswordRequestProcessException($passwordRequest->getUser()->getId(), $passwordRequest->getId(), $e->getMessage(), 0, $e);
			}
		});

		$transaction->withArguments(['passwordRequest' => $passwordRequest])->run();
	}

	/**
	 * Changes the status `created` to `completed` in the database, returns FALSE if the request was completed (or canceled) meanwhile.
	 */
	private function complete(EntityManagerInterface $em, PasswordRequestInterface $passwordRequest): bool
	{
		$metadata = $em->getClassMetadata(get_class($passwordRequest));

		$changed = $em->createQuery(sprintf('UPDATE %s pr SET pr.status = :completed WHERE pr.id = :id AND pr.status = :created', $metadata->getName()))
			->setParameter('completed', $passwordRequest::STATUS_COMPLETED)
			->setParameter('created', $passwordRequest::STATUS_CREATED)
			->setParameter('id', $passwordRequest->getId(), $metadata->getTypeOfField('id'))
			->execute();

		return 1 === $changed;
	}
}
