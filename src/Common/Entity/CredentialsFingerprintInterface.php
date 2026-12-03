<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Common\Entity;

/**
 * An optional interface of the user entity that replaces the default fingerprint of the credentials (the username and the hash of the password).
 * The session keeps the fingerprint of the moment of the sign-in, a session with another fingerprint is signed out (`IdentityHandler`).
 * Return a value that changes with every change of the credentials, e.g. a "security stamp" column.
 */
interface CredentialsFingerprintInterface
{
	public function getCredentialsFingerprint(): string;
}
