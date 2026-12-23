<?php
/**
 * Post lookups shared by the TEC plugins.
 *
 * @since 6.14.3
 *
 * @package TEC\Common
 */

namespace TEC\Common;

use TEC\Common\StellarWP\DB\DB;
use WP_Post;

/**
 * Class Post_Lookup.
 *
 * @since 6.14.3
 *
 * @internal Shared by the TEC plugins; not meant for third-party code.
 *
 * @package TEC\Common
 */
final class Post_Lookup {

	/**
	 * Returns the post of the given type with the given title, if any.
	 *
	 * Replaces `get_page_by_title()`, deprecated in WordPress 6.2, with the query it ran: the
	 * title compared as given, a post in any status. A post the admin leaves out of its "All"
	 * list (trashed, ignored, auto-draft: any status registered with `show_in_admin_all_list`
	 * false, or not registered at all) only wins when no listed post has the title; otherwise the
	 * lowest ID wins, whatever its status. `get_page_by_title()` set no order, so the post it
	 * returned depended on the database's query plan. A blank title matches nothing.
	 *
	 * Not a `WP_Query`: its `title` argument is trimmed and unslashed before it is compared, and
	 * a query for events picks up The Events Calendar's date filters.
	 *
	 * @since 6.14.3
	 *
	 * @param string $title     The post title to look for.
	 * @param string $post_type The post type to look in.
	 *
	 * @return WP_Post|null The matching post, or `null` if there is none.
	 */
	public static function by_title( string $title, string $post_type ): ?WP_Post {
		if ( '' === trim( $title ) ) {
			return null;
		}

		$listed_statuses = array_values( get_post_stati( [ 'show_in_admin_all_list' => true ] ) );
		$placeholders    = implode( ', ', array_fill( 0, count( $listed_statuses ), '%s' ) );

		$post_id = DB::get_var(
			DB::prepare(
				"SELECT ID FROM %i WHERE post_title = %s AND post_type = %s ORDER BY post_status IN ( {$placeholders} ) DESC, ID ASC LIMIT 1",
				DB::prefix( 'posts' ),
				$title,
				$post_type,
				...$listed_statuses
			)
		);

		$post = $post_id ? get_post( $post_id ) : null;

		return $post instanceof WP_Post ? $post : null;
	}
}
