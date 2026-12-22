<?php
/**
 * Hooks.
 *
 * Actions and filters, as in ClassicPress and WordPress. Code registers a
 * callback on a named hook, and the framework (or a theme) runs every
 * callback on that hook at the right moment:
 *
 * - An action runs its callbacks for their side effects, such as writing an
 *   extra file after an export: `do_action( 'export.after', $files )`.
 * - A filter passes a value through its callbacks, each returning the
 *   value, possibly changed: `apply_filters( 'post.class', $classes )`.
 *
 * Callbacks run from the lowest priority to the highest (default 10), and in
 * the order they were added within a priority. A callback can accept fewer
 * arguments than the hook passes; the extra ones are left off. Built-in PHP
 * functions, such as `trim`, only get the first argument, since many take
 * optional ones that mean something else.
 *
 * Themes and sites register callbacks in a `config/hooks.php` file, which
 * the application loads when it boots. See the readme for the built-in hooks.
 *
 * @package   Novaris
 * @author    Benjamin Lu <benlumia007@gmail.com>
 * @copyright 2026 Benjamin Lu
 * @link      https://github.com/novaris-dev/framework
 * @license   https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace Novaris\Hooks;

use Closure;
use ReflectionFunction;
use ReflectionMethod;

class Hooks
{
	/**
	 * Callbacks by hook name, then priority.
	 *
	 * @since 1.1.10
	 * @var array<string, array<int, list<callable>>>
	 */
	protected array $callbacks = [];

	/**
	 * How many times each action has run.
	 *
	 * @since 1.1.10
	 * @var array<string, int>
	 */
	protected array $done = [];

	/**
	 * The hooks that are running, innermost last.
	 *
	 * @since 1.1.10
	 * @var list<string>
	 */
	protected array $running = [];

	/**
	 * The most arguments each callback accepts, by its cache key.
	 *
	 * @since 1.1.10
	 * @var array<string, int|null>
	 */
	protected array $arity = [];

	/**
	 * Adds a callback to a hook. Adding the same callback at the same
	 * priority again does nothing.
	 *
	 * @since 1.1.10
	 */
	public function add( string $hook, callable $callback, int $priority = 10 ): void
	{
		foreach ( $this->callbacks[ $hook ][ $priority ] ?? [] as $existing ) {
			if ( $this->same( $existing, $callback ) ) {
				return;
			}
		}

		$this->callbacks[ $hook ][ $priority ][] = $callback;
	}

	/**
	 * Removes a callback from a hook, at one priority or, with `null`, at
	 * every priority. Returns whether anything was removed.
	 *
	 * A closure can only be removed with the same closure object, so keep
	 * it in a variable if it may need removing.
	 *
	 * @since 1.1.10
	 */
	public function remove( string $hook, callable $callback, ?int $priority = null ): bool
	{
		$removed = false;

		foreach ( $this->callbacks[ $hook ] ?? [] as $level => $callbacks ) {
			if ( null !== $priority && $level !== $priority ) {
				continue;
			}

			foreach ( $callbacks as $index => $existing ) {
				if ( $this->same( $existing, $callback ) ) {
					unset( $this->callbacks[ $hook ][ $level ][ $index ] );
					$removed = true;
				}
			}

			if ( empty( $this->callbacks[ $hook ][ $level ] ) ) {
				unset( $this->callbacks[ $hook ][ $level ] );
			} else {
				$this->callbacks[ $hook ][ $level ] = array_values( $this->callbacks[ $hook ][ $level ] );
			}
		}

		if ( empty( $this->callbacks[ $hook ] ) ) {
			unset( $this->callbacks[ $hook ] );
		}

		return $removed;
	}

	/**
	 * Removes every callback from a hook.
	 *
	 * @since 1.1.10
	 */
	public function removeAll( string $hook ): void
	{
		unset( $this->callbacks[ $hook ] );
	}

	/**
	 * Returns whether a hook has any callbacks or, given one, that callback.
	 *
	 * @since 1.1.10
	 */
	public function has( string $hook, ?callable $callback = null ): bool
	{
		if ( null === $callback ) {
			return ! empty( $this->callbacks[ $hook ] );
		}

		foreach ( $this->callbacks[ $hook ] ?? [] as $callbacks ) {
			foreach ( $callbacks as $existing ) {
				if ( $this->same( $existing, $callback ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Runs an action's callbacks with the given arguments.
	 *
	 * @since 1.1.10
	 */
	public function action( string $hook, mixed ...$args ): void
	{
		$this->done[ $hook ] = ( $this->done[ $hook ] ?? 0 ) + 1;

		foreach ( $this->sorted( $hook ) as $callback ) {
			$this->running[] = $hook;

			try {
				$this->call( $callback, $args );
			} finally {
				array_pop( $this->running );
			}
		}
	}

	/**
	 * Passes a value through a filter's callbacks and returns the result.
	 * Each callback gets the value returned by the one before it, then any
	 * extra arguments.
	 *
	 * @since 1.1.10
	 */
	public function filter( string $hook, mixed $value, mixed ...$args ): mixed
	{
		foreach ( $this->sorted( $hook ) as $callback ) {
			$this->running[] = $hook;

			try {
				$value = $this->call( $callback, [ $value, ...$args ] );
			} finally {
				array_pop( $this->running );
			}
		}

		return $value;
	}

	/**
	 * Returns how many times an action has run.
	 *
	 * @since 1.1.10
	 */
	public function did( string $hook ): int
	{
		return $this->done[ $hook ] ?? 0;
	}

	/**
	 * Returns the hook whose callback is running, or `null`.
	 *
	 * @since 1.1.10
	 */
	public function current(): ?string
	{
		return $this->running ? $this->running[ array_key_last( $this->running ) ] : null;
	}

	/**
	 * Returns a hook's callbacks in the order they run. This is a copy, so
	 * callbacks added or removed while the hook runs take effect next time.
	 *
	 * @since 1.1.10
	 * @return list<callable>
	 */
	protected function sorted( string $hook ): array
	{
		if ( empty( $this->callbacks[ $hook ] ) ) {
			return [];
		}

		$levels = $this->callbacks[ $hook ];
		ksort( $levels );

		return array_merge( ...array_values( $levels ) );
	}

	/**
	 * Calls a callback with as many of the arguments as it accepts.
	 *
	 * @since 1.1.10
	 */
	protected function call( callable $callback, array $args ): mixed
	{
		$max = $this->maxArguments( $callback );

		return $callback( ...( null === $max ? $args : array_slice( $args, 0, $max ) ) );
	}

	/**
	 * Returns the most arguments a callback accepts, or `null` for any
	 * number. A built-in PHP function gets one.
	 *
	 * @since 1.1.10
	 */
	protected function maxArguments( callable $callback ): ?int
	{
		$key = $this->key( $callback );

		if ( array_key_exists( $key, $this->arity ) ) {
			return $this->arity[ $key ];
		}

		try {
			if ( $callback instanceof Closure || ( is_string( $callback ) && ! str_contains( $callback, '::' ) ) ) {
				$reflection = new ReflectionFunction( $callback );
			} elseif ( is_string( $callback ) ) {
				$reflection = new ReflectionMethod( $callback );
			} elseif ( is_array( $callback ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} else {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			}

			$max = match ( true ) {
				$reflection->isInternal()  => 1,
				$reflection->isVariadic()  => null,
				default                    => $reflection->getNumberOfParameters(),
			};
		} catch ( \ReflectionException ) {
			$max = null;
		}

		return $this->arity[ $key ] = $max;
	}

	/**
	 * Returns whether two callbacks are the same.
	 *
	 * @since 1.1.10
	 */
	protected function same( callable $a, callable $b ): bool
	{
		return $this->key( $a ) === $this->key( $b );
	}

	/**
	 * Returns a key that identifies a callback.
	 *
	 * @since 1.1.10
	 */
	protected function key( callable $callback ): string
	{
		if ( is_string( $callback ) ) {
			return strtolower( ltrim( $callback, '\\' ) );
		}

		if ( is_array( $callback ) ) {
			$target = is_object( $callback[0] )
				? spl_object_id( $callback[0] ) . '#' . get_class( $callback[0] )
				: strtolower( ltrim( (string) $callback[0], '\\' ) );

			return $target . '::' . strtolower( (string) $callback[1] );
		}

		// Closures and invokable objects.
		return 'object#' . spl_object_id( $callback );
	}
}
