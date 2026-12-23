<?php

use TEC\Common\Log\Loggable_Url;

/**
 * Class Tribe__Process__Post_Thumbnail_Setter
 *
 * Handles upload and setting of a post thumbnail in an async process.
 * Example usage:
 *
 *      $post_thumbnail_setter = new Tribe__Process__Post_Thumbnail_Setter();
 *      $post_thumbnail_setter->set_post_id( $post_id );
 *      $post_thumbnail_setter->set_post_thumbnail( 'http://foo.com/random-image.jpg' );
 *      $post_thumbnail_setter->dispatch();
 *
 * @since 4.7.12
 */
class Tribe__Process__Post_Thumbnail_Setter extends Tribe__Process__Handler {
	/**
	 * @var int The ID of the post the post thumbnail should be assigned to.
	 */
	protected $post_id;

	/**
	 * @var int|string Either the ID of an attachment that should be set as the post thumbnail
	 *                 or the full URL, or file path, to it.
	 */
	protected $post_thumbnail;

	/**
	 * {@inheritdoc}
	 */
	public static function action() {
		return 'post_thumbnail_setter';
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since 6.14.4 The data carries the dispatching user and a signature binding that user to the post.
	 * @since 6.14.4 Logs the image URL without its query string or credentials.
	 */
	public function dispatch() {
		if ( ! isset( $this->post_id, $this->post_thumbnail ) ) {
			// since this is a developer error we are not localizing this error string
			throw new InvalidArgumentException( 'Post ID and featured image should be set before trying to dispatch.' );
		}

		$user_id = get_current_user_id();

		$data = [
			'post_id'        => $this->post_id,
			'post_thumbnail' => trim( $this->post_thumbnail ),
			'user_id'        => $user_id,
			'signature'      => $this->sign( absint( $this->post_id ), $user_id ),
		];

		$this->data( $data );

		do_action(
			'tribe_log',
			'debug',
			$this->identifier,
			[
				'post_id'        => $this->post_id,
				'post_thumbnail' => tribe( Loggable_Url::class )->location( $data['post_thumbnail'] ),
			]
		);

		return parent::dispatch();
	}

	/**
	 * Sets the ID of the post the post thumbnail (aka "featured image") should be attached
	 * and set for.
	 *
	 * @since 4.7.12
	 *
	 * @param int $post_id The target post ID.
	 */
	public function set_post_id( $post_id ) {
		$this->post_id = $post_id;
	}

	/**
	 * Sets the post thumbnail ID or source the process should set.
	 *
	 * @since 4.7.12
	 *
	 * @param int|string $post_thumbnail Either an attachment ID or the full URL, or path, to
	 *                                   the post thumbnail image.
	 */
	public function set_post_thumbnail( $post_thumbnail ) {
		$this->post_thumbnail = $post_thumbnail;
	}

	/**
	 * Handles the post thumbnail setting async process.
	 *
	 * The post thumbnail will be uploaded, if not uploaded already, using the `tribe_upload_image` function.
	 * This method is an alias of the publicly accessible `sync_handle` one.
	 *
	 * @since 4.7.12
	 * @since 6.12.0 Made $data_source explicitly nullable.
	 *
	 * @param array|null $data_source An optional source of data.
	 *
	 * @see   Tribe__Process__Post_Thumbnail_Setter::sync_handle()
	 *
	 * @see   tribe_upload_image()
	 */
	protected function handle( ?array $data_source = null ) {
		$this->sync_handle( $data_source );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since 6.12.0 Made $data_source explicitly nullable.
	 * @since 6.14.4 Sets nothing unless the user that dispatched the process, or the current user when the data is
	 *            not signed, can edit the post.
	 * @since 6.14.4 Logs the image URL without its query string or credentials, and an incomplete request by its field names.
	 */
	public function sync_handle( ?array $data_source = null ) {
		do_action( 'tribe_log', 'debug', $this->identifier, [ 'status' => 'handling request' ] );

		$data_source = isset( $data_source ) ? $data_source : $_POST;

		if ( ! isset( $data_source['post_id'], $data_source['post_thumbnail'] ) ) {
			do_action( 'tribe_log', 'error', $this->identifier, [ 'data_keys' => array_keys( $data_source ) ] );

			return 0;
		}

		$id             = absint( filter_var( $data_source['post_id'], FILTER_SANITIZE_NUMBER_INT ) );
		$post_thumbnail = tec_sanitize_string( $data_source['post_thumbnail'] );

		if ( ! $this->can_set_thumbnail( $id, $data_source ) ) {
			do_action(
				'tribe_log',
				'error',
				$this->identifier,
				[
					'action'  => 'authorize',
					'post_id' => $id,
					'status'  => 'user cannot edit the post',
				]
			);

			return 0;
		}

		do_action( 'tribe_log', 'debug', $this->identifier, [
			'status'         => 'fetching thumbnail',
			'post_thumbnail' => tribe( Loggable_Url::class )->location( $post_thumbnail ),
			'post_id'        => $id,
		] );

		$thumbnail_id = tribe_upload_image( $post_thumbnail );

		if ( false === $thumbnail_id ) {
			do_action(
				'tribe_log',
				'error',
				$this->identifier,
				[
					'action'         => 'fetch',
					'post_thumbnail' => tribe( Loggable_Url::class )->location( $post_thumbnail ),
					'post_id'        => $id,
					'status'         => 'could not fetch',
				]
			);

			return 0;
		}

		$set = true;
		if ( (int) get_post_thumbnail_id( $id ) !== (int) $thumbnail_id ) {
			$set = set_post_thumbnail( $id, $thumbnail_id );
		}

		if ( false === $set ) {
			do_action(
				'tribe_log',
				'error',
				$this->identifier,
				[
					'action'         => 'set',
					'post_thumbnail' => tribe( Loggable_Url::class )->location( $post_thumbnail ),
					'attachment_id'  => $thumbnail_id,
					'post_id'        => $id,
					'status'         => 'unable to set thumbnail',
				]
			);

			return $thumbnail_id;
		}

		do_action(
			'tribe_log',
			'debug',
			$this->identifier,
			[
				'action'         => 'set',
				'post_thumbnail' => tribe( Loggable_Url::class )->location( $post_thumbnail ),
				'attachment_id'  => $thumbnail_id,
				'post_id'        => $id,
				'status'         => 'completed - attachment created and linked to the post',
			]
		);

		return $thumbnail_id;
	}

	/**
	 * Whether the thumbnail of a post may be set with the given process data.
	 *
	 * Signed data is authorized against the user that dispatched the process: the handling can run in a cron
	 * request, where the current user is not that user. Unsigned data is authorized against the current user.
	 *
	 * @since 6.14.4
	 *
	 * @param int                                                                                                       $post_id     The ID of the post the thumbnail would be set on.
	 * @param array{post_id: int|string, post_thumbnail: int|string, user_id?: int|string, signature?: string|string[]} $data_source The process data, read from a request when the handling is async.
	 *
	 * @return bool Whether the thumbnail may be set.
	 */
	private function can_set_thumbnail( int $post_id, array $data_source ): bool {
		if ( ! isset( $data_source['user_id'], $data_source['signature'] ) ) {
			return current_user_can( 'edit_post', $post_id );
		}

		$user_id = absint( $data_source['user_id'] );

		if (
			! is_string( $data_source['signature'] )
			|| ! hash_equals( $this->sign( $post_id, $user_id ), $data_source['signature'] )
		) {
			return false;
		}

		/* A scheduled import dispatches with no user; the valid signature shows this site queued the process. */
		if ( 0 === $user_id ) {
			return true;
		}

		return user_can( $user_id, 'edit_post', $post_id );
	}

	/**
	 * Returns the signature binding the dispatching user to the post the process sets the thumbnail of.
	 *
	 * @since 6.14.4
	 *
	 * @param int $post_id The ID of the post the thumbnail is set on.
	 * @param int $user_id The ID of the user that dispatched the process, `0` when there was none.
	 *
	 * @return string The signature.
	 */
	private function sign( int $post_id, int $user_id ): string {
		return wp_hash( static::action() . '|' . $post_id . '|' . $user_id );
	}
}
