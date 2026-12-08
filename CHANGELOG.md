# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.7.2] - 2026-12-08

### Changed

- Passwords hashed with an outdated cost (or algorithm) are rehashed after a successful sign-in. `Authenticator` updates only the password column (`UserMapping::FIELD_PASSWORD`) of a user entity that implements `PasswordAssignerInterface`, and only if the stored hash didn't change meanwhile. It gets the new optional (autowired) dependencies `EntityManagerInterface`, `UserMapping` and `LoggerInterface`. The rehash needs the entity manager and the mapping, without them nothing is rehashed; the logger only logs a failure of the update, without it the failure is not logged. The session of the sign-in keeps a valid fingerprint of the credentials, other sessions of the user are signed out once after the rehash if the fingerprint contains the hash (the default one does). A failure of the update doesn't stop the sign-in.
- A wrong password of a user whose hash has an outdated cost takes at least as long as the verification of a hash with the current cost.

### Fixed

- A stored hash with an outdated cost is not hashed again when written (e.g. the loaded `Password` set to the entity again), the password stays usable. `Password` and `PasswordType` hash only a value that is not a bcrypt or argon2 hash in its full format recognized by PHP (`password_get_info()`) and that the strategy wants to hash (`needRehash()`), a password in plain text (also one with just the prefix of a hash, e.g. `$argon2id$...`) is hashed as before.
- A failed automatic sign-in after a password reset doesn't fail the reset. `ResetPasswordControl` (with `setAutoLogin(TRUE)`) logs the `AuthenticationException` (as info for a user that is not found or not approved, otherwise as error) and calls `onSuccess` without signing the user in (e.g. a user that can't sign in with a password).

## [0.7.1] - 2026-12-08

### Fixed

- A long `User-Agent` (or a long version of the OS in it) no longer breaks saving a password request. `DeviceInfo::fill()` cuts the IP address, the OS and the user agent to the lengths of their columns (the new constants `DeviceInfo::IP_LENGTH`, `OS_LENGTH` and `USER_AGENT_LENGTH`) by characters, replaces invalid UTF-8 and removes control characters.
- A reset link used a second time (e.g. a double submit) is no longer logged as an error. `PasswordRequestManager::reset()` marks its `PasswordRequestProcessException` as not loggable (`NonLoggableErrorBadge`), other errors of the reset are logged as before.

### Changed

- The package requires `ext-mbstring` (or `symfony/polyfill-mbstring`).

## [0.7.0] - 2026-12-03

### Added

- The optional interface `AccessRestrictedUserInterface` of the user entity (`hasAccess()`, e.g. a deactivated user or a user without a role with access). A user without access can't sign in (`Authenticator::NotApproved`, checked after the password so the response doesn't tell anybody else whether the account exists), the `IdentityHandler` signs out their sessions on the next request (also of the requests that don't run the application, e.g. an API) and `PasswordRequestFactory` / `PasswordRequestManager::findRequest()` answer the reset of the password as if the account didn't exist.
- The session keeps a fingerprint of the credentials (the username and the hash of the password), `IdentityHandler` signs out a session with another fingerprint: a reset or a change of the password (or of the username) signs out the other sessions of the user. The optional interface `CredentialsFingerprintInterface` of the user entity replaces the default fingerprint (e.g. a "security stamp" column).

### Changed

- Every signed-in user is signed out once after the upgrade, sessions without the fingerprint of the credentials are not accepted (BC break).
- `DeviceInfo::fill()` accepts `Nette\Http\IRequest` and stores its remote address and `User-Agent`. `PasswordRequestFactory` and `PasswordRequestManager` pass the HTTP request (a new optional constructor argument). Without the request, `REMOTE_ADDR` is stored.

### Security

- `DeviceInfo` stored the IP address from `Client-IP` or `X-Forwarded-For` sent by the client. The remote address of the request is stored now, Nette takes the address of the client from the forwarded headers only behind a trusted proxy (`http: proxy:`).
- A link to reset the password could be used by concurrent requests more than once. `PasswordRequestManager::reset()` completes the request by a conditional update (`WHERE status = created`) and only the first request sets the password, the other ones end with `PasswordRequestProcessException`.
- The sign-in of a user that doesn't exist (or has no password) was faster than with a wrong password and told whether the account exists. `Authenticator` hashes the password in that case (a new optional constructor argument `PasswordHashStrategyInterface`, autowired).

## [0.6.0] - 2026-10-28

### Added

- Added Nette Tester tests (DI container with a typical application configuration, `DeviceInfo`, `CancelPasswordRequestPresenterTrait`, `AuthenticatorMount`, `PasswordHasBeenResetEmail`) and GitHub Actions (coding style, tests on PHP 8.3, 8.4 and 8.5 with highest dependencies and on PHP 8.3 with lowest dependencies) and a docker dev environment with PHP 8.3, 8.4 and 8.5.
- Added support for `doctrine/orm` 3, `symfony/event-dispatcher` 8, `matomo/device-detector` 5 and 6.
- Added tests of the entity mapping combined with an annotation-mapped (`doctrine/orm` 2) or attribute-mapped application user entity.
- Declared the directly used dependency `doctrine/orm` (`^2.10 || ^3.0`).

### Changed

- Minimal PHP version is 8.3 (BC break).
- The entities `PasswordRequest` and `DeviceInfo` are mapped with PHP attributes instead of annotations and registered with `EntityMapping::DRIVER_ATTRIBUTE` (BC break: a mapping driver service of the type `Doctrine\ORM\Mapping\Driver\AttributeDriver` is required in the container). The database schema is unchanged.
- Requires `68publishers/doctrine-bridge` `^2.0`, `68publishers/doctrine-persistence` `^0.4`, `68publishers/doctrine-query-objects` `^0.3`, `68publishers/smart-nette-component` `^2.0` and `68publishers/translation-bridge` `^3.0` (BC break).
- Minimal versions are `nette/security` 3.1.8, `nette/application` 3.1, `nette/di` 3.1.3 and `nette/utils` 3.2.10.
- The authenticator service is registered with the type `Nette\Security\Authenticator` instead of the deprecated `Nette\Security\IAuthenticator`. It is now also autowired for `Nette\Security\Authenticator`.
- `DeviceInfo::fill()` creates a new device detector on every call (a static detector kept the User-Agent of the first call).
- `PasswordRequest::$updated` is set in UTC on update (like on creation).
- Replaced deprecated `IAuthenticator` constants, `Strings::contains()` and `PhpLiteral` with `Authenticator::Failure` (etc.), `str_contains()` and `Literal`.
- Migrated PHP-CS-Fixer to v3 (`.php-cs-fixer.dist.php`) and applied it, updated `nette/tester` to `^2.6`, `roave/security-advisories` to `dev-latest`, `contributte/mailing` (dev) to `^0.5 || ^0.6 || ^0.7` and `psr/log` (dev) to `^1.0 || ^2.0 || ^3.0`.

### Removed

- Removed the class `SixtyEightPublishers\User\Common\EventSubscriber\HashUserPasswordSubscriber` (BC break). It was never registered by the bundle and caused a `TypeError` with the `Password` value object, passwords are hashed by the `Password` value object and the `PasswordType`.
- Removed Travis CI and Scrutinizer configurations.

### Fixed

- `DeviceInfo::fill()` no longer fails without the `User-Agent` header or the remote address (e.g. in CLI), and only the first (client) address of `X-Forwarded-For` is stored.
- `CancelPasswordRequestPresenterTrait` uses `getAction()` instead of the deprecated property `$action` (deprecation with `nette/application` 3.2).
- Removed the import of the non-existent class `DoctrineIdentityExtension` in `UserBundleExtension`.
- PHP 8.4 deprecation of the implicitly nullable parameter `$previous` in `PasswordRequestProcessException::__construct()`.

## [0.5.2] - 2024-08-06

### Changed

- Renamed the argument `user` to `userEntity` in the class `PasswordHasBeenResetEmail` due to a collision with the nette/security user in templates.

## [0.5.1] - 2024-08-06

### Changed

- Allowed `nette/utils` v4 and `symfony/event-dispatcher` v7.

## [0.5.0] - 2023-01-06

### Changed

- Support for `nette/security` 3.1 (`IdentityHandler`).

### Removed

- Removed the whole `DoctrineIdentity` namespace, an `IdentityHandler` was added into the `Authentication` namespace.

## [0.4.1] - 2023-01-06

### Fixed

- Fixed password verifying in the Authenticator.

## [0.4.0] - 2023-01-06

### Changed

- The value of the `Password` value object cannot be null.

## [0.3.0] - 2023-01-03

### Changed

- Added PHP 8.1 into `composer.json` and support warning into the README.

## [0.2.4] - 2022-01-25

### Added

- Optional sending of emails about a forgotten password for non-registered users.

## [0.2.3] - 2022-01-21

### Fixed

- Fixed the option `doctrine_identity.namespace`.

## [0.2.2] - 2021-11-04

### Changed

- Forgot password: an error is not logged if a user is not registered.

## [0.2.1] - 2020-12-10

### Changed

- Updated the version of `68publishers/doctrine-bridge`.

## [0.2] - 2020-11-30

### Added

- Reset password: automatic login.
- The main extension `UserBundleExtension` implements `DatabaseTypeProviderInterface`.

### Changed

- Password type and renamed mapping fields.

## [0.1] - 2020-11-23

### Added

- Authentication (authenticator, sign-in control, logout trait, CSRF token factory), forgotten password and Doctrine identity.

## [0.0.0] - 2017-01-12

### Added

- Initial commit.

[Unreleased]: https://github.com/68publishers/user/compare/v0.7.2...HEAD
[0.7.2]: https://github.com/68publishers/user/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/68publishers/user/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/68publishers/user/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/68publishers/user/compare/v0.5.2...v0.6.0
[0.5.2]: https://github.com/68publishers/user/compare/v0.5.1...v0.5.2
[0.5.1]: https://github.com/68publishers/user/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/68publishers/user/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/68publishers/user/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/68publishers/user/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/68publishers/user/compare/v0.2.4...v0.3.0
[0.2.4]: https://github.com/68publishers/user/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/68publishers/user/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/68publishers/user/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/68publishers/user/compare/v0.2...v0.2.1
[0.2]: https://github.com/68publishers/user/compare/v0.1...v0.2
[0.1]: https://github.com/68publishers/user/compare/v0.0.0...v0.1
[0.0.0]: https://github.com/68publishers/user/releases/tag/v0.0.0
