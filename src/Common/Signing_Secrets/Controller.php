<?php
/**
 * Keeps the secrets the site signs with encrypted at rest.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Signing_Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Signing_Secrets;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;

/**
 * Declares the signing secrets of the Zapier and Power Automate integrations and the Promoter key to the secret
 * registry, and tells administrators when one of them in use cannot be read.
 *
 * They are declared as shared: every copy of common reads them, so they are stored encrypted only while every
 * installed plugin that bundles common carries the registry.
 *
 * @since 6.14.4
 */
final class Controller extends Controller_Contract {
	/**
	 * The option that holds the signing secret of the Zapier integration.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const ZAPIER_SECRET = 'tec_automator_zapier_secret_key';

	/**
	 * The option that holds the signing secret of the Power Automate integration.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const POWER_AUTOMATE_SECRET = 'tec_automator_power_automate_secret_key';

	/**
	 * The option that holds the key the site signs its calls to Promoter with.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const PROMOTER_SECRET = 'tribe_promoter_auth_key';

	/**
	 * Registers the controller.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Unreadable_Notice::class );

		foreach ( $this->get_options() as $option ) {
			$this->container->get( Registry::class )->add_shared( new Option( $option ), new Field() );
		}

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
		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );

		foreach ( $this->get_options() as $option ) {
			$this->container->get( Registry::class )->remove( new Option( $option ), new Field() );
		}
	}

	/**
	 * Returns the options that hold the secrets.
	 *
	 * @since 6.14.4
	 *
	 * @return string[]
	 */
	private function get_options(): array {
		return [ self::ZAPIER_SECRET, self::POWER_AUTOMATE_SECRET, self::PROMOTER_SECRET ];
	}
}
