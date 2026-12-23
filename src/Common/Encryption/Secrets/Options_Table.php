<?php
/**
 * Reads and replaces rows of the options table.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use TEC\Common\StellarWP\DB\DB;

/**
 * Reads options as stored and replaces them only when unchanged, for the locations stored in the options table.
 *
 * @since 6.14.4
 */
trait Options_Table {
	/**
	 * Returns an option as stored, serialized, from the autoloaded options or the table, or null when it is not stored.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name The option name.
	 *
	 * @return string|null
	 */
	private function read_option_row( string $name ): ?string {
		$autoloaded = wp_load_alloptions();

		if ( isset( $autoloaded[ $name ] ) ) {
			return (string) $autoloaded[ $name ];
		}

		$value = DB::get_var( DB::prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', DB::prefix( 'options' ), $name ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Replaces an option only if it still holds the value read, and clears the caches that hold it. The autoload value
	 * is kept.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name   The option name.
	 * @param string $stored The serialized value read before.
	 * @param string $value  The serialized value to store.
	 *
	 * @return bool Whether the option was replaced.
	 */
	private function replace_option_row( string $name, string $stored, string $value ): bool {
		$replaced = DB::query(
			DB::prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s',
				DB::prefix( 'options' ),
				$value,
				$name,
				$stored
			)
		);

		// Cleared even when nothing was replaced, since a stale cache is one reason the stored value differs.
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return (bool) $replaced;
	}

	/**
	 * Returns the names of the stored options that start with a prefix.
	 *
	 * @since 6.14.4
	 *
	 * @param string $prefix The prefix.
	 *
	 * @return string[]
	 */
	private function find_option_names( string $prefix ): array {
		return DB::get_col(
			DB::prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', DB::prefix( 'options' ), DB::esc_like( $prefix ) . '%' )
		);
	}
}
