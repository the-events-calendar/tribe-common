<?php
/**
 * Where a value holding secrets is stored.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

/**
 * A kind of storage, such as an option, that hooks its reads and writes into the registry and lists what it stores for
 * the conversion.
 *
 * @since 6.14.4
 */
interface Location {
	/**
	 * Returns the key that identifies the location, the same for every instance that points at the same storage.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	public function get_key(): string;

	/**
	 * Hooks the reads and writes of the location to the registry.
	 *
	 * @since 6.14.4
	 *
	 * @param Registry $registry The registry that decrypts on read and encrypts on write.
	 *
	 * @return void
	 */
	public function register( Registry $registry ): void;

	/**
	 * Removes the hooks register() added.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function unregister(): void;

	/**
	 * Returns whether a stored name belongs to the location.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name The stored name, such as an option name.
	 *
	 * @return bool
	 */
	public function matches( string $name ): bool;

	/**
	 * Returns the stored names the conversion checks.
	 *
	 * @since 6.14.4
	 *
	 * @param bool $autoloaded_only Whether to return only names WordPress loads on every request, which can be read
	 *                              without a query.
	 *
	 * @return string[]
	 */
	public function get_names( bool $autoloaded_only ): array;

	/**
	 * Returns a value as stored, serialized, without any read filter, or null when nothing is stored.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name The stored name.
	 *
	 * @return string|null
	 */
	public function read( string $name ): ?string;

	/**
	 * Replaces a stored value only if it is still the one read, keeping how it is stored, and runs no write hook.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name   The stored name.
	 * @param string $stored The serialized value read before.
	 * @param string $value  The serialized value to store.
	 *
	 * @return bool Whether the value was replaced.
	 */
	public function replace( string $name, string $stored, string $value ): bool;
}
