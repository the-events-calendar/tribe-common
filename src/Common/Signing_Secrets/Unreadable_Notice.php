<?php
/**
 * Tells administrators when a signing secret in use cannot be read.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Signing_Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Signing_Secrets;

use TEC\Common\Encryption\Secrets\Registry;
use TEC\Common\StellarWP\AdminNotices\AdminNotices;

/**
 * Shows an error notice while the signing secret of an integration that has connections cannot be decrypted, or the
 * Promoter key of a site with a Promoter license cannot.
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
	private const ID = 'tec-common-signing-secrets-unreadable';

	/**
	 * The secret registry.
	 *
	 * @since 6.14.4
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Unreadable_Notice constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param Registry $registry The secret registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Registers the notice.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	public function register(): void {
		// admin_init can run more than once in a request, and a notice ID can be registered only once.
		AdminNotices::removeNotice( self::ID );
		AdminNotices::show( self::ID, fn(): string => $this->get_message() )
			->when( fn(): bool => [] !== $this->get_affected() )
			->ifUserCan( 'manage_options' )
			->asError()
			->notDismissible()
			->withoutAutoParagraph();
	}

	/**
	 * Returns what to do for each integration that is in use and cannot read its secret.
	 *
	 * @since 6.14.4
	 *
	 * @return string[] The advice, escaped.
	 */
	private function get_affected(): array {
		$affected = [];

		foreach ( [
			'Zapier'         => [ Controller::ZAPIER_SECRET, 'tec_zapier_api_keys' ],
			'Power Automate' => [ Controller::POWER_AUTOMATE_SECRET, 'tec_power_automate_connections' ],
		] as $name => [ $secret, $connections ] ) {
			if ( ! empty( get_option( $connections ) ) && $this->registry->is_unreadable( $secret, '' ) ) {
				$affected[] = sprintf(
					// Translators: %1$s is the name of an integration, Zapier or Power Automate.
					esc_html__( '%1$s: Event Automator cannot read the saved secret. Restore the previous security keys, or create every %1$s connection again in the Integrations settings. Saving one new connection replaces the secret, so each connection made before it has to be created again.', 'tribe-common' ),
					esc_html( $name )
				);
			}
		}

		if ( tribe( 'promoter.pue' )->has_license_key() && $this->registry->is_unreadable( Controller::PROMOTER_SECRET, '' ) ) {
			$affected[] = esc_html__( 'Promoter: Promoter cannot reach this site. Restore the previous security keys, or connect the site to Promoter again.', 'tribe-common' );
		}

		return $affected;
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 6.14.4
	 *
	 * @return string
	 */
	private function get_message(): string {
		return '<p>' . esc_html__( 'The security keys in wp-config.php changed after these connections were set up, so their saved secrets cannot be read and the connections are paused.', 'tribe-common' ) . '</p><ul class="ul-disc"><li>' . implode( '</li><li>', $this->get_affected() ) . '</li></ul>';
	}
}
