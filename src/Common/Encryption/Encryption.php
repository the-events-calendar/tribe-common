<?php
/**
 * A stored value encrypted or decrypted with XChaCha20-Poly1305.
 *
 * @since 6.14.3.1
 *
 * @package TEC\Common\Encryption
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption;

use Throwable;

/**
 * A value stored in the database, such as a credential, encrypted or decrypted with XChaCha20-Poly1305.
 *
 * The key comes from the first of these that is set: the TEC_ENCRYPTION_KEY constant, the WP_SECRETS_KEY constant,
 * the site's logged-in key and salt. Changing the source in use makes the values encrypted with it unreadable.
 * Decryption tries every available key, so defining one of the constants later keeps older values readable.
 *
 * Each value is bound to its context, so a value copied to another field does not decrypt.
 *
 * @since 6.14.3.1
 */
final class Encryption {
	/**
	 * Prefix of every encrypted value. The number is the format version.
	 *
	 * @since 6.14.3.1
	 *
	 * @var string
	 */
	private const PREFIX = 'tec_encrypted_v1:';

	/**
	 * Key of the hash that derives the encryption key from its source, so this key differs from any other key
	 * derived from the same source.
	 *
	 * @since 6.14.3.1
	 *
	 * @var string
	 */
	private const KEY_DERIVATION_KEY = 'tec-encryption-key-v1';

	/**
	 * Names of the constants that can hold the key source, in priority order.
	 *
	 * @since 6.14.3.1
	 *
	 * @var string[]
	 */
	private const KEY_CONSTANTS = [
		'TEC_ENCRYPTION_KEY',
		'WP_SECRETS_KEY',
	];

	/**
	 * Value to encrypt, or the encrypted value to decrypt.
	 *
	 * @since 6.14.3.1
	 *
	 * @var string
	 */
	private string $value;

	/**
	 * Name of where the value is stored, such as the name of its field.
	 *
	 * @since 6.14.3.1
	 *
	 * @var string
	 */
	private string $context;

	/**
	 * Encryption constructor.
	 *
	 * @since 6.14.3.1
	 *
	 * @param string $value   Value to encrypt, or the encrypted value to decrypt.
	 * @param string $context Name of where the value is stored. Decrypting needs the context the value was encrypted with.
	 */
	public function __construct( string $value, string $context ) {
		$this->value   = $value;
		$this->context = $context;
	}

	/**
	 * Returns the value encrypted, or null when it cannot be encrypted.
	 *
	 * @since 6.14.3.1
	 *
	 * @return string|null
	 */
	public function encrypt(): ?string {
		$keys = $this->get_keys();

		if ( ! $keys ) {
			return null;
		}

		try {
			$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $this->value, $this->context, $nonce, $keys[0] );
		} catch ( Throwable $exception ) {
			return null;
		}

		return self::PREFIX . base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores the binary ciphertext as text.
	}

	/**
	 * Returns the value decrypted, or null when it is not encrypted, was changed, or was encrypted with a key or
	 * context that is not available.
	 *
	 * @since 6.14.3.1
	 *
	 * @return string|null
	 */
	public function decrypt(): ?string {
		return $this->decrypt_with( $this->get_keys() );
	}

	/**
	 * Returns whether the value is encrypted and decrypts with the key from the first available source, so
	 * encrypting it again would give a value that needs the same key.
	 *
	 * @since 6.14.4
	 *
	 * @return bool
	 */
	public function is_current(): bool {
		$keys = $this->get_keys();

		return $keys && null !== $this->decrypt_with( [ $keys[0] ] );
	}

	/**
	 * Returns the value decrypted with the first of the keys that decrypts it, or null.
	 *
	 * @since 6.14.4
	 *
	 * @param string[] $keys The keys to try, in order.
	 *
	 * @return string|null
	 */
	private function decrypt_with( array $keys ): ?string {
		if ( ! $this->is_encrypted() ) {
			return null;
		}

		$decoded = base64_decode( substr( $this->value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads the ciphertext stored by encrypt().

		if (
			false === $decoded
			|| strlen( $decoded ) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
		) {
			return null;
		}

		$nonce      = substr( $decoded, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$ciphertext = substr( $decoded, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );

		foreach ( $keys as $key ) {
			try {
				$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, $this->context, $nonce, $key );
			} catch ( Throwable $exception ) {
				continue;
			}

			if ( is_string( $plaintext ) ) {
				return $plaintext;
			}
		}

		return null;
	}

	/**
	 * Returns whether the value has the format encrypt() returns. It does not check that the value can be decrypted.
	 *
	 * @since 6.14.3.1
	 *
	 * @return bool
	 */
	public function is_encrypted(): bool {
		return 0 === strpos( $this->value, self::PREFIX );
	}

	/**
	 * Returns the encryption keys from every available source, in priority order, without duplicates.
	 *
	 * @since 6.14.3.1
	 *
	 * @return string[] Keys of SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES bytes.
	 */
	private function get_keys(): array {
		$sources = [];

		foreach ( self::KEY_CONSTANTS as $constant ) {
			if ( ! defined( $constant ) ) {
				continue;
			}

			$source = constant( $constant );

			if ( is_string( $source ) && '' !== trim( $source ) ) {
				$sources[] = $source;
			}
		}

		$sources[] = wp_salt( 'logged_in' );

		$keys = [];

		foreach ( array_unique( $sources ) as $source ) {
			try {
				$keys[] = sodium_crypto_generichash( $source, self::KEY_DERIVATION_KEY, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
			} catch ( Throwable $exception ) {
				continue;
			}
		}

		return $keys;
	}
}
