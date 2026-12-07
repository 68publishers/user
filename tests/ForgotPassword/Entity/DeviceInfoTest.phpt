<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Tests\ForgotPassword\Entity;

use Tester\Assert;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use SixtyEightPublishers\User\ForgotPassword\Entity\DeviceInfo;

require __DIR__ . '/../../bootstrap.php';

const CHROME_ON_LINUX = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
const SAFARI_ON_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Mobile/15E148 Safari/604.1';

function fill(array $server): DeviceInfo
{
	unset($_SERVER['HTTP_CLIENT_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);
	$_SERVER = $server + $_SERVER;

	$deviceInfo = new DeviceInfo();
	$deviceInfo->fill();

	return $deviceInfo;
}

function assertFits(DeviceInfo $deviceInfo): void
{
	foreach ([[$deviceInfo->getIp(), DeviceInfo::IP_LENGTH], [$deviceInfo->getOs(), DeviceInfo::OS_LENGTH], [$deviceInfo->getUserAgent(), DeviceInfo::USER_AGENT_LENGTH]] as [$value, $length]) {
		Assert::true(mb_check_encoding($value, 'UTF-8'));
		Assert::true(mb_strlen($value, 'UTF-8') <= $length);
		Assert::same(0, preg_match('/\p{Cc}/u', $value));
	}
}

function fillRequest(string $userAgent, string $remoteAddress = '127.0.0.1'): DeviceInfo
{
	$deviceInfo = new DeviceInfo();
	$deviceInfo->fill(new Request(new UrlScript('http://localhost/'), headers: ['User-Agent' => $userAgent], remoteAddress: $remoteAddress));

	return $deviceInfo;
}

test('Without a User-Agent and a remote address (CLI)', static function (): void {
	$deviceInfo = fill([]);

	Assert::same('', $deviceInfo->getIp());
	Assert::type('string', $deviceInfo->getOs());
	Assert::type('string', $deviceInfo->getUserAgent());
});

test('The remote address and the User-Agent are used', static function (): void {
	$deviceInfo = fill(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => CHROME_ON_LINUX]);

	Assert::same('127.0.0.1', $deviceInfo->getIp());
	Assert::contains('Linux', $deviceInfo->getOs());
	Assert::contains('Chrome', $deviceInfo->getUserAgent());
});

test('Headers of the client are not used without the request', static function (): void {
	$deviceInfo = fill(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7', 'HTTP_CLIENT_IP' => '198.51.100.1']);

	Assert::same('10.0.0.1', $deviceInfo->getIp());
});

test('The remote address and the User-Agent of the request are used', static function (): void {
	fill(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CLIENT_IP' => '198.51.100.1', 'HTTP_USER_AGENT' => CHROME_ON_LINUX]);

	# Nette resolves the client address behind a trusted proxy, the request carries it as the remote address
	$deviceInfo = new DeviceInfo();
	$deviceInfo->fill(new Request(new UrlScript('http://localhost/'), headers: ['User-Agent' => SAFARI_ON_IPHONE], remoteAddress: '203.0.113.7'));

	Assert::same('203.0.113.7', $deviceInfo->getIp());
	Assert::contains('Safari', $deviceInfo->getUserAgent());

	$deviceInfo->fill(new Request(new UrlScript('http://localhost/')));

	Assert::same('', $deviceInfo->getIp());
});

test('Every call detects the current User-Agent', static function (): void {
	$chrome = fill(['HTTP_USER_AGENT' => CHROME_ON_LINUX]);
	$safari = fill(['HTTP_USER_AGENT' => SAFARI_ON_IPHONE]);

	Assert::contains('Chrome', $chrome->getUserAgent());
	Assert::contains('Safari', $safari->getUserAgent());
	Assert::contains('iOS', $safari->getOs());
});

test('The column lengths of the mapping are the constants', static function (): void {
	$lengths = [];

	foreach ((new \ReflectionClass(DeviceInfo::class))->getProperties() as $property) {
		$lengths[$property->getName()] = $property->getAttributes(\Doctrine\ORM\Mapping\Column::class)[0]->newInstance()->length;
	}

	Assert::same(['ip' => DeviceInfo::IP_LENGTH, 'os' => DeviceInfo::OS_LENGTH, 'userAgent' => DeviceInfo::USER_AGENT_LENGTH], $lengths);
	Assert::same([45, 100, 100], [DeviceInfo::IP_LENGTH, DeviceInfo::OS_LENGTH, DeviceInfo::USER_AGENT_LENGTH]);
});

test('A long User-Agent is cut to the length of the column', static function (): void {
	# the client version is taken from the User-Agent as it is
	$deviceInfo = fillRequest('Mozilla/5.0 (X11; Linux x86_64) Chrome/' . str_repeat('1', 5000));

	assertFits($deviceInfo);
	Assert::same(DeviceInfo::USER_AGENT_LENGTH, mb_strlen($deviceInfo->getUserAgent()));
	Assert::same('browser - Chrome 111', substr($deviceInfo->getUserAgent(), 0, 20));
});

test('A long version of the OS is cut to the length of the column', static function (): void {
	foreach ([
		'Mozilla/5.0 (Linux; Android 1' . str_repeat('1', 300) . '; K) Chrome/120.0 Mobile Safari/537.36',
		'Mozilla/5.0 (iPhone; CPU iPhone OS 17_' . str_repeat('1', 300) . ' like Mac OS X) Version/17.1 Mobile/15E148 Safari/604.1',
	] as $userAgent) {
		$deviceInfo = fillRequest($userAgent);

		assertFits($deviceInfo);
		Assert::same(DeviceInfo::OS_LENGTH, mb_strlen($deviceInfo->getOs()));
	}
});

test('A long address is cut to the length of the column', static function (): void {
	$deviceInfo = fillRequest(CHROME_ON_LINUX, str_repeat('a', 500));

	assertFits($deviceInfo);
	Assert::same(str_repeat('a', DeviceInfo::IP_LENGTH), $deviceInfo->getIp());

	$deviceInfo = fill(['REMOTE_ADDR' => str_repeat('b', 500), 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/' . str_repeat('1', 5000)]);

	assertFits($deviceInfo);
	Assert::same(str_repeat('b', DeviceInfo::IP_LENGTH), $deviceInfo->getIp());
	Assert::same(DeviceInfo::USER_AGENT_LENGTH, mb_strlen($deviceInfo->getUserAgent()));
});

test('Multibyte characters are cut by characters, not bytes', static function (): void {
	# the address goes through as it is (DeviceDetector keeps only known names and versions)
	$deviceInfo = fillRequest(str_repeat('Příliš žluťoučký kůň 😀', 20), str_repeat('ž😀', 40));

	assertFits($deviceInfo);
	Assert::same(str_repeat('ž😀', 22) . 'ž', $deviceInfo->getIp());
});

test('Invalid UTF-8 and control characters are not stored', static function (): void {
	$deviceInfo = fillRequest("Mozilla/5.0 \x01\x1B\xC3\x28\xFF Chrome/1\x00", "1.2.3.4\xC3\x28\xFF\x00\x01\n\x7F\u{85}ž" . str_repeat('9', 100));

	assertFits($deviceInfo);
	# invalid bytes are replaced (mbstring) or removed (symfony/polyfill-mbstring), the valid characters stay
	Assert::match('~^1\.2\.3\.4[^ž]*ž9+$~u', $deviceInfo->getIp());
	Assert::same(DeviceInfo::IP_LENGTH, mb_strlen($deviceInfo->getIp()));
});
