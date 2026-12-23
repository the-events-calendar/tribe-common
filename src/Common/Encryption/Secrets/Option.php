<?php
/**
 * An option, by exact name, that holds secrets.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

/**
 * Hooks the reads and writes of one option into the registry.
 *
 * @since 6.14.4
 */
final class Option implements Location {
	use Options_Table;

	/**
	 * The option name.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * The registry the hooks call, set by register().
	 *
	 * @since 6.14.4
	 *
	 * @var Registry|null
	 */
	private ?Registry $registry = null;

	/**
	 * Option constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name The option name.
	 */
	public function __construct( string $name ) {
		$this->name = $name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_key(): string {
		return 'option:' . $this->name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function register( Registry $registry ): void {
		$this->registry = $registry;

		add_filter( 'option_' . $this->name, [ $this, 'decrypt' ] );
		add_filter( 'pre_update_option_' . $this->name, [ $this, 'encrypt' ], 10, 2 );
		add_action( 'add_option_' . $this->name, [ $this, 'convert' ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function unregister(): void {
		remove_filter( 'option_' . $this->name, [ $this, 'decrypt' ] );
		remove_filter( 'pre_update_option_' . $this->name, [ $this, 'encrypt' ] );
		remove_action( 'add_option_' . $this->name, [ $this, 'convert' ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function matches( string $name ): bool {
		return $this->name === $name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_names( bool $autoloaded_only ): array {
		return ! $autoloaded_only || isset( wp_load_alloptions()[ $this->name ] ) ? [ $this->name ] : [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function read( string $name ): ?string {
		return $this->read_option_row( $name );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function replace( string $name, string $stored, string $value ): bool {
		return $this->replace_option_row( $name, $stored, $value );
	}

	/**
	 * Returns the option value with its secrets decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value The option value as stored.
	 *
	 * @return mixed
	 */
	public function decrypt( $value ) {
		return $this->registry ? $this->registry->decrypt( $this, $this->name, $value ) : $value;
	}

	/**
	 * Returns the option value about to be stored with its secrets encrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value     The new option value.
	 * @param mixed $old_value The option value as read.
	 *
	 * @return mixed
	 */
	public function encrypt( $value, $old_value ) {
		return $this->registry ? $this->registry->encrypt( $this, $this->name, $value, $old_value ) : $value;
	}

	/**
	 * Encrypts the secrets of the option just added, since add_option() runs no filter on the value.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function convert(): void {
		if ( $this->registry ) {
			$this->registry->convert( $this, $this->name );
		}
	}
}
