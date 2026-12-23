<?php
/**
 * Keeps the declared secrets encrypted at rest.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Encryption;
use Throwable;

/**
 * Binds the registry, and converts stored secrets: plain ones are encrypted, ones encrypted with a key source that is
 * no longer the first one are encrypted again, and while TEC_DISABLE_ENCRYPTION is true encrypted ones are stored
 * decrypted.
 *
 * The conversion never runs on front-end requests. An administrator's admin request converts the autoloaded options,
 * which it reads without a query, and scans every other location once per set of declarations, kill switch state and
 * key source. A daily cron event, scheduled from admin and cron requests only, converts every location.
 *
 * @since 6.14.4
 */
final class Controller extends Controller_Contract {
	/**
	 * The cron action that converts every location.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const CONVERSION_ACTION = 'tec_common_encrypt_stored_secrets';

	/**
	 * Name of the option that marks the last scan an admin request ran.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private const SCAN_OPTION = 'tec_common_secrets_scan';

	/**
	 * Registers the controller.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Transformer::class );
		$this->container->singleton( Registry::class );

		add_filter( 'tribe_get_single_option', [ $this->container->get( Registry::class ), 'decrypt_tribe_option' ], 10, 3 );
		add_action( 'admin_init', [ $this, 'convert_on_admin_request' ] );
		add_action( 'init', [ $this, 'schedule_on_cron_request' ] );
		add_action( self::CONVERSION_ACTION, [ $this, 'convert_stored_values' ] );
		add_action( 'activated_plugin', [ $this, 'check_bundled_commons' ] );
		add_action( 'deactivated_plugin', [ $this, 'check_bundled_commons' ] );
		add_action( 'deleted_plugin', [ $this, 'check_bundled_commons' ] );
		add_action( 'upgrader_process_complete', [ $this, 'check_bundled_commons' ] );
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		remove_filter( 'tribe_get_single_option', [ $this->container->get( Registry::class ), 'decrypt_tribe_option' ] );
		remove_action( 'admin_init', [ $this, 'convert_on_admin_request' ] );
		remove_action( 'init', [ $this, 'schedule_on_cron_request' ] );
		remove_action( self::CONVERSION_ACTION, [ $this, 'convert_stored_values' ] );
		remove_action( 'activated_plugin', [ $this, 'check_bundled_commons' ] );
		remove_action( 'deactivated_plugin', [ $this, 'check_bundled_commons' ] );
		remove_action( 'deleted_plugin', [ $this, 'check_bundled_commons' ] );
		remove_action( 'upgrader_process_complete', [ $this, 'check_bundled_commons' ] );
	}

	/**
	 * Converts the stored secrets on an administrator's admin request. AJAX requests, and admin-ajax.php and
	 * admin-post.php requests of logged-out visitors, which also run admin_init, convert nothing. Whether every
	 * bundled common has the registry is checked here only until it is known; plugin changes and the cron update it.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function convert_on_admin_request(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->schedule_conversion();

		if ( false === get_network_option( null, Registry::SHARED_READY_OPTION ) ) {
			$this->check_bundled_commons();
		}

		$this->convert( true );

		try {
			$marker = get_option( self::SCAN_OPTION );
			$hash   = $this->get_scan_hash();

			if (
				is_array( $marker )
				&& $hash === ( $marker['hash'] ?? null )
				&& is_string( $marker['probe'] ?? null )
				&& ( new Encryption( $marker['probe'], self::SCAN_OPTION ) )->is_current()
			) {
				return;
			}

			$this->convert( false );

			// A ciphertext of the hash: it stops being current when the first key source changes, which needs a new scan.
			update_option(
				self::SCAN_OPTION,
				[
					'hash'  => $hash,
					'probe' => ( new Encryption( $hash, self::SCAN_OPTION ) )->encrypt(),
				],
				false
			);
		} catch ( Throwable $exception ) {
			return;
		}
	}

	/**
	 * Converts the stored secrets of every location.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function convert_stored_values(): void {
		$this->schedule_conversion();
		$this->check_bundled_commons();
		$this->convert( false );
	}

	/**
	 * Schedules the daily conversion on a cron request, so a site no administrator visits converts too.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function schedule_on_cron_request(): void {
		if ( wp_doing_cron() ) {
			$this->schedule_conversion();
		}
	}

	/**
	 * Schedules the daily conversion when it is not scheduled.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	private function schedule_conversion(): void {
		if ( ! wp_next_scheduled( self::CONVERSION_ACTION ) ) {
			wp_schedule_event( time(), 'daily', self::CONVERSION_ACTION );
		}
	}

	/**
	 * Stores whether every installed plugin that bundles common carries a copy with the registry, and every file named
	 * with Registry::add_reader_file() is still installed, which shared declarations need before they are stored
	 * encrypted. It runs only while a shared field is declared. When the result turns from yes to no, every shared
	 * value is stored plain at once, on every site of the network, before an older copy, or a rolled back reader, can
	 * load.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function check_bundled_commons(): void {
		$registry = $this->container->get( Registry::class );

		if ( ! $registry->has_shared() ) {
			return;
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$was_ready = 'yes' === get_network_option( null, Registry::SHARED_READY_OPTION );
		$ready     = true;

		foreach ( array_keys( get_plugins() ) as $plugin_file ) {
			$common = WP_PLUGIN_DIR . '/' . dirname( $plugin_file ) . '/common/src';

			if ( '.' !== dirname( $plugin_file ) && file_exists( $common . '/Tribe/Main.php' ) && ! file_exists( $common . '/Common/Encryption/Secrets/Registry.php' ) ) {
				$ready = false;
				break;
			}
		}

		foreach ( $ready ? $registry->get_reader_files() : [] as $file ) {
			clearstatcache( true, $file );

			if ( ! file_exists( $file ) ) {
				$ready = false;
				break;
			}
		}

		update_network_option( null, Registry::SHARED_READY_OPTION, $ready ? 'yes' : 'no' );

		// An older copy of common, or a reader without its file, may load next, so the shared values are stored plain now.
		if ( $was_ready && ! $ready ) {
			try {
				$this->convert( false );
				$this->convert_other_sites();
			} catch ( Throwable $exception ) {
				return;
			}
		}
	}

	/**
	 * Converts the stored secrets of every other site of the network, as the readiness of the network turned to no.
	 * The network options were converted with the current site, so they are not converted again. The declarations
	 * known in this request are the scope: a plugin active only on another site declares nothing here, and that site's
	 * own requests convert its values once a copy of common with the registry loads there.
	 *
	 * It is skipped on a large network, where a loop over every site could outlast the request; those sites convert on
	 * their next admin request, or in the daily cron. When the turn came from a missing reader file, the release that
	 * replaced the reader declares nothing, so those sites keep their values as stored.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	private function convert_other_sites(): void {
		if ( ! is_multisite() || wp_is_large_network( 'sites' ) ) {
			return;
		}

		$site_ids = get_sites(
			[
				'fields'       => 'ids',
				'number'       => 0, // No limit.
				'network_id'   => get_current_network_id(),
				'site__not_in' => [ get_current_blog_id() ],
			]
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );

			try {
				$this->convert( false, false );
			} catch ( Throwable $exception ) {
				continue;
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Converts the stored secrets of every location. A location that fails is left for the next run.
	 *
	 * @since 6.14.4
	 *
	 * @param bool $autoloaded_only Whether to convert only the values WordPress loads on every request.
	 * @param bool $network_options Whether to convert the network options.
	 *
	 * @return void
	 */
	private function convert( bool $autoloaded_only, bool $network_options = true ): void {
		$registry = $this->container->get( Registry::class );

		foreach ( $registry->get_locations() as $location ) {
			if ( ! $network_options && $location instanceof Network_Option ) {
				continue;
			}

			try {
				foreach ( $location->get_names( $autoloaded_only ) as $name ) {
					$registry->convert( $location, $name );
				}
			} catch ( Throwable $exception ) {
				continue;
			}
		}
	}

	/**
	 * Returns a hash of what decides how the stored secrets are stored: the declared names and paths, the kill switch
	 * and whether shared declarations can be encrypted.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	private function get_scan_hash(): string {
		$registry     = $this->container->get( Registry::class );
		$declarations = [];

		foreach ( $registry->get_locations() as $location ) {
			$declarations[ $location->get_key() ] = array_map( static fn( Field $field ): string => $field->get_path(), $registry->get_fields( $location ) );
		}

		ksort( $declarations );

		return md5(
			(string) wp_json_encode(
				[
					$declarations,
					$registry->is_encryption_disabled(),
					get_network_option( null, Registry::SHARED_READY_OPTION ),
				]
			)
		);
	}
}
