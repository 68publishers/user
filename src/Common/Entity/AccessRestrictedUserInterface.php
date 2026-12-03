<?php

declare(strict_types=1);

namespace SixtyEightPublishers\User\Common\Entity;

/**
 * An optional interface of the user entity, e.g. a deactivated user or a user without a role with access to the application.
 * A user without access can't sign in (`Authenticator::NotApproved`), their session is signed out on the next request
 * (`IdentityHandler`) and they can't request or complete the reset of the password (as if the account didn't exist).
 */
interface AccessRestrictedUserInterface
{
	public function hasAccess(): bool;
}
