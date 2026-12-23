<?php
/**
 * Makes URLs safe to write to the log.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Log
 */

namespace TEC\Common\Log;

/**
 * Class Loggable_Url
 *
 * A URL can carry credentials, or be signed in its query string, so a logged URL keeps only its
 * scheme, host and path.
 *
 * @since 6.14.4
 *
 * @internal
 *
 * @package TEC\Common\Log
 */
final class Loggable_Url {
	/**
	 * Returns a location made safe to log.
	 *
	 * @since 6.14.4
	 *
	 * @param int|string $location      An attachment ID, or a URL or path.
	 * @param bool       $keep_hostless Whether a location without a host keeps its path; when false it becomes empty.
	 *
	 * @return int|string The attachment ID, or the URL or path without credentials, query string or fragment.
	 */
	public function location( $location, bool $keep_hostless = true ) {
		if ( is_numeric( $location ) ) {
			return $location;
		}

		$parts = wp_parse_url( $location );

		if ( ! is_array( $parts ) ) {
			return '';
		}

		$path = $parts['path'] ?? '';

		if ( empty( $parts['host'] ) ) {
			return $keep_hostless ? $path : '';
		}

		return ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . $path;
	}

	/**
	 * Returns a text with every URL in it made safe to log.
	 *
	 * @since 6.14.4
	 *
	 * @param string $text The text, such as an error message.
	 *
	 * @return string The text with each URL cut to its scheme, host and path.
	 */
	public function in_text( string $text ): string {
		/*
		 * Drop each URL's query and fragment up to the next whitespace first, whatever they hold,
		 * then cut what is left of each URL, credentials included, to scheme, host and path.
		 */
		$text = preg_replace( '#(https?://[^\s"<>?\#]+)[?\#]\S*#i', '$1', $text );

		return preg_replace_callback(
			'#https?://[^\s"<>]+#i',
			fn( array $url ) => $this->location( $url[0] ),
			$text
		);
	}
}
