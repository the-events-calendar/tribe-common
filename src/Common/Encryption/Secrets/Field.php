<?php
/**
 * A field of a stored value that holds a secret.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use InvalidArgumentException;

/**
 * Where a secret sits inside a stored value, the context it is encrypted with, and what it reads as when it cannot be
 * decrypted.
 *
 * The path is empty for the whole value, which then has to be a string. Otherwise it is a list of keys joined by dots,
 * across arrays and object properties, where `*` stands for every element: `live.access_token`, `*.secret`.
 *
 * @since 6.14.4
 */
final class Field {
	/**
	 * A value that cannot be decrypted reads as an empty string.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const UNREADABLE_EMPTY = 'empty';

	/**
	 * A value that cannot be decrypted is left out of the element that holds it.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const UNREADABLE_DROP = 'drop';

	/**
	 * The path of the field inside the stored value.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * The context the field is encrypted with, or null for the default.
	 *
	 * @since 6.14.4
	 *
	 * @var string|null
	 */
	private ?string $context;

	/**
	 * What a value that cannot be decrypted reads as, one of the UNREADABLE_ constants.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $unreadable;

	/**
	 * Field constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param string      $path       The path of the field inside the stored value; empty for the whole value.
	 * @param string|null $context    The context to encrypt with. Defaults to the stored name, a dot and the path as
	 *                                declared, so `*` stays `*` and a list keeps decrypting when it is re-indexed.
	 * @param string      $unreadable What a value that cannot be decrypted reads as, one of the UNREADABLE_ constants.
	 *
	 * @throws InvalidArgumentException When the whole value is to be dropped, since nothing holds it.
	 */
	public function __construct( string $path = '', ?string $context = null, string $unreadable = self::UNREADABLE_EMPTY ) {
		if ( '' === $path && self::UNREADABLE_DROP === $unreadable ) {
			throw new InvalidArgumentException( 'A field for the whole value cannot drop it when it does not decrypt.' );
		}

		$this->path       = $path;
		$this->context    = $context;
		$this->unreadable = $unreadable;
	}

	/**
	 * Returns the path of the field inside the stored value.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	public function get_path(): string {
		return $this->path;
	}

	/**
	 * Returns the keys of the path, empty for the whole value.
	 *
	 * @since 6.14.4
	 *
	 * @return string[]
	 */
	public function get_segments(): array {
		return '' === $this->path ? [] : explode( '.', $this->path );
	}

	/**
	 * Returns the context the field is encrypted with in a stored value.
	 *
	 * @since 6.14.4
	 *
	 * @param string $stored_name The name the value is stored under, such as the option name.
	 *
	 * @return string
	 */
	public function get_context( string $stored_name ): string {
		if ( null !== $this->context ) {
			return $this->context;
		}

		return '' === $this->path ? $stored_name : $stored_name . '.' . $this->path;
	}

	/**
	 * Returns whether a value that cannot be decrypted is left out of the element that holds it.
	 *
	 * @since 6.14.4
	 *
	 * @return bool
	 */
	public function drops_unreadable(): bool {
		return self::UNREADABLE_DROP === $this->unreadable;
	}
}
