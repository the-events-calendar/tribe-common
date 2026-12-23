<?php
/**
 * Trait to handle the response for read archive requests.
 *
 * @since 6.9.0
 *
 * @package TEC\Common\REST\TEC\V1\Traits
 */

declare( strict_types=1 );

namespace TEC\Common\REST\TEC\V1\Traits;

use TEC\Common\Contracts\Repository_Interface;
use TEC\Common\REST\Password_Protected_Search;
use TEC\Common\StellarWP\Arrays\Arr;
use Tribe__Repository__Interface;
use WP_Post_Type;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Trait to handle the response for read archive requests.
 *
 * @since 6.9.0
 *
 * @package TEC\Common\REST\TEC\V1\Traits
 */
trait Read_Archive_Response {
	/**
	 * Handles the read request for the endpoint.
	 *
	 * @since 6.9.0
	 *
	 * @param array $params The sanitized parameters to use for the request.
	 *
	 * @return WP_REST_Response The response object.
	 */
	public function read( array $params = [] ): WP_REST_Response {
		$page     = absint( $params['page'] ?? 1 );
		$per_page = absint( $params['per_page'] ?? $this->get_default_posts_per_page() );

		$query = $this->build_query( $params );

		$query->page( $page )->per_page( $per_page );

		$data  = $this->format_entity_collection( $query->all() );
		$total = $query->found();

		// Return 404 if no entities found and page > 1.
		if ( empty( $data ) && $page > 1 ) {
			return new WP_REST_Response(
				[
					'code'    => 'tec_rest_organizers_page_not_found',
					'message' => __( 'The requested page was not found.', 'tribe-common' ),
				],
				404
			);
		}

		/**
		 * Filters the data that will be returned for an entities archive request.
		 *
		 * @since 6.9.0
		 *
		 * @param array $data   The retrieved data.
		 * @param array $params The sanitized parameters to use for the request.
		 */
		$data = apply_filters( 'tec_rest_' . $this->get_post_type() . '_archive', $data, $params );

		$total_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
		$current_url = $this->get_current_rest_url();

		$response = new WP_REST_Response( $data );

		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', $total_pages );

		if ( $page < $total_pages ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $current_url ) );
		}

		if ( $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', $page - 1, $current_url ) );
		}

		return $response;
	}

	/**
	 * Builds the entities query using the ORM.
	 *
	 * @since 6.9.0
	 * @since 6.14.3 Left password-protected entities the requester cannot read out of the search matches. Builds the
	 *            query on the ORM `get_archive_read_orm()` returns.
	 *
	 * @param array $params The sanitized parameters to use for the request.
	 *
	 * @return Repository_Interface The entities query.
	 */
	protected function build_query( array $params = [] ): Repository_Interface {
		/** @var Tribe__Repository__Interface $query */
		$query = $this->get_archive_read_orm();

		$search  = $params['search'] ?? '';
		$orderby = $params['orderby'] ?? '';
		$order   = $params['order'] ?? '';
		$status  = $params['status'] ?? 'publish';

		unset(
			$params['orderby'],
			$params['order'],
			$params['search'],
			$params['status']
		);

		if ( $search ) {
			$query->search( $search );
		}

		if ( $orderby && $order ) {
			$query->order_by( $orderby, $order );
		}

		$params['status'] = 'publish';

		if ( 'publish' !== $status && current_user_can( $this->get_post_type_object()->cap->edit_posts ) ) {
			$params['status'] = $status;
		}

		$query->by_args( $params );

		$unreadable = $search ? $this->get_unreadable_protected_ids() : [];

		if ( $unreadable ) {
			$query_vars = $query->get_hash_data( [ 'include' => [ 'post__in', 'post__not_in' ] ] )['query_vars'];

			/*
			 * The repository replaces `post__not_in` rather than merging it: keep the IDs the query already excludes.
			 */
			$query->not_in(
				array_values(
					array_unique(
						array_merge(
							Arr::list_to_array( $query_vars['post__not_in'] ?? [] ),
							$unreadable
						)
					)
				)
			);

			/*
			 * `WP_Query` skips `post__not_in` when `post__in` is not empty, so the IDs come out of `post__in` too.
			 * An empty `post__in` would lift the restriction: use an ID that cannot match instead.
			 */
			if ( ! empty( $query_vars['post__in'] ) ) {
				$readable = array_diff( array_map( 'absint', Arr::list_to_array( $query_vars['post__in'] ) ), $unreadable );

				$query->in( $readable ? array_values( $readable ) : [ 0 ] );
			}
		}

		/**
		 * Filters the query in the TEC REST API.
		 *
		 * @since 6.9.0
		 *
		 * @param Repository_Interface $query   The query.
		 * @param array                        $params  The sanitized parameters to use for the request.
		 */
		return apply_filters( 'tec_rest_' . $this->get_post_type() . '_query', $query, $params );
	}

	/**
	 * Returns the ORM the entities are read with.
	 *
	 * The endpoint's ORM by default. Private on purpose: an endpoint that reads on other terms than it
	 * writes replaces it in the class that uses this trait directly; a replacement in a subclass, or in
	 * a class that inherits the trait, is ignored.
	 *
	 * @since 6.14.3
	 *
	 * @return Repository_Interface The ORM to read the entities with.
	 */
	private function get_archive_read_orm(): Repository_Interface {
		return $this->get_orm();
	}

	/**
	 * Returns the default number of posts per page.
	 *
	 * @since 6.10.0
	 *
	 * @return int
	 */
	abstract public function get_default_posts_per_page(): int;

	/**
	 * Returns the post type.
	 *
	 * @since 6.10.0
	 *
	 * @return string
	 */
	abstract public function get_post_type(): string;

	/**
	 * Returns the current REST URL.
	 *
	 * @since 6.10.0
	 *
	 * @return string
	 */
	abstract public function get_current_rest_url(): string;

	/**
	 * Returns the request being handled.
	 *
	 * @since 6.14.3
	 *
	 * @return WP_REST_Request The request being handled.
	 */
	abstract public function get_request(): WP_REST_Request;

	/**
	 * Returns the post type object.
	 *
	 * @since 6.10.0
	 *
	 * @return WP_Post_Type
	 */
	abstract public function get_post_type_object(): WP_Post_Type;

	/**
	 * Formats the entity collection.
	 *
	 * @since 6.10.0
	 *
	 * @param array $entities The entities to format.
	 *
	 * @return array
	 */
	abstract public function format_entity_collection( array $entities ): array;

	/**
	 * Returns the ORM for the endpoint.
	 *
	 * @since 6.10.0
	 *
	 * @return Repository_Interface
	 */
	abstract public function get_orm(): Repository_Interface;

	/**
	 * Returns the IDs of the password-protected entities a search must leave out for the requester.
	 *
	 * @since 6.14.4
	 *
	 * @return int[] The IDs to leave out of the search matches.
	 */
	private function get_unreadable_protected_ids(): array {
		return tribe( Password_Protected_Search::class )->get_unreadable_ids( $this->get_post_type(), $this->get_request() );
	}
}
