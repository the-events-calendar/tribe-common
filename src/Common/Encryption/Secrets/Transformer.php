<?php
/**
 * Encrypts and decrypts the secrets inside a stored value.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use stdClass;
use TEC\Common\Encryption\Encryption;
use Throwable;

/**
 * Applies the encryption to the elements a field points at, inside arrays and objects. Objects are cloned before they
 * change, so the value a caller passed is left as it is.
 *
 * A path that is missing, or that runs into a value of another type, leaves the value untouched. Only strings are
 * encrypted. Every call to the encryption is guarded: a value whose decryption throws reads as unreadable, and one
 * whose encryption throws is stored as it came, unless it is the value already stored, whose ciphertext is kept.
 *
 * @since 6.14.4
 */
final class Transformer {
	/**
	 * Stands for an element to leave out of the element that holds it.
	 *
	 * @since 6.14.4
	 *
	 * @var stdClass
	 */
	private stdClass $drop;

	/**
	 * Transformer constructor.
	 *
	 * @since 6.14.4
	 */
	public function __construct() {
		$this->drop = new stdClass();
	}

	/**
	 * Returns the value with the field decrypted. A value that cannot be decrypted reads as an empty string, or is left
	 * out when the field drops it.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $value       The value as stored.
	 * @param string $stored_name The name the value is stored under.
	 * @param Field  $field       The field.
	 *
	 * @return mixed
	 */
	public function decrypt( $value, string $stored_name, Field $field ) {
		$context = $field->get_context( $stored_name );

		return $this->map(
			$value,
			$field->get_segments(),
			function ( $element ) use ( $context, $field ) {
				if ( ! is_string( $element ) ) {
					return $element;
				}

				$plain = $this->decrypt_string( $element, $context );

				if ( null !== $plain ) {
					return $plain;
				}

				return $field->drops_unreadable() ? $this->drop : '';
			}
		);
	}

	/**
	 * Returns a value about to be stored with the field encrypted, or decrypted when it is to be stored plain.
	 *
	 * An element that is unchanged keeps the ciphertext stored for it while that ciphertext is current. An empty string
	 * keeps a stored ciphertext that cannot be decrypted, so a form that shows it empty does not erase it; any other
	 * value replaces it. For a field that drops unreadable elements, the stored ones are added back unless the value
	 * has an element with the same key.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $value       The value about to be stored.
	 * @param mixed  $stored      The value stored now, unserialized, or null.
	 * @param string $stored_name The name the value is stored under.
	 * @param Field  $field       The field.
	 * @param bool   $plain       Whether to store the field decrypted.
	 *
	 * @return mixed
	 */
	public function encrypt( $value, $stored, string $stored_name, Field $field, bool $plain ) {
		$context  = $field->get_context( $stored_name );
		$segments = $field->get_segments();
		$value    = $this->map(
			$value,
			$segments,
			fn( $element, array $keys ) => $this->encrypt_element( $element, $this->get( $stored, $keys ), $context, $plain )
		);

		if ( ! $field->drops_unreadable() || ! $segments ) {
			return $value;
		}

		$last = array_pop( $segments );

		return $this->map(
			$value,
			$segments,
			function ( $holder, array $keys ) use ( $stored, $last, $context ) {
				if ( ! is_array( $holder ) && ! is_object( $holder ) ) {
					return $holder;
				}

				$present = $this->get_children( $holder, '*' );
				$holder  = is_object( $holder ) ? clone $holder : $holder;

				foreach ( $this->get_children( $this->get( $stored, $keys ), $last ) as $key => $element ) {
					if ( ! array_key_exists( $key, $present ) && is_string( $element ) && $this->is_unreadable_string( $element, $context ) ) {
						$holder = $this->set( $holder, $key, $element );
					}
				}

				return $holder;
			}
		);
	}

	/**
	 * Returns a stored value with the field converted: plain elements encrypted, elements encrypted with a key source
	 * that is no longer the first one encrypted again, or every element decrypted when it is to be stored plain.
	 * Elements that cannot be decrypted are kept as they are.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $stored      The value as stored.
	 * @param string $stored_name The name the value is stored under.
	 * @param Field  $field       The field.
	 * @param bool   $plain       Whether to store the field decrypted.
	 *
	 * @return mixed
	 */
	public function convert( $stored, string $stored_name, Field $field, bool $plain ) {
		$context = $field->get_context( $stored_name );

		return $this->map(
			$stored,
			$field->get_segments(),
			function ( $element ) use ( $context, $plain ) {
				if ( ! is_string( $element ) ) {
					return $element;
				}

				return $this->encrypt_element( $this->decrypt_string( $element, $context ) ?? '', $element, $context, $plain );
			}
		);
	}

	/**
	 * Returns whether an element the field points at is encrypted but cannot be decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $stored      The value as stored.
	 * @param string $stored_name The name the value is stored under.
	 * @param Field  $field       The field.
	 *
	 * @return bool
	 */
	public function is_unreadable( $stored, string $stored_name, Field $field ): bool {
		$context    = $field->get_context( $stored_name );
		$unreadable = false;

		$this->map(
			$stored,
			$field->get_segments(),
			function ( $element ) use ( $context, &$unreadable ) {
				$unreadable = $unreadable || ( is_string( $element ) && $this->is_unreadable_string( $element, $context ) );

				return $element;
			}
		);

		return $unreadable;
	}

	/**
	 * Returns an element about to be stored, encrypted or decrypted as it should be stored.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $element The element about to be stored.
	 * @param mixed  $stored  The element stored now at the same place, or null.
	 * @param string $context The context of the field.
	 * @param bool   $plain   Whether to store the element decrypted.
	 *
	 * @return mixed
	 */
	private function encrypt_element( $element, $stored, string $context, bool $plain ) {
		if ( ! is_string( $element ) ) {
			return $element;
		}

		if ( '' === $element ) {
			return is_string( $stored ) && $this->is_unreadable_string( $stored, $context ) ? $stored : $element;
		}

		$keeps_stored = false;

		try {
			$encryption = new Encryption( $element, $context );

			if ( $encryption->is_encrypted() ) {
				return $plain ? ( $encryption->decrypt() ?? $element ) : $element;
			}

			if ( $plain ) {
				return $element;
			}

			$stored_encryption = new Encryption( is_string( $stored ) ? $stored : '', $context );
			$keeps_stored      = $stored_encryption->decrypt() === $element;

			if ( $keeps_stored && $stored_encryption->is_current() ) {
				return $stored;
			}

			$encrypted = $encryption->encrypt();

			if ( null !== $encrypted ) {
				return $encrypted;
			}

			$this->log_encryption_failure( $context, 'The encryption returned no value.' );
		} catch ( Throwable $exception ) {
			$this->log_encryption_failure( $context, $exception->getMessage() );
		}

		// An element that is the stored one keeps its ciphertext, so a failed encryption never writes it plain.
		return $keeps_stored ? $stored : $element;
	}

	/**
	 * Logs a secret that could not be encrypted, without its value.
	 *
	 * @since 6.14.4
	 *
	 * @param string $context The context of the field.
	 * @param string $error   Why the encryption failed.
	 *
	 * @return void
	 */
	private function log_encryption_failure( string $context, string $error ): void {
		do_action(
			'tribe_log',
			'error',
			'A secret could not be encrypted.',
			[
				'source'  => __CLASS__,
				'context' => $context,
				'error'   => $error,
			]
		);
	}

	/**
	 * Returns a string decrypted, as it is when it is not encrypted, or null when it cannot be decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param string $value   The string.
	 * @param string $context The context of the field.
	 *
	 * @return string|null
	 */
	private function decrypt_string( string $value, string $context ): ?string {
		try {
			$encryption = new Encryption( $value, $context );

			return $encryption->is_encrypted() ? $encryption->decrypt() : $value;
		} catch ( Throwable $exception ) {
			return null;
		}
	}

	/**
	 * Returns whether a string is encrypted but cannot be decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param string $value   The string.
	 * @param string $context The context of the field.
	 *
	 * @return bool
	 */
	private function is_unreadable_string( string $value, string $context ): bool {
		return ( new Encryption( $value, $context ) )->is_encrypted() && null === $this->decrypt_string( $value, $context );
	}

	/**
	 * Returns a value with the callback applied to each element the path points at.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed             $value    The value.
	 * @param string[]          $segments The keys of the path left to follow.
	 * @param callable          $callback Called with the element and the keys that lead to it; returns the new
	 *                                    element, or $this->drop to leave it out.
	 * @param array<string|int> $keys     The keys followed so far.
	 *
	 * @return mixed
	 */
	private function map( $value, array $segments, callable $callback, array $keys = [] ) {
		if ( ! $segments ) {
			return $callback( $value, $keys );
		}

		$segment  = array_shift( $segments );
		$children = $this->get_children( $value, $segment );

		if ( is_object( $value ) && $children ) {
			$value = clone $value;
		}

		foreach ( $children as $key => $child ) {
			$value = $this->set( $value, $key, $this->map( $child, $segments, $callback, array_merge( $keys, [ $key ] ) ) );
		}

		return $value;
	}

	/**
	 * Returns the elements of an array or the properties of an object a key points at: every one for `*`.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $value   The array or object.
	 * @param string $segment The key, or `*`.
	 *
	 * @return array<string|int, mixed>
	 */
	private function get_children( $value, string $segment ): array {
		if ( is_object( $value ) ) {
			$children = get_object_vars( $value );
		} elseif ( is_array( $value ) ) {
			$children = $value;
		} else {
			return [];
		}

		if ( '*' === $segment ) {
			return $children;
		}

		return array_key_exists( $segment, $children ) ? [ $segment => $children[ $segment ] ] : [];
	}

	/**
	 * Returns the element the keys lead to, or null.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed             $value The array or object.
	 * @param array<string|int> $keys  The keys.
	 *
	 * @return mixed
	 */
	private function get( $value, array $keys ) {
		foreach ( $keys as $key ) {
			$children = $this->get_children( $value, (string) $key );

			if ( ! array_key_exists( $key, $children ) ) {
				return null;
			}

			$value = $children[ $key ];
		}

		return $value;
	}

	/**
	 * Returns an array or object with an element set, or left out when the element is $this->drop.
	 *
	 * @since 6.14.4
	 *
	 * @param array<string|int, mixed>|object $value   The array or object.
	 * @param string|int                      $key     The key.
	 * @param mixed                           $element The element.
	 *
	 * @return array<string|int, mixed>|object
	 */
	private function set( $value, $key, $element ) {
		if ( is_object( $value ) ) {
			if ( $this->drop === $element ) {
				unset( $value->{$key} );
			} else {
				$value->{$key} = $element;
			}

			return $value;
		}

		if ( $this->drop === $element ) {
			unset( $value[ $key ] );
		} else {
			$value[ $key ] = $element;
		}

		return $value;
	}
}
