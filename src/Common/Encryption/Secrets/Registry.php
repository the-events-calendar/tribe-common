<?php
/**
 * The secrets features store, and where they store them.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

use Tribe__Main as Tribe_Main;
use Throwable;
use Tribe__Settings_Manager as Settings_Manager;

/**
 * Keeps the declared secrets encrypted at rest and gives every reader the plain value.
 *
 * A feature declares a location and the fields in it that hold secrets:
 *
 *     tribe( Registry::class )->add( new Option( 'my_option' ), new Field( 'live.access_token' ) );
 *
 * Fields declared on the same location by several features are merged, and the location is hooked once, so one pass
 * runs over all of them. A value stored without encryption reads as it is until the conversion encrypts it.
 *
 * Defining TEC_DISABLE_ENCRYPTION as true stores every declared field decrypted.
 *
 * @since 6.14.4
 */
final class Registry {
	/**
	 * Name of the network option that holds whether every installed plugin bundles a common with this registry, 'yes'
	 * or 'no'. Shared declarations are stored encrypted only while it is 'yes'; a missing option means not ready.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	public const SHARED_READY_OPTION = 'tec_common_secrets_shared_ready';

	/**
	 * Name of the constant that, defined as true, stores every declared field decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private const DISABLE_CONSTANT = 'TEC_DISABLE_ENCRYPTION';

	/**
	 * Encrypts and decrypts the declared fields of a value.
	 *
	 * @since 6.14.4
	 *
	 * @var Transformer
	 */
	private Transformer $transformer;

	/**
	 * The declared locations, by key. The first instance declared for a key is kept, so its hooks stay the same
	 * callbacks when the location is declared again.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, Location>
	 */
	private array $locations = [];

	/**
	 * The declared fields of each location, by location key and path.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, array<string, Field>>
	 */
	private array $fields = [];

	/**
	 * How many times each field is declared, by location key and path, so a field stays declared until every
	 * declaration of it is removed.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, array<string, int>>
	 */
	private array $counts = [];

	/**
	 * The first keys of the paths declared on the Tribe options, as keys, read on every tribe_get_option() call.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, true>
	 */
	private array $tribe_keys = [];

	/**
	 * The paths declared with add_shared(), by location key and path.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $shared = [];

	/**
	 * The files the readers of shared fields need, as keys.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, true>
	 */
	private array $reader_files = [];

	/**
	 * The callbacks the locations declared by prefix share, by generic hook.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, Prefix_Hook>
	 */
	private array $prefix_hooks = [];

	/**
	 * Registry constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param Transformer $transformer Encrypts and decrypts the declared fields of a value.
	 */
	public function __construct( Transformer $transformer ) {
		$this->transformer = $transformer;
	}

	/**
	 * Declares fields of a location that hold secrets, and hooks the location if it is not hooked yet. A field
	 * declared again stays declared until each declaration is removed; one declared again with another context or
	 * unreadable mode keeps its first declaration.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location.
	 * @param Field    ...$fields The fields that hold secrets.
	 *
	 * @return void
	 */
	public function add( Location $location, Field ...$fields ): void {
		$key = $location->get_key();

		if ( ! isset( $this->locations[ $key ] ) ) {
			$this->locations[ $key ] = $location;
		}

		$is_hooked = ! empty( $this->fields[ $key ] );

		foreach ( $fields as $field ) {
			$path     = $field->get_path();
			$declared = $this->fields[ $key ][ $path ] ?? null;

			if ( null !== $declared && $declared != $field ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Compares the declarations, not the instances.
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'The secret %1$s of %2$s is already declared differently; the first declaration is kept.', $path, $key ) ),
					'6.14.4'
				);
			}

			$this->fields[ $key ][ $path ] = $declared ?? $field;
			$this->counts[ $key ][ $path ] = ( $this->counts[ $key ][ $path ] ?? 0 ) + 1;
		}

		if ( ! $is_hooked && ! empty( $this->fields[ $key ] ) ) {
			$this->locations[ $key ]->register( $this );
		}

		if ( $this->is_tribe_options( $key ) ) {
			$this->index_tribe_keys();
			// The Tribe options are cached once per request, possibly with ciphertext read before this declaration.
			tribe_set_var( Settings_Manager::OPTION_CACHE_VAR_NAME, [] );
		}
	}

	/**
	 * Declares fields that every copy of common reads, such as common's own secrets. They are stored encrypted only
	 * while every installed plugin bundles a copy of common with this registry, so an older copy loading later never
	 * reads ciphertext; until then they are stored plain. Reads decrypt either way.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location.
	 * @param Field    ...$fields The fields that hold secrets.
	 *
	 * @return void
	 */
	public function add_shared( Location $location, Field ...$fields ): void {
		$this->add( $location, ...$fields );

		foreach ( $fields as $field ) {
			$this->shared[ $location->get_key() ][ $field->get_path() ] = true;
		}
	}

	/**
	 * Names a file that the readers of shared fields need, for a plugin that bundles no common and reads its shared
	 * fields through whichever copy loads, such as the class that declares them. While the file is missing, as once
	 * the plugin is rolled back to a release without it, shared values are stored plain, so that release never reads
	 * ciphertext. The file is known only to requests that load the plugin, so it is checked only while the plugin is
	 * active: a release replaced while the plugin is inactive is not seen. On a large network, the other sites are not
	 * converted in that request, so their values stay as stored.
	 *
	 * @since 6.14.4
	 *
	 * @param string $file The absolute path of the file.
	 *
	 * @return void
	 */
	public function add_reader_file( string $file ): void {
		$this->reader_files[ $file ] = true;
	}

	/**
	 * Takes back a file named with add_reader_file().
	 *
	 * @since 6.14.4
	 *
	 * @param string $file The absolute path of the file.
	 *
	 * @return void
	 */
	public function remove_reader_file( string $file ): void {
		unset( $this->reader_files[ $file ] );
	}

	/**
	 * Returns the files the readers of shared fields need.
	 *
	 * @since 6.14.4
	 *
	 * @return string[]
	 */
	public function get_reader_files(): array {
		return array_keys( $this->reader_files );
	}

	/**
	 * Removes one declaration of each field given, or every field of the location when none is given, and unhooks the
	 * location once it has no field left. A field declared more than once stays until each declaration is removed.
	 * Values stay stored as they are.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location.
	 * @param Field    ...$fields The fields to remove; every field of the location when none is given.
	 *
	 * @return void
	 */
	public function remove( Location $location, Field ...$fields ): void {
		$key = $location->get_key();

		if ( empty( $this->fields[ $key ] ) ) {
			return;
		}

		$paths = $fields ? array_map( static fn( Field $field ): string => $field->get_path(), $fields ) : array_keys( $this->fields[ $key ] );

		foreach ( $paths as $path ) {
			$count = $fields ? ( $this->counts[ $key ][ $path ] ?? 0 ) - 1 : 0;

			if ( $count > 0 ) {
				$this->counts[ $key ][ $path ] = $count;
				continue;
			}

			unset( $this->fields[ $key ][ $path ], $this->counts[ $key ][ $path ], $this->shared[ $key ][ $path ] );
		}

		if ( ! $this->fields[ $key ] ) {
			$this->locations[ $key ]->unregister();
		}

		if ( $this->is_tribe_options( $key ) ) {
			$this->index_tribe_keys();
		}
	}

	/**
	 * Returns the one callback that a generic option hook, such as pre_option, gets for every location declared by
	 * prefix, so the hook costs one callback however many prefixes are declared.
	 *
	 * @since 6.14.4
	 *
	 * @param string $hook The generic hook.
	 *
	 * @return Prefix_Hook
	 */
	public function get_prefix_hook( string $hook ): Prefix_Hook {
		$this->prefix_hooks[ $hook ] ??= new Prefix_Hook( $hook );

		return $this->prefix_hooks[ $hook ];
	}

	/**
	 * Returns the locations that have declared fields.
	 *
	 * @since 6.14.4
	 *
	 * @return Location[]
	 */
	public function get_locations(): array {
		return array_values( array_intersect_key( $this->locations, array_filter( $this->fields ) ) );
	}

	/**
	 * Returns the declared fields of a location.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location.
	 *
	 * @return Field[]
	 */
	public function get_fields( Location $location ): array {
		return array_values( $this->fields[ $location->get_key() ] ?? [] );
	}

	/**
	 * Returns whether any field is declared as shared.
	 *
	 * @since 6.14.4
	 *
	 * @return bool
	 */
	public function has_shared(): bool {
		return (bool) array_filter( $this->shared );
	}

	/**
	 * Returns whether a field is declared at a path of a stored value, or inside it.
	 *
	 * @since 6.14.4
	 *
	 * @param string $stored_name The stored name, such as an option name.
	 * @param string $path        The path: `signing-key` is declared when a field is declared at it, inside it, as at
	 *                            `signing-key.secret`, or at a path with `*` in its place, as at `*.secret`.
	 *
	 * @return bool
	 */
	public function is_declared( string $stored_name, string $path ): bool {
		$segments = explode( '.', $path );

		foreach ( $this->get_locations() as $location ) {
			if ( ! $location->matches( $stored_name ) ) {
				continue;
			}

			foreach ( array_keys( $this->fields[ $location->get_key() ] ) as $declared ) {
				$declared_segments = explode( '.', (string) $declared );

				if ( count( $segments ) > count( $declared_segments ) ) {
					continue;
				}

				foreach ( $segments as $index => $segment ) {
					if ( '*' !== $declared_segments[ $index ] && $declared_segments[ $index ] !== $segment ) {
						continue 2;
					}
				}

				return true;
			}
		}

		return false;
	}

	/**
	 * Returns whether a declared field of a stored value is encrypted but cannot be decrypted, such as after the key
	 * source changed. For a path with `*`, whether any element it points at cannot be decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param string $stored_name The stored name, such as the option name, or for a prefix the full name.
	 * @param string $path        The path of the field, as declared.
	 *
	 * @return bool
	 */
	public function is_unreadable( string $stored_name, string $path ): bool {
		foreach ( $this->get_locations() as $location ) {
			$field = $this->fields[ $location->get_key() ][ $path ] ?? null;

			if ( ! $field || ! $location->matches( $stored_name ) ) {
				continue;
			}

			try {
				$stored = $location->read( $stored_name );
			} catch ( Throwable $exception ) {
				continue;
			}

			if ( null !== $stored && $this->transformer->is_unreadable( maybe_unserialize( $stored ), $stored_name, $field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns whether TEC_DISABLE_ENCRYPTION is defined as true.
	 *
	 * @since 6.14.4
	 *
	 * @return bool
	 */
	public function is_encryption_disabled(): bool {
		return defined( self::DISABLE_CONSTANT ) && true === constant( self::DISABLE_CONSTANT );
	}

	/**
	 * Returns a value read from a location with its declared fields decrypted.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location    The location.
	 * @param string   $stored_name The stored name.
	 * @param mixed    $value       The value as stored.
	 *
	 * @return mixed
	 */
	public function decrypt( Location $location, string $stored_name, $value ) {
		foreach ( $this->get_fields( $location ) as $field ) {
			$value = $this->transformer->decrypt( $value, $stored_name, $field );
		}

		return $value;
	}

	/**
	 * Returns a value about to be written to a location with its declared fields encrypted.
	 *
	 * When the value equals the one read, or the stored row cannot be read, the value read is returned, so WordPress sees
	 * no change and writes nothing. A value being added has no stored row to preserve: it is encrypted without reading
	 * one, so a failing read can never make the add store the value read, which is null.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location    The location.
	 * @param string   $stored_name The stored name.
	 * @param mixed    $value       The value about to be stored.
	 * @param mixed    $old_value   The value as read, decrypted.
	 * @param bool     $adding      Whether the value is being added, not updated.
	 *
	 * @return mixed
	 */
	public function encrypt( Location $location, string $stored_name, $value, $old_value, bool $adding = false ) {
		$fields = $this->get_fields( $location );

		if ( ! $fields ) {
			return $value;
		}

		$stored = null;

		if ( ! $adding ) {
			if ( maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
				return $old_value;
			}

			try {
				$stored = $location->read( $stored_name );
			} catch ( Throwable $exception ) {
				// Without the stored row, a field the reader saw empty may be a ciphertext that cannot be decrypted, and saving it empty would erase it.
				return $old_value;
			}

			$stored = null === $stored ? null : maybe_unserialize( $stored );
		}

		foreach ( $fields as $field ) {
			$value = $this->transformer->encrypt( $value, $stored, $stored_name, $field, $this->stores_plain( $location, $field ) );
		}

		return $value;
	}

	/**
	 * Converts the declared fields of a stored value as they should be stored, writing only when one changes and only
	 * if the stored value has not changed since it was read. A value that cannot be read or written is left for the
	 * next conversion.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location    The location.
	 * @param string   $stored_name The stored name.
	 *
	 * @return void
	 */
	public function convert( Location $location, string $stored_name ): void {
		$fields = $this->get_fields( $location );

		try {
			$stored = $fields ? $location->read( $stored_name ) : null;

			if ( null === $stored ) {
				return;
			}

			$value     = maybe_unserialize( $stored );
			$converted = $value;

			foreach ( $fields as $field ) {
				$converted = $this->transformer->convert( $converted, $stored_name, $field, $this->stores_plain( $location, $field ) );
			}

			if ( maybe_serialize( $converted ) !== maybe_serialize( $value ) ) {
				$location->replace( $stored_name, $stored, (string) maybe_serialize( $converted ) );
			}
		} catch ( Throwable $exception ) {
			do_action(
				'tribe_log',
				'error',
				'A stored secret could not be converted.',
				[
					'source'   => __METHOD__,
					'location' => $location->get_key(),
					'name'     => $stored_name,
					'error'    => $exception->getMessage(),
				]
			);
		}
	}

	/**
	 * Returns a Tribe option with the declared fields under its key decrypted, for the Tribe options cached before
	 * they were declared.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed  $value         The option value.
	 * @param mixed  $default_value The option default.
	 * @param string $option_name   The option name.
	 *
	 * @return mixed
	 */
	public function decrypt_tribe_option( $value, $default_value, $option_name ) {
		if ( ! is_string( $option_name ) || ! ( isset( $this->tribe_keys[ $option_name ] ) || isset( $this->tribe_keys['*'] ) ) ) {
			return $value;
		}

		$options = $this->decrypt( new Option( Tribe_Main::OPTIONNAME ), Tribe_Main::OPTIONNAME, [ $option_name => $value ] );

		return array_key_exists( $option_name, $options ) ? $options[ $option_name ] : $default_value;
	}

	/**
	 * Returns whether a location key is the one of the Tribe options.
	 *
	 * @since 6.14.4
	 *
	 * @param string $key The location key.
	 *
	 * @return bool
	 */
	private function is_tribe_options( string $key ): bool {
		return ( new Option( Tribe_Main::OPTIONNAME ) )->get_key() === $key;
	}

	/**
	 * Indexes the first keys of the paths declared on the Tribe options.
	 *
	 * @since 6.14.4
	 *
	 * @return void
	 */
	private function index_tribe_keys(): void {
		$this->tribe_keys = [];

		foreach ( array_keys( $this->fields[ ( new Option( Tribe_Main::OPTIONNAME ) )->get_key() ] ?? [] ) as $path ) {
			$this->tribe_keys[ explode( '.', (string) $path )[0] ] = true;
		}
	}

	/**
	 * Returns whether a field is to be stored decrypted: while TEC_DISABLE_ENCRYPTION is true, or for a shared field
	 * while an installed plugin bundles a copy of common without this registry.
	 *
	 * @since 6.14.4
	 *
	 * @param Location $location The location.
	 * @param Field    $field    The field.
	 *
	 * @return bool
	 */
	private function stores_plain( Location $location, Field $field ): bool {
		if ( $this->is_encryption_disabled() ) {
			return true;
		}

		return isset( $this->shared[ $location->get_key() ][ $field->get_path() ] )
			&& 'yes' !== get_network_option( null, self::SHARED_READY_OPTION );
	}
}
