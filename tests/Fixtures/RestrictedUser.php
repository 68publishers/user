<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\Fixtures;

use SixtyEightPublishers\User\Common\DbalType\Password\PasswordInterface;
use SixtyEightPublishers\User\Common\Entity\AccessRestrictedUserInterface;
use SixtyEightPublishers\User\Authentication\Entity\UserInterface as AuthenticationUserInterface;
use SixtyEightPublishers\User\ForgotPassword\Entity\UserInterface as ForgotPasswordUserInterface;

/**
 * A user with the optional access check, e.g. a deactivated user.
 */
final class RestrictedUser implements AuthenticationUserInterface, ForgotPasswordUserInterface, AccessRestrictedUserInterface
{
	public bool $access = TRUE;

	public string $username = 'john';

	public function __construct(
		public ?PasswordInterface $password = NULL,
	) {
	}

	public function getId(): string
	{
		return '0b6ef2a3-0d2b-4b8e-9d7c-1b2f6b8e2a51';
	}

	public function getRoles(): array
	{
		return [];
	}

	public function getUsername(): string
	{
		return $this->username;
	}

	public function getEmail(): string
	{
		return 'john@example.com';
	}

	public function getPassword(): ?PasswordInterface
	{
		return $this->password;
	}

	public function setPassword(?PasswordInterface $password): void
	{
		$this->password = $password;
	}

	public function hasAccess(): bool
	{
		return $this->access;
	}
}
