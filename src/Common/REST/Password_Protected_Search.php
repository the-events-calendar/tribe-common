<?php
/**
 * Finds the password-protected posts a REST search must not match.
 *
 * @since 6.14.3
 *
 * @package TEC\Common\REST
 */

declare( strict_types=1 );

namespace TEC\Common\REST;

use WP_Post;
use WP_Post_Type;
use WP_REST_Posts_Controller;
use WP_REST_Request;

/**
 * Finds the password-protected posts a REST search must not match.
 *
 * @since 6.14.3
 *
 * @package TEC\Common\REST
 */
final class Password_Protected_Search {
	/**
	 * Returns the IDs of the password-protected posts matching a search whose protected content the requester
	 * cannot read.
	 *
	 * Core leaves password-protected posts out of a search only for visitors, so a logged-in user who cannot edit
	 * a post still matches the text its password hides. A protected post stays among the matches only for users
	 * who can edit it, and for requests that carry its password.
	 *
	 * The lookup runs through `get_posts()`, which suppresses query filters, so it finds only what core's own
	 * search matches. A plugin that rewrites the search through `posts_search` (Relevanssi, SearchWP) can make the
	 * archive query match a protected post this lookup never finds, and that post is not excluded.
	 *
	 * @since 6.14.3
	 *
	 * @param string          $post_type   The post type the search runs on.
	 * @param string          $search      The search string.
	 * @param string|string[] $post_status The post statuses the search covers.
	 * @param WP_REST_Request $request     The request the search is made for.
	 *
	 * @return int[] The IDs of the matching posts the requester cannot read.
	 */
	public function get_unreadable_matches( string $post_type, string $search, $post_status, WP_REST_Request $request ): array {
		// Core's search already leaves every protected post out for visitors: the lookup could not find one.
		if ( ! is_user_logged_in() ) {
			return [];
		}

		$matches = get_posts(
			[
				'post_type'                    => $post_type,
				'post_status'                  => $post_status,
				's'                            => $search,
				'has_password'                 => true,
				'fields'                       => 'ids',
				// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page, WordPressVIPMinimum.Performance.NoPaging.posts_per_page_posts_per_page -- Only protected matches are fetched, and every one has to be found to be excluded.
				'posts_per_page'               => -1,
				'no_found_rows'                => true,
				// The archive queries match past events too: the lookup must not be narrower than they are.
				'tribe_suppress_query_filters' => true,
				'tec_events_ignore'            => true,
			]
		);

		$post_type_object = get_post_type_object( $post_type );

		if ( ! $matches || ! $post_type_object instanceof WP_Post_Type ) {
			return [];
		}

		// An `ids` query skips cache priming: without it each `get_post()` below would run its own query.
		_prime_post_caches( $matches, false, false );

		$rest_controller = new WP_REST_Posts_Controller( $post_type );

		/*
		 * Nothing guarantees the `password` parameter is a string, and `hash_equals()` fails on anything else: a
		 * `TypeError` on PHP 8, a warning on PHP 7.4. A non-string password cannot match a post password.
		 */
		$has_string_password = is_string( $request['password'] );
		$edit_cap            = $post_type_object->cap->edit_post;

		$unreadable = array_filter(
			$matches,
			static function ( $post_id ) use ( $rest_controller, $request, $has_string_password, $edit_cap ): bool {
				$post = get_post( $post_id );

				if ( ! $post instanceof WP_Post || ! post_password_required( $post ) ) {
					return false;
				}

				if ( current_user_can( $edit_cap, $post->ID ) ) {
					return false;
				}

				return ! ( $has_string_password && $rest_controller->can_access_password_content( $post, $request ) );
			}
		);

		return array_values( $unreadable );
	}
}
