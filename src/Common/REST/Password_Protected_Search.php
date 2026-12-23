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

use TEC\Common\StellarWP\DB\DB;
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
	 * How many protected posts one lookup query reads.
	 *
	 * @since 6.14.4
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 500;

	/**
	 * The posts table columns, less the content ones.
	 *
	 * @since 6.14.4
	 *
	 * @var string[]
	 */
	private const COLUMNS_WITHOUT_CONTENT = [
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_title',
		'post_status',
		'comment_status',
		'ping_status',
		'post_password',
		'post_name',
		'post_modified',
		'post_modified_gmt',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
	];

	/**
	 * Returns the IDs of the password-protected posts of a type whose protected content the requester cannot read.
	 *
	 * Core leaves password-protected posts out of a search only for visitors, so a logged-in user who cannot edit
	 * a post still matches the text its password hides. A protected post stays among the matches only for users
	 * who can edit it, requests that carry its password, and browsers its password cookie unlocks.
	 *
	 * For logged-in requesters every protected post of the type is checked, in every status and whether it matches
	 * the search or not: an extension may widen the archive query's statuses, or rewrite its search through
	 * `posts_search` (Relevanssi, SearchWP), in ways a lookup could not reproduce. Visitors are not checked: they
	 * rely on core's search clause, which an extension replacing the search can remove.
	 *
	 * @since 6.14.3
	 *
	 * @param string          $post_type The post type the search runs on.
	 * @param WP_REST_Request $request   The request the search is made for.
	 *
	 * @return int[] The IDs of the protected posts the requester cannot read.
	 */
	public function get_unreadable_ids( string $post_type, WP_REST_Request $request ): array {
		// Core's search already leaves every protected post out for visitors.
		if ( ! is_user_logged_in() ) {
			return [];
		}

		$post_type_object = get_post_type_object( $post_type );

		if ( ! $post_type_object instanceof WP_Post_Type ) {
			return [];
		}

		$caps = $post_type_object->cap;

		$password   = $this->get_request_password( $request );
		$last_id    = 0;
		$unreadable = [];

		do {
			$rows = DB::table( 'posts' )
				->select( ...self::COLUMNS_WITHOUT_CONTENT )
				->where( 'post_type', $post_type )
				->where( 'post_password', '', '!=' )
				->where( 'ID', $last_id, '>' )
				->orderBy( 'ID' )
				->limit( self::BATCH_SIZE )
				->getAll();

			if ( ! $rows ) {
				break;
			}

			$to_check = [];

			foreach ( $rows as $row ) {
				$row->ID     = absint( $row->ID );
				$row->filter = 'raw';
				$post        = new WP_Post( $row );

				if ( ! post_password_required( $post ) || $this->is_post_password( $post->post_password, $password ) ) {
					continue;
				}

				$to_check[] = $post->ID;
			}

			if ( $to_check ) {
				$unreadable = array_merge(
					$unreadable,
					$this->get_refused( $to_check, static fn( int $id ): bool => current_user_can( $caps->edit_post, $id ) )
				);
			}

			$last_id       = end( $rows )->ID;
			$is_full_batch = count( $rows ) === self::BATCH_SIZE;
		} while ( $is_full_batch );

		return $unreadable;
	}

	/**
	 * Returns the IDs of the posts whose parent post is password-protected and locked for the requester.
	 *
	 * A post with no password of its own, linked to a protected post through a meta key (a ticket and its event),
	 * is hidden wherever its parent is, so a search leaves it out too.
	 *
	 * @since 6.14.4
	 *
	 * @param string          $parent_meta_key The meta key holding the parent post ID on the child post.
	 * @param string          $child_post_type The post type of the child posts; other post types may share the meta key.
	 * @param WP_REST_Request $request         The request the search is made for.
	 *
	 * @return int[] The IDs of the child posts of the parents the requester cannot read.
	 */
	public function get_children_of_unreadable_parents( string $parent_meta_key, string $child_post_type, WP_REST_Request $request ): array {
		$password   = $this->get_request_password( $request );
		$is_editing = is_user_logged_in() && 'edit' === $request->get_param( 'context' );
		$last_id    = 0;
		$locked     = [];

		do {
			$parents = DB::get_results(
				DB::prepare(
					"SELECT DISTINCT parents.ID, parents.post_password FROM %i AS parents
					INNER JOIN %i AS meta ON meta.meta_value = parents.ID
					INNER JOIN %i AS children ON children.ID = meta.post_id
					WHERE meta.meta_key = %s AND children.post_type = %s AND parents.post_password != '' AND parents.ID > %d
					ORDER BY parents.ID
					LIMIT %d",
					DB::prefix( 'posts' ),
					DB::prefix( 'postmeta' ),
					DB::prefix( 'posts' ),
					$parent_meta_key,
					$child_post_type,
					$last_id,
					self::BATCH_SIZE
				)
			);

			if ( ! $parents ) {
				break;
			}

			$to_check = [];
			$unlocked = [];

			foreach ( $parents as $parent ) {
				if ( empty( $parent->post_password ) ) {
					continue;
				}

				if ( $this->is_post_password( $parent->post_password, $password ) ) {
					$unlocked[] = absint( $parent->ID );
					continue;
				}

				if ( $is_editing ) {
					$to_check[] = absint( $parent->ID );
					continue;
				}

				$locked[] = absint( $parent->ID );
			}

			if ( $to_check ) {
				$locked = array_merge(
					$locked,
					$this->get_refused( $to_check, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) )
				);
			}

			if ( $unlocked ) {
				$locked = array_merge(
					$locked,
					$this->get_refused(
						$unlocked,
						static function ( int $id ): bool {
							$post = get_post( $id );

							return ( new WP_REST_Posts_Controller( $post->post_type ) )->check_read_permission( $post );
						}
					)
				);
			}

			$last_id       = absint( end( $parents )->ID );
			$is_full_batch = count( $parents ) === self::BATCH_SIZE;
		} while ( $is_full_batch );

		if ( ! $locked ) {
			return [];
		}

		$children = DB::table( 'postmeta', 'meta' )
			->select( 'meta.post_id' )
			->innerJoin( 'posts', 'meta.post_id', 'children.ID', 'children' )
			->where( 'meta.meta_key', $parent_meta_key )
			->where( 'children.post_type', $child_post_type )
			->whereIn( 'meta.meta_value', $locked )
			->getAll();

		return array_map( static fn( object $row ): int => absint( $row->post_id ), $children ?: [] );
	}

	/**
	 * Returns the IDs of the posts a permission check refuses to the current user.
	 *
	 * @since 6.14.4
	 *
	 * @param int[]    $ids        The IDs of one batch of posts.
	 * @param callable $is_allowed Takes a post ID and returns whether the current user has the permission.
	 *
	 * @return int[] The IDs of the refused posts.
	 */
	private function get_refused( array $ids, callable $is_allowed ): array {
		$uncached = _get_non_cached_ids( $ids, 'posts' );
		_prime_post_caches( $ids, false, false );

		$refused = [];

		foreach ( $ids as $id ) {
			if ( ! $is_allowed( $id ) ) {
				$refused[] = $id;
			}
		}

		foreach ( $uncached as $id ) {
			wp_cache_delete( $id, 'posts' );
		}

		return $refused;
	}

	/**
	 * Returns the post password the request carries.
	 *
	 * Nothing guarantees the `password` parameter is a string, and `hash_equals()` fails on anything else: a
	 * `TypeError` on PHP 8, a warning on PHP 7.4.
	 *
	 * @since 6.14.4
	 *
	 * @param WP_REST_Request $request The request the search is made for.
	 *
	 * @return string|null The password, or null when the request carries none or a value that is not a string.
	 */
	private function get_request_password( WP_REST_Request $request ): ?string {
		$password = $request->get_param( 'password' );

		return is_string( $password ) && '' !== $password ? $password : null;
	}

	/**
	 * Whether the request password is the post's password.
	 *
	 * @since 6.14.4
	 *
	 * @param string      $post_password The post's password.
	 * @param string|null $password      The request password, if any.
	 *
	 * @return bool Whether the request unlocks the post.
	 */
	private function is_post_password( string $post_password, ?string $password ): bool {
		return null !== $password && hash_equals( $post_password, $password );
	}
}
