<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\ForgotPassword\Entity;

use Nette\Http\IRequest;
use Doctrine\ORM\Mapping as ORM;
use DeviceDetector\DeviceDetector;

#[ORM\Embeddable]
final class DeviceInfo
{
	/** @var string */
	#[ORM\Column(type: 'string', length: 45)]
	private $ip = '';

	/** @var string */
	#[ORM\Column(type: 'string', length: 100)]
	private $os = '';

	/** @var string */
	#[ORM\Column(type: 'string', length: 100)]
	private $userAgent = '';

	/**
	 * The address of the client is the remote address of the request: Nette takes it from `X-Forwarded-For` (or `Forwarded`)
	 * only behind a trusted proxy (`http.proxy`). Without the request (e.g. in CLI) `REMOTE_ADDR` is used, headers sent
	 * by the client (`Client-IP`, `X-Forwarded-For`) never.
	 *
	 * @param \Nette\Http\IRequest|NULL $request
	 *
	 * @return void
	 */
	public function fill(?IRequest $request = NULL): void
	{
		$this->ip = NULL !== $request ? (string) $request->getRemoteAddress() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		$userAgent = NULL !== $request ? (string) $request->getHeader('User-Agent') : (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

		$detector = new DeviceDetector($userAgent);
		$detector->parse();
		$this->os = sprintf(
			'%s %s %s',
			$detector->getOs('name'),
			$detector->getOs('version'),
			$detector->getOs('platform')
		);
		$this->userAgent = sprintf(
			'%s - %s %s, engine: %s %s',
			$detector->getClient('type'),
			$detector->getClient('name'),
			$detector->getClient('version'),
			$detector->getClient('engine'),
			$detector->getClient('engine_version')
		);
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
}
