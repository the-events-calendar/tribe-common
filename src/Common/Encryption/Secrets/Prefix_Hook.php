<?php
/**
 * The one callback a generic option hook gets for all the prefix locations.
 *
 * @since 6.14.4
 *
 * @package TEC\Common\Encryption\Secrets
 */

declare( strict_types=1 );

namespace TEC\Common\Encryption\Secrets;

/**
 * Hooks a generic option hook, such as pre_option, once for every location declared by prefix, and calls the callback
 * of each prefix the option name starts with.
 *
 * The generic hooks run on every option read or write of every request, so a callback of each prefix would make each
 * of them cost as many calls as there are prefixes. A name that starts with no prefix costs one callback and one
 * strpos() per prefix.
 *
 * @since 6.14.4
 */
final class Prefix_Hook {
	/**
	 * The generic hooks a prefix location can hook, by name: how many arguments the hook passes, the position of the
	 * option name among them, and whether the hook is a filter, so each callback gets the value the one before returned.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, array{0: int, 1: int, 2: bool}>
	 */
	private const HOOKS = [
		'pre_option'        => [ 2, 1, true ],
		'pre_update_option' => [ 3, 1, true ],
		'added_option'      => [ 1, 0, false ],
		'pre_site_option'   => [ 2, 1, true ],
		'add_site_option'   => [ 3, 0, false ],
	];

	/**
	 * The generic hook.
	 *
	 * @since 6.14.4
	 *
	 * @var string
	 */
	private string $hook;

	/**
	 * How many arguments the hook passes to the callback.
	 *
	 * @since 6.14.4
	 *
	 * @var int
	 */
	private int $accepted_args;

	/**
	 * The position of the option name among the arguments.
	 *
	 * @since 6.14.4
	 *
	 * @var int
	 */
	private int $name_position;

	/**
	 * Whether the hook is a filter.
	 *
	 * @since 6.14.4
	 *
	 * @var bool
	 */
	private bool $is_filter;

	/**
	 * The callback of each prefix.
	 *
	 * @since 6.14.4
	 *
	 * @var array<string, callable>
	 */
	private array $callbacks = [];

	/**
	 * Prefix_Hook constructor.
	 *
	 * @since 6.14.4
	 *
	 * @param string $hook The generic hook, one of the keys of HOOKS.
	 */
	public function __construct( string $hook ) {
		$this->hook = $hook;

		[ $this->accepted_args, $this->name_position, $this->is_filter ] = self::HOOKS[ $hook ];
	}

	/**
	 * Sets the callback of a prefix, and hooks the generic hook.
	 *
	 * @since 6.14.4
	 *
	 * @param string   $prefix   The prefix of the option names.
	 * @param callable $callback The callback, with the arguments of the hook.
	 *
	 * @return void
	 */
	public function add( string $prefix, callable $callback ): void {
		// Added every time and not only the first, since hooks can be reset while a prefix stays declared.
		add_filter( $this->hook, [ $this, 'dispatch' ], 10, $this->accepted_args );

		$this->callbacks[ $prefix ] = $callback;
	}

	/**
	 * Removes the callback of a prefix, and unhooks the generic hook when no prefix is left.
	 *
	 * @since 6.14.4
	 *
	 * @param string $prefix The prefix of the option names.
	 *
	 * @return void
	 */
	public function remove( string $prefix ): void {
		unset( $this->callbacks[ $prefix ] );

		if ( ! $this->callbacks ) {
			remove_filter( $this->hook, [ $this, 'dispatch' ] );
		}
	}

	/**
	 * Calls the callback of each prefix the option name starts with.
	 *
	 * @since 6.14.4
	 *
	 * @param mixed ...$args The arguments of the hook.
	 *
	 * @return mixed The first argument, as the callbacks of a filter returned it.
	 */
	public function dispatch( ...$args ) {
		$name = $args[ $this->name_position ] ?? null;

		if ( is_string( $name ) ) {
			foreach ( $this->callbacks as $prefix => $callback ) {
				if ( 0 !== strpos( $name, (string) $prefix ) ) {
					continue;
				}

				$result = $callback( ...$args );

				if ( $this->is_filter ) {
					$args[0] = $result;
				}
			}
		}

		return $args[0] ?? null;
	}
}
