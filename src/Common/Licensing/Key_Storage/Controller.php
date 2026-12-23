<?php
/**
 * Declares where the TEC license keys and the Seating service token are stored.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Licensing\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Common\Licensing\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Location;
use TEC\Common\Encryption\Secrets\Network_Option;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Common\Libraries\Provider as Libraries_Provider;
use TEC\Common\StellarWP\AdminNotices\AdminNotices;
use TEC\Common\StellarWP\Uplink\Auth\Token\Contracts\Token_Manager;

/**
 * Keeps the license keys of the products that cannot run without common, and the token of the Seating service,
 * encrypted at rest.
 *
 * Each location is declared by its exact name, as an option and as a network option, and as shared: the readers of
 * these options live in common itself, so they are stored encrypted only while every installed copy of common can
 * read them. Options that other products read (Harbor's unified key, the Uplink keys of other products, the PUE keys of
 * products that run without common, the `-override` flags) are not declared. A new PUE product stays plain until its
 * slug is added here.
 *
 * A key that cannot be decrypted reads as missing, so an error notice asks administrators to enter it again.
 *
 * @since 6.14.4
 */
final class Controller extends Controller_Contract {
	/**
	 * The PUE slugs of the products that cannot run without common.
	 *
	 * @since 6.14.4
	 *
	 * @var string[]
	 */
	public const PUE_SLUGS = [
		'event-aggregator',
		'events-calendar-pro',
		'event-tickets-plus',
		'events-community',
		'events-community-tickets',
		'tribe-eventbrite',
		'tribe-filterbar',
		'promoter',
	];

	/**
	 * The slugs of the Uplink products TEC registers.
	 *
	 * @since 6.14.4
	 *
	 * @var string[]
	 */
	public const UPLINK_SLUGS = [
		'tec-seating',
		'event-tickets-plus',
	];

	/**
	 * Registers the controller.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$registry = $this->container->get( Registry::class );

		foreach ( $this->get_declarations() as [ $location, $fields ] ) {
			$registry->add_shared( $location, ...$fields );
		}

		$this->container->singleton( Unreadable_Notice::class );
		add_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		$registry = $this->container->get( Registry::class );

		foreach ( $this->get_declarations() as [ $location, $fields ] ) {
			$registry->remove( $location, ...$fields );
		}

		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
		AdminNotices::removeNotice( Unreadable_Notice::ID );
	}

	/**
	 * Returns what is declared: each option as an option and as a network option, with the fields that hold secrets.
	 *
	 * On a single site WordPress routes the network option functions to the option functions, and Uplink calls them
	 * there, so both locations are needed. The token option holds an array with a token per product slug, or the one
	 * string an older Uplink stored: the whole value and every element are declared, and each applies to its own shape.
	 *
	 * @since 6.14.4
	 *
	 * @return array<int,array{0:Location,1:Field[]}>
	 */
	private function get_declarations(): array {
		$names = [];

		foreach ( self::PUE_SLUGS as $slug ) {
			$names[ 'pue_install_key_' . str_replace( '-', '_', $slug ) ] = [ new Field() ];
		}

		foreach ( self::UPLINK_SLUGS as $slug ) {
			$names[ 'stellarwp_uplink_license_key_' . $slug ] = [ new Field() ];
		}

		$names[ $this->get_token_option_name() ] = [ new Field( '*' ), new Field() ];

		$declarations = [];

		foreach ( $names as $name => $fields ) {
			$declarations[] = [ new Option( $name ), $fields ];
			$declarations[] = [ new Network_Option( $name ), $fields ];
		}

		return $declarations;
	}

	/**
	 * Returns the name of the option Uplink stores the tokens in, built as Uplink builds it from the hook prefix.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	private function get_token_option_name(): string {
		return $this->container->get( Libraries_Provider::class )->get_hook_prefix() . '_' . Token_Manager::TOKEN_SUFFIX;
	}
}
