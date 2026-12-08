<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\Common\DbalType;

use Tester\Assert;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use SixtyEightPublishers\User\Common\DbalType\Password\Password;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordType;
use SixtyEightPublishers\User\Common\DbalType\Password\PasswordInterface;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\DefaultPasswordHashStrategy;
use SixtyEightPublishers\User\Common\PasswordHashStrategy\PasswordHashStrategyInterface;

require __DIR__ . '/../../bootstrap.php';

if (!Type::hasType(PasswordInterface::class)) {
	Type::addType(PasswordInterface::class, PasswordType::class);
}

# the current cost is 5, the stored hashes have an outdated cost 4 (like 10 before PHP 8.4)
PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 5]));

function platform(): AbstractPlatform
{
	return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => TRUE])->getDatabasePlatform();
}

function toDatabase(mixed $value): ?string
{
	return Type::getType(PasswordInterface::class)->convertToDatabaseValue($value, platform());
}

test('A stored hash with an outdated cost is written as it is', static function (): void {
	$hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
	$loaded = Type::getType(PasswordInterface::class)->convertToPHPValue($hash, platform());

	Assert::same($hash, toDatabase($loaded));
	Assert::same($hash, toDatabase(new Password($hash, FALSE)));
	Assert::same($hash, toDatabase(new Password($hash)));
	Assert::same($hash, toDatabase($hash));
	Assert::same($hash, (new Password($hash))->getValue());
	Assert::true((new Password($hash))->verify('secret'));
});

test('A hash with the current cost is written as it is', static function (): void {
	$hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 5]);

	Assert::same($hash, toDatabase(new Password($hash, FALSE)));
	Assert::same($hash, toDatabase($hash));
});

test('A password in plain text is hashed with the current cost', static function (): void {
	foreach ([new Password('secret'), new Password('secret', FALSE), 'secret'] as $value) {
		$stored = toDatabase($value);

		Assert::match('$2y$05$%a%', $stored);
		Assert::true(password_verify('secret', $stored));
	}

	Assert::null(toDatabase(NULL));
});

test('A password in plain text with the prefix of a hash is hashed', static function (): void {
	$passwords = [
		'$argon2id$plain',
		'$argon2i$',
		'$2y$10$' . str_pad('my password', 53, '!'),
		'$2y$04$' . str_repeat('x', 52) . '!',
	];

	foreach ($passwords as $password) {
		# PHP recognizes it as a hash
		Assert::notNull(password_get_info($password)['algo'], $password);

		foreach ([(new Password($password))->getValue(), toDatabase($password), toDatabase(new Password($password, FALSE))] as $stored) {
			Assert::match('$2y$05$%a%', $stored, $password);
			Assert::true(password_verify($password, $stored), $password);
		}
	}

	# a hash with a suffix
	$password = password_hash('secret', PASSWORD_ARGON2ID) . ' my password';
	Assert::match('$2y$05$%a%', (new Password($password))->getValue());
});

test('A hash of any cost or algorithm is kept', static function (): void {
	$hashes = [
		password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]),
		password_hash('secret', PASSWORD_BCRYPT, ['cost' => 10]),
		password_hash('secret', PASSWORD_BCRYPT, ['cost' => 12]),
		password_hash('secret', PASSWORD_ARGON2I),
		password_hash('secret', PASSWORD_ARGON2ID),
		password_hash('secret', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]),
	];

	foreach ($hashes as $hash) {
		Assert::same($hash, (new Password($hash))->getValue());
		Assert::same($hash, toDatabase($hash));
		Assert::true((new Password($hash))->verify('secret'), $hash);
	}
});

test('A hash of a custom strategy that PHP doesn\'t recognize is still decided by the strategy', static function (): void {
	PasswordType::setPasswordHashStrategy(new class implements PasswordHashStrategyInterface {
		public function hash(string $password): string
		{
			return 'custom:' . strrev($password);
		}

		public function needRehash(string $password): bool
		{
			return !str_starts_with($password, 'custom:');
		}

		public function verify(string $password, string $hash): bool
		{
			return $hash === $this->hash($password);
		}
	});

	Assert::same('custom:terces', toDatabase('secret'));
	Assert::same('custom:terces', toDatabase('custom:terces'));
	Assert::same('custom:terces', (new Password('custom:terces'))->getValue());

	PasswordType::setPasswordHashStrategy(new DefaultPasswordHashStrategy(['cost' => 5]));
});
