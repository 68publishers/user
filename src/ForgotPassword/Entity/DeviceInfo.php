<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\ForgotPassword\Entity;

use Nette\Http\IRequest;
use Doctrine\ORM\Mapping as ORM;
use DeviceDetector\DeviceDetector;

#[ORM\Embeddable]
final class DeviceInfo
{
	public const IP_LENGTH = 45;
	public const OS_LENGTH = 100;
	public const USER_AGENT_LENGTH = 100;

	/** @var string */
	#[ORM\Column(type: 'string', length: self::IP_LENGTH)]
	private $ip = '';

	/** @var string */
	#[ORM\Column(type: 'string', length: self::OS_LENGTH)]
	private $os = '';

	/** @var string */
	#[ORM\Column(type: 'string', length: self::USER_AGENT_LENGTH)]
	private $userAgent = '';

	/**
	 * The address of the client is the remote address of the request: Nette takes it from `X-Forwarded-For` (or `Forwarded`)
	 * only behind a trusted proxy (`http.proxy`). Without the request (e.g. in CLI) `REMOTE_ADDR` is used, headers sent
	 * by the client (`Client-IP`, `X-Forwarded-For`) never.
	 * The values are cut to the length of their columns, so a long `User-Agent` doesn't break saving the request.
	 *
	 * @param \Nette\Http\IRequest|NULL $request
	 *
	 * @return void
	 */
	public function fill(?IRequest $request = NULL): void
	{
		$this->ip = $this->normalize(NULL !== $request ? (string) $request->getRemoteAddress() : (string) ($_SERVER['REMOTE_ADDR'] ?? ''), self::IP_LENGTH);
		$userAgent = NULL !== $request ? (string) $request->getHeader('User-Agent') : (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

		$detector = new DeviceDetector($userAgent);
		$detector->parse();
		$this->os = $this->normalize(sprintf(
			'%s %s %s',
			$detector->getOs('name'),
			$detector->getOs('version'),
			$detector->getOs('platform')
		), self::OS_LENGTH);
		$this->userAgent = $this->normalize(sprintf(
			'%s - %s %s, engine: %s %s',
			$detector->getClient('type'),
			$detector->getClient('name'),
			$detector->getClient('version'),
			$detector->getClient('engine'),
			$detector->getClient('engine_version')
		), self::USER_AGENT_LENGTH);
	}

	/**
	 * @return string
	 */
	public function getIp(): string
	{
		return $this->ip;
	}

	/**
	 * @return string
	 */
	public function getOs(): string
	{
		return $this->os;
	}

	/**
	 * @return string
	 */
	public function getUserAgent(): string
	{
		return $this->userAgent;
	}

	/**
	 * Invalid UTF-8 and control characters are rejected by the database, the length is in characters (not bytes).
	 */
	private function normalize(string $value, int $length): string
	{
		return mb_substr((string) preg_replace('/\p{Cc}/u', '', mb_scrub($value, 'UTF-8')), 0, $length, 'UTF-8');
	}
}
