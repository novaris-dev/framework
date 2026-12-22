<?php
/**
 * Hook functions.
 *
 * Actions and filters, with the same names as in ClassicPress and WordPress.
 * See `Novaris\Hooks\Hooks`.
 *
 * @package   Novaris
 * @author    Benjamin Lu <benlumia007@gmail.com>
 * @copyright 2026 Benjamin Lu
 * @link      https://github.com/novaris-dev/framework
 * @license   https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Runs a callback when an action runs. Lower priorities run first.
	 *
	 * @since 1.1.10
	 */
	function add_action( string $hook, callable $callback, int $priority = 10 ): void
	{
		app( 'hooks' )->add( $hook, $callback, $priority );
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * Passes a filter's value through a callback, which must return it.
	 * Lower priorities run first.
	 *
	 * @since 1.1.10
	 */
	function add_filter( string $hook, callable $callback, int $priority = 10 ): void
	{
		app( 'hooks' )->add( $hook, $callback, $priority );
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	/**
	 * Removes a callback from an action, at one priority or every one.
	 *
	 * @since 1.1.10
	 */
	function remove_action( string $hook, callable $callback, ?int $priority = null ): bool
	{
		return app( 'hooks' )->remove( $hook, $callback, $priority );
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/**
	 * Removes a callback from a filter, at one priority or every one.
	 *
	 * @since 1.1.10
	 */
	function remove_filter( string $hook, callable $callback, ?int $priority = null ): bool
	{
		return app( 'hooks' )->remove( $hook, $callback, $priority );
	}
}

if ( ! function_exists( 'has_action' ) ) {
	/**
	 * Returns whether an action has callbacks, or the given callback.
	 *
	 * @since 1.1.10
	 */
	function has_action( string $hook, ?callable $callback = null ): bool
	{
		return app( 'hooks' )->has( $hook, $callback );
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	/**
	 * Returns whether a filter has callbacks, or the given callback.
	 *
	 * @since 1.1.10
	 */
	function has_filter( string $hook, ?callable $callback = null ): bool
	{
		return app( 'hooks' )->has( $hook, $callback );
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * Runs an action's callbacks.
	 *
	 * @since 1.1.10
	 */
	function do_action( string $hook, mixed ...$args ): void
	{
		app( 'hooks' )->action( $hook, ...$args );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Passes a value through a filter's callbacks and returns the result.
	 *
	 * @since 1.1.10
	 */
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed
	{
		return app( 'hooks' )->filter( $hook, $value, ...$args );
	}
}

if ( ! function_exists( 'did_action' ) ) {
	/**
	 * Returns how many times an action has run.
	 *
	 * @since 1.1.10
	 */
	function did_action( string $hook ): int
	{
		return app( 'hooks' )->did( $hook );
	}
}

if ( ! function_exists( 'current_hook' ) ) {
	/**
	 * Returns the hook whose callback is running, or `null`.
	 *
	 * @since 1.1.10
	 */
	function current_hook(): ?string
	{
		return app( 'hooks' )->current();
	}
}
