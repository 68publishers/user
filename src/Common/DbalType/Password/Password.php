<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Common\DbalType\Password;

final class Password implements PasswordInterface
{
	/** @var string  */
	private string $value;

	/**
	 * @param string $password
	 * @param bool   $rehash
	 */
	public function __construct(string $password, bool $rehash = TRUE)
	{
		if ($rehash) {
			$passwordHashStrategy = PasswordType::getPasswordHashStrategy();

			# a hash (of an outdated cost too) is kept, hashing it again would make the password unusable
			if (!$this->isHash($password) && $passwordHashStrategy->needRehash($password)) {
				$password = $passwordHashStrategy->hash($password);
			}
		}

		$this->value = $password;
	}

	/**
	 * {@inheritDoc}
	 */
	public function getValue(): string
	{
		return $this->value;
	}

	/**
	 * {@inheritDoc}
	 */
	public function verify(string $password): bool
	{
		return PasswordType::getPasswordHashStrategy()->verify($password, $this->getValue());
	}

	/**
	 * {@inheritDoc}
	 */
	public function __toString(): string
	{
		return $this->getValue();
	}

	/**
	 * A bcrypt or argon2 hash in its full format. PHP recognizes argon2 by the prefix only ("$argon2id$..."), bcrypt by any 60 characters starting with "$2y$<cost>$".
	 */
	private function isHash(string $value): bool
	{
		return NULL !== password_get_info($value)['algo']
			&& 1 === preg_match('~^(?:\$2y\$\d{2}\$[./A-Za-z0-9]{53}|\$argon2id?\$(?:v=\d+\$)?m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+/]+\$[A-Za-z0-9+/]+)$~D', $value);
	}
}
