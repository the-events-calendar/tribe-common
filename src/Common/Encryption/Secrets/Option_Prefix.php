<?php
/**
 * The options whose name starts with a prefix, holding secrets.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

/**
 * Hooks the reads and writes of every option whose name starts with a prefix into the registry.
 *
 * WordPress has no read filter for every option, so the read filter of an option is added when the option is first
 * read, from the pre_option filter that runs earlier in the same get_option() call.
 *
 * @since 6.14.4
 */
final class Option_Prefix implements Location {
	use Options_Table;

	/**
	 * The generic hooks, and the method each calls for an option with the prefix.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, string>
	 */
	private const HOOKS = [
		'pre_option'        => 'hook_read',
		'pre_update_option' => 'encrypt',
		'added_option'      => 'convert',
	];

	/**
	 * The prefix of the option names.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * The registry the hooks call, set by register().
	 *
	 * @since 6.14.4
	 *
	 * @var Registry|null
	 */
	private ?Registry $registry = null;

	/**
	 * The names of the options whose read filter was added, as keys.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, true>
	 */
	private array $hooked_names = [];

	/**
	 * Option_Prefix constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param string $prefix The prefix of the option names.
	 */
	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_key(): string {
		return 'option_prefix:' . $this->prefix;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function register( Registry $registry ): void {
		$this->registry = $registry;

		foreach ( self::HOOKS as $hook => $method ) {
			$registry->get_prefix_hook( $hook )->add( $this->prefix, [ $this, $method ] );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function unregister(): void {
		if ( $this->registry ) {
			foreach ( array_keys( self::HOOKS ) as $hook ) {
				$this->registry->get_prefix_hook( $hook )->remove( $this->prefix );
			}
		}

		foreach ( array_keys( $this->hooked_names ) as $name ) {
			remove_filter( 'option_' . $name, [ $this, 'decrypt' ] );
		}

		$this->hooked_names = [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function matches( string $name ): bool {
		return 0 === strpos( $name, $this->prefix );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_names( bool $autoloaded_only ): array {
		return $autoloaded_only ? [] : $this->find_option_names( $this->prefix );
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
	 * Adds the read filter of an option with the prefix as get_option() starts to read it.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $pre  The value to return instead of the option value, passed through.
	 * @param mixed $name The option name.
	 *
	 * @return mixed
	 */
	public function hook_read( $pre, $name ) {
		// The filter is checked and not remembered, since hooks can be reset while the location stays registered.
		if ( is_string( $name ) && $this->matches( $name ) && ! has_filter( 'option_' . $name, [ $this, 'decrypt' ] ) ) {
			add_filter( 'option_' . $name, [ $this, 'decrypt' ], 10, 2 );
			$this->hooked_names[ $name ] = true;
		}

		return $pre;
	}

	/**
	 * Returns the value of an option with the prefix with its secrets decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value The option value as stored.
	 * @param mixed $name  The option name.
	 *
	 * @return mixed
	 */
	public function decrypt( $value, $name ) {
		return $this->registry ? $this->registry->decrypt( $this, (string) $name, $value ) : $value;
	}

	/**
	 * Returns the value about to be stored with its secrets encrypted, when the option has the prefix.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value     The new option value.
	 * @param mixed $name      The option name.
	 * @param mixed $old_value The option value as read.
	 *
	 * @return mixed
	 */
	public function encrypt( $value, $name, $old_value ) {
		if ( ! $this->registry || ! is_string( $name ) || ! $this->matches( $name ) ) {
			return $value;
		}

		return $this->registry->encrypt( $this, $name, $value, $old_value );
	}

	/**
	 * Encrypts the secrets of an option with the prefix just added, since add_option() runs no filter on the value.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $name The option name.
	 *
	 * @return void
	 */
	public function convert( $name ): void {
		if ( $this->registry && is_string( $name ) && $this->matches( $name ) ) {
			$this->registry->convert( $this, $name );
		}
	}
}
