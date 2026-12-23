<?php
/**
 * Asks administrators to enter their license keys again when the stored keys cannot be decrypted.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Licensing\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Common\Licensing\Key_Storage;

use TEC\Common\Encryption\Secrets\Location;
use TEC\Common\Encryption\Secrets\Network_Option;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\StellarWP\AdminNotices\AdminNotices;
use TEC\Common\StellarWP\Uplink\Resources\Collection;
use TEC\Common\StellarWP\Uplink\Resources\Resource;
use Throwable;
use Tribe__PUE__Checker as PUE_Checker;
use WP_Hook;

/**
 * Shows an error notice while the license key of an active product cannot be decrypted, which happens when the security
 * keys of the site changed after it was saved. The product reads the key as missing then, and reports it as such
 * without saying why.
 *
 * A key left by a product that is not active stays silent: the Licenses settings show no field to enter it again. So
 * does a row the product does not read, such as the network row of a product that is not network activated, and a
 * product that still has a key to use, such as its Uplink key or the key it ships with.
 *
 * @since 6.14.4
 */
final class Unreadable_Notice {
	/**
	 * The notice ID.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const ID = 'tec-common-unreadable-license-keys';

	/**
	 * Registers the notice.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function register(): void {
		// `admin_init` can fire more than once in a process: replace the notice rather than collide with it.
		AdminNotices::removeNotice( self::ID );
		AdminNotices::show( self::ID, fn(): string => $this->get_message() )
			->when( fn(): bool => current_user_can( 'manage_options' ) && $this->has_unreadable_key() )
			->ifUserCan( 'manage_options' )
			->asError()
			->notDismissible()
			->withoutAutoParagraph();
	}

	/**
	 * Returns whether an active product has no license key to use because a row it reads cannot be decrypted.
	 *
	 * A PUE product is active when its license checker is registered; an Uplink product when Uplink holds its resource.
	 * Event Tickets Plus is both, and its checker reads its Uplink key first.
	 *
	 * @since 6.14.4
	 *
	 * @return bool
	 */
	private function has_unreadable_key(): bool {
		$resources = tribe()->has( Collection::class ) ? tribe( Collection::class ) : null;

		foreach ( array_unique( array_merge( Controller::PUE_SLUGS, Controller::UPLINK_SLUGS ) ) as $slug ) {
			$checker = in_array( $slug, Controller::PUE_SLUGS, true ) ? $this->get_checker( $slug ) : null;
			$uplink  = $resources && in_array( $slug, Controller::UPLINK_SLUGS, true ) ? $resources->get( $slug ) : null;

			if ( ( ! $checker && ! $uplink ) || '' !== $this->get_effective_key( $checker, $uplink ) ) {
				continue;
			}

			if (
				( $checker && $this->is_key_unreadable( 'pue_install_key_' . str_replace( '-', '_', $slug ), $checker->reads_network_key() ) )
				|| ( $uplink && $this->is_key_unreadable( 'stellarwp_uplink_license_key_' . $slug, $uplink->is_network_activated() ) )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the license key a product uses, read the way the product reads it.
	 *
	 * The PUE checker reads the Uplink key, the network key while the plugin is network activated, the site key, then
	 * the key some plugins ship with. An Uplink product reads its network key, its site key, then its license file.
	 *
	 * @since 6.14.4
	 *
	 * @param PUE_Checker|null $checker  The license checker of the product, if it has one.
	 * @param Resource|null    $uplink   The Uplink resource of the product, if it has one.
	 *
	 * @return string The key, or an empty string when the product has none.
	 */
	private function get_effective_key( ?PUE_Checker $checker, ?Resource $uplink ): string {
		if ( $checker ) {
			return $checker->get_key();
		}

		return $uplink ? (string) $uplink->get_license_key() : '';
	}

	/**
	 * Returns the registered license checker of a PUE product, read from the validation action every checker hooks.
	 *
	 * @since 6.14.4
	 *
	 * @param string $slug The PUE slug.
	 *
	 * @return PUE_Checker|null The checker, or null when the product is not active.
	 */
	private function get_checker( string $slug ): ?PUE_Checker {
		global $wp_filter;

		$hook = $wp_filter[ 'wp_ajax_pue-validate-key_' . $slug ] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			return null;
		}

		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof PUE_Checker ) {
					return $callback['function'][0];
				}
			}
		}

		return null;
	}

	/**
	 * Returns whether a product reads its license key as missing because a row it reads cannot be decrypted.
	 *
	 * PUE and Uplink read the network row first when the product is network activated, then the site row, and move on
	 * when a row reads empty: the key is missing only when every row they read is empty.
	 *
	 * @since 6.14.4
	 *
	 * @param string $name    The option name of the key.
	 * @param bool   $network Whether the product reads the network row.
	 *
	 * @return bool
	 */
	private function is_key_unreadable( string $name, bool $network ): bool {
		$rows = [ [ new Option( $name ), (string) get_option( $name, '' ) ] ];

		if ( $network ) {
			array_unshift( $rows, [ new Network_Option( $name ), (string) get_network_option( null, $name, '' ) ] );
		}

		$unreadable = false;

		foreach ( $rows as [ $location, $value ] ) {
			if ( '' !== $value ) {
				return false;
			}

			$unreadable = $unreadable || $this->is_stored( $location, $name );
		}

		return $unreadable;
	}

	/**
	 * Returns whether a row holds a value, which is how a row that reads empty but cannot be decrypted looks.
	 *
	 * A failed read of the row counts as no value, so a database error shows no notice.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location of the row.
	 * @param string   $name     The option name.
	 *
	 * @return bool
	 */
	private function is_stored( Location $location, string $name ): bool {
		try {
			$stored = $location->read( $name );
		} catch ( Throwable $exception ) {
			return false;
		}

		return null !== $stored && '' !== $stored;
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	private function get_message(): string {
		$url = tribe( 'settings' )->get_url( [ 'tab' => 'licenses' ] );

		return '<p>' . esc_html__( 'Some saved license keys cannot be read, so their plugins treat them as missing. This happens when the security keys in wp-config.php change after the license keys were saved.', 'tribe-common' ) . '</p><p>' . sprintf(
			// Translators: %1$s is the opening link tag to the Licenses settings, %2$s is the closing link tag.
			esc_html__( 'To fix it, open the %1$sLicenses settings%2$s and enter the license keys again.', 'tribe-common' ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		) . '</p>';
	}
}
