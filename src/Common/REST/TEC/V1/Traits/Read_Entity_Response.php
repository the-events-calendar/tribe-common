<?php
/**
 * Trait to handle the response for read entity requests.
 *
 * @since 6.9.0
 *
 * @package TEC\Common\REST\TEC\V1\Traits
 */

declare( strict_types=1 );

namespace TEC\Common\REST\TEC\V1\Traits;

use TEC\Common\Contracts\Repository_Interface;
use WP_Post;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Trait to handle the response for read entity requests.
 *
 * @since 6.9.0
 *
 * @package TEC\Common\REST\TEC\V1\Traits
 */
trait Read_Entity_Response {
	/**
	 * Reads an existing entity.
	 *
	 * @since 6.9.0
	 * @since 6.13.3 Scoped the password-required bypass to this entity's own ID, so a linked
	 *            post with a different password is no longer disclosed.
	 * @since 6.14.3 Runs the post checks on the ID `get_entity_post_id()` returns, and reads the entity with the ORM
	 *            `get_entity_read_orm()` returns.
	 *
	 * @param array $params The sanitized parameters to use for the request.
	 *
	 * @return WP_REST_Response The response object.
	 */
	public function read( array $params = [] ): WP_REST_Response {
		$id = $params['id'] ?? null;

		if ( ! $id ) {
			return new WP_REST_Response(
				[
					'error' => __( 'The entity could not be read.', 'tribe-common' ),
				],
				404
			);
		}

		$post_id = $this->get_entity_post_id( absint( $id ) );

		if ( get_post_type( $post_id ) !== $this->get_post_type() ) {
			return new WP_REST_Response(
				[
					'error' => __( 'The entity could not be read.', 'tribe-common' ),
				],
				404
			);
		}

		$rest_controller = new WP_REST_Posts_Controller( $this->get_post_type() );

		$bypass = null;

		$request = $this->get_request();

		if ( post_password_required( $post_id ) && $rest_controller->can_access_password_content( get_post( $post_id ), $request ) ) {
			/*
			 * Re-check per post rather than bypassing globally: `get_formatted_entity()` below
			 * may serialize linked posts (e.g. an Event's Organizer or Venue) that carry their
			 * own, possibly different, password - access to those still has to be earned on
			 * their own terms, not inherited from the primary entity's.
			 */
			$bypass = static function ( $required, $post ) use ( $rest_controller, $request ) {
				if ( ! $required || ! $post instanceof WP_Post ) {
					return $required;
				}

				return $rest_controller->can_access_password_content( $post, $request ) ? false : $required;
			};
			add_filter( 'post_password_required', $bypass, 10, 2 );
		}

		try {
			$entity = $this->get_entity_read_orm()->by_args(
				[
					'id'     => $id,
					'status' => 'any',
				]
			)->first();

			if ( ! $entity ) {
				return new WP_REST_Response(
					[
						'error' => __( 'The entity could not be read.', 'tribe-common' ),
					],
					404
				);
			}

			return new WP_REST_Response( $this->get_formatted_entity( $entity ), 200 );
		} finally {
			if ( $bypass ) {
				remove_filter( 'post_password_required', $bypass, 10 );
			}
		}
	}

	/**
	 * Returns the ID of the post that holds the entity's status, password and permissions.
	 *
	 * The requested ID by default; an endpoint whose IDs can point at something other than a post
	 * (an Event Occurrence) maps them here. Private on purpose: override it in the class that uses
	 * this trait directly; an override in a subclass, or in a class that inherits the trait, is ignored.
	 *
	 * @since 6.14.3
	 *
	 * @param int $id The requested entity ID.
	 *
	 * @return int The post ID.
	 */
	private function get_entity_post_id( int $id ): int {
		return $id;
	}

	/**
	 * Returns the ORM the entity is read with.
	 *
	 * The endpoint's ORM by default. Private on purpose: an endpoint that reads on other terms than it
	 * writes replaces it in the class that uses this trait directly; a replacement in a subclass, or in
	 * a class that inherits the trait, is ignored.
	 *
	 * @since 6.14.3
	 *
	 * @return Repository_Interface The ORM to read the entity with.
	 */
	private function get_entity_read_orm(): Repository_Interface {
		return $this->get_orm();
	}

	/**
	 * Returns the ORM for the endpoint.
	 *
	 * @since 6.10.0
	 *
	 * @return Repository_Interface
	 */
	abstract public function get_orm(): Repository_Interface;

	/**
	 * Formats a model into a model entity.
	 *
	 * @since 6.10.0
	 *
	 * @param WP_Post $post The post to format.
	 *
	 * @return array
	 */
	abstract public function get_formatted_entity( WP_Post $post ): array;

	/**
	 * Returns the post type for the endpoint.
	 *
	 * @since 6.10.0
	 *
	 * @return string
	 */
	abstract public function get_post_type(): string;

	/**
	 * Returns the request.
	 *
	 * @since 6.10.0
	 *
	 * @return WP_REST_Request
	 */
	abstract public function get_request(): WP_REST_Request;
}
