<?php
/**
 * A network option, by exact name or by prefix, that holds secrets.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use TEC\Common\StellarWP\DB\DB;

/**
 * Hooks the reads and writes of network options into the registry.
 *
 * On multisite network options are stored in the network table; on a single site WordPress stores them in the options
 * table, where an option declared with the same name uses the same context.
 *
 * For a prefix, the filters of an option are added when the option is first read, from the pre_site_option filter
 * that update_network_option() also runs; an option added before it was read is encrypted after it is added.
 *
 * @since 6.14.4
 */
final class Network_Option implements Location {
	use Options_Table;

	/**
	 * The generic hooks a prefix hooks, and the method each calls for an option with the prefix.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, string>
	 */
	private const PREFIX_HOOKS = [
		'pre_site_option' => 'hook_read',
		'add_site_option' => 'convert',
	];

	/**
	 * The option name, or the prefix of the option names.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Whether the name is a prefix.
	 *
	 * @since 6.14.4
	 *
	 * @var bool
	 */
	private bool $is_prefix;

	/**
	 * The registry the hooks call, set by register().
	 *
	 * @since 6.14.4
	 *
	 * @var Registry|null
	 */
	private ?Registry $registry = null;

	/**
	 * The network whose option a hook is handling, or null outside a hook for the current network.
	 *
	 * @since 6.14.4
	 *
	 * @var int|null
	 */
	private ?int $network_id = null;

	/**
	 * The names of the options whose filters were added, as keys.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, true>
	 */
	private array $hooked_names = [];

	/**
	 * Network_Option constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name      The option name, or the prefix of the option names.
	 * @param bool   $is_prefix Whether the name is a prefix.
	 */
	public function __construct( string $name, bool $is_prefix = false ) {
		$this->name      = $name;
		$this->is_prefix = $is_prefix;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_key(): string {
		return ( $this->is_prefix ? 'network_option_prefix:' : 'network_option:' ) . $this->name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function register( Registry $registry ): void {
		$this->registry = $registry;

		if ( ! $this->is_prefix ) {
			$this->hook_name( $this->name );

			return;
		}

		foreach ( self::PREFIX_HOOKS as $hook => $method ) {
			$registry->get_prefix_hook( $hook )->add( $this->name, [ $this, $method ] );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function unregister(): void {
		if ( $this->registry && $this->is_prefix ) {
			foreach ( array_keys( self::PREFIX_HOOKS ) as $hook ) {
				$this->registry->get_prefix_hook( $hook )->remove( $this->name );
			}
		}

		foreach ( array_keys( $this->hooked_names ) as $name ) {
			remove_filter( 'site_option_' . $name, [ $this, 'decrypt' ] );
			remove_filter( 'pre_update_site_option_' . $name, [ $this, 'encrypt' ] );
			remove_filter( 'pre_add_site_option_' . $name, [ $this, 'encrypt_added' ] );
		}

		$this->hooked_names = [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function matches( string $name ): bool {
		return $this->is_prefix ? 0 === strpos( $name, $this->name ) : $this->name === $name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function get_names( bool $autoloaded_only ): array {
		if ( $autoloaded_only ) {
			return [];
		}

		if ( ! $this->is_prefix ) {
			return [ $this->name ];
		}

		if ( ! is_multisite() ) {
			return $this->find_option_names( $this->name );
		}

		return DB::get_col(
			DB::prepare(
				'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s',
				$this->get_table(),
				get_current_network_id(),
				DB::esc_like( $this->name ) . '%'
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function read( string $name ): ?string {
		if ( ! is_multisite() ) {
			return $this->read_option_row( $name );
		}

		$value = DB::get_var(
			DB::prepare( 'SELECT meta_value FROM %i WHERE site_id = %d AND meta_key = %s LIMIT 1', $this->get_table(), $this->get_network_id(), $name )
		);

		return null === $value ? null : (string) $value;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 6.14.4
	 */
	public function replace( string $name, string $stored, string $value ): bool {
		if ( ! is_multisite() ) {
			return $this->replace_option_row( $name, $stored, $value );
		}

		$network_id = $this->get_network_id();
		$replaced   = DB::query(
			DB::prepare(
				'UPDATE %i SET meta_value = %s WHERE site_id = %d AND meta_key = %s AND BINARY meta_value = %s',
				$this->get_table(),
				$value,
				$network_id,
				$name,
				$stored
			)
		);

		wp_cache_delete( $network_id . ':' . $name, 'site-options' );
		wp_cache_delete( $network_id . ':notoptions', 'site-options' );

		return (bool) $replaced;
	}

	/**
	 * Adds the filters of a network option with the prefix as get_network_option() starts to read it.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $pre  The value to return instead of the option value, passed through.
	 * @param mixed $name The option name.
	 *
	 * @return mixed
	 */
	public function hook_read( $pre, $name ) {
		if ( is_string( $name ) && $this->matches( $name ) ) {
			$this->hook_name( $name );
		}

		return $pre;
	}

	/**
	 * Returns the value of a network option with its secrets decrypted.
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
	 * Returns the value of a network option about to be updated with its secrets encrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value      The new option value.
	 * @param mixed $old_value  The option value as read.
	 * @param mixed $name       The option name.
	 * @param mixed $network_id The network the option is updated for.
	 *
	 * @return mixed
	 */
	public function encrypt( $value, $old_value, $name, $network_id = null ) {
		return $this->for_network( $network_id, fn() => $this->registry ? $this->registry->encrypt( $this, (string) $name, $value, $old_value ) : $value );
	}

	/**
	 * Returns the value of a network option about to be added with its secrets encrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $value      The new option value.
	 * @param mixed $name       The option name.
	 * @param mixed $network_id The network the option is added for.
	 *
	 * @return mixed
	 */
	public function encrypt_added( $value, $name, $network_id = null ) {
		return $this->for_network( $network_id, fn() => $this->registry ? $this->registry->encrypt( $this, (string) $name, $value, null, true ) : $value );
	}

	/**
	 * Encrypts the secrets of a network option with the prefix that was added before its filters were.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed $name       The option name.
	 * @param mixed $value      The option value, unused.
	 * @param mixed $network_id The network the option was added for.
	 *
	 * @return void
	 */
	public function convert( $name, $value = null, $network_id = null ): void {
		if ( $this->registry && is_string( $name ) && $this->matches( $name ) ) {
			$this->for_network(
				$network_id,
				function () use ( $name ): void {
					$this->registry->convert( $this, $name );
				}
			);
		}
	}

	/**
	 * Adds the read and write filters of one network option.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name The option name.
	 *
	 * @return void
	 */
	private function hook_name( string $name ): void {
		// The filter is checked and not remembered, since hooks can be reset while the location stays registered.
		if ( has_filter( 'site_option_' . $name, [ $this, 'decrypt' ] ) ) {
			return;
		}

		add_filter( 'site_option_' . $name, [ $this, 'decrypt' ], 10, 2 );
		add_filter( 'pre_update_site_option_' . $name, [ $this, 'encrypt' ], 10, 4 );
		add_filter( 'pre_add_site_option_' . $name, [ $this, 'encrypt_added' ], 10, 3 );
		$this->hooked_names[ $name ] = true;
	}

	/**
	 * Runs a callback for the network a hook passed, so the stored row read and replaced is that network's.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed    $network_id The network ID the hook passed.
	 * @param callable $callback   The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	private function for_network( $network_id, callable $callback ) {
		$previous         = $this->network_id;
		$this->network_id = is_numeric( $network_id ) ? (int) $network_id : null;

		try {
			return $callback();
		} finally {
			$this->network_id = $previous;
		}
	}

	/**
	 * Returns the network whose option is read and replaced.
	 *
	 * @since 6.14.4
	 *
	 * @return int
	 */
	private function get_network_id(): int {
		return $this->network_id ?? get_current_network_id();
	}

	/**
	 * Returns the name of the network options table.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	private function get_table(): string {
		global $wpdb;

		return $wpdb->sitemeta;
	}
}
