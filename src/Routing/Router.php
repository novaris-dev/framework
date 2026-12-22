<?php
/**
 * Router class.
 *
 * @package   Novaris
 * @author    Benjamin Lu <benlumia007@gmail.com>
 * @copyright 2024. Benjamin Lu
 * @link      https://github.com/novaris-dev/framework
 * @license   https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace Novaris\Routing;

use Novaris\Contracts\Routing\{RoutingRoute, RoutingRoutes, RoutingRouter};

use Novaris\Core\Proxies\{Cache, Config};
use Novaris\Controllers\Error404;
use Novaris\Tools\Str;
use Symfony\Component\HttpFoundation\{BinaryFileResponse, Request, Response};

class Router implements RoutingRouter
{
	/**
	 * HTTP Request.
	 *
	 * @since 1.0.0
	 */
	protected Request $request;

	/**
	 * Newest modified time of content and theme files, calculated once per
	 * router instance (one per request).
	 *
	 * @since 1.0.0
	 */
	protected ?int $lastModified = null;

	/**
	 * Sets up the object state.
	 *
	 * @since 1.0.0
	 */
	public function __construct( protected RoutingRoutes $routes )
	{
		$this->request = Request::createFromGlobals();
	}

	/**
	 * Returns the HTTP request.
	 *
	 * @since 1.0.0
	 */
	public function request(): Request
	{
		return $this->request;
	}

	/**
	 * Returns the request path.
	 *
	 * @since 1.0.0
	 */
	public function path(): string
	{
		return $this->request->getPathInfo();
	}

	/**
	 * Dispatches an HTTP request.
	 *
	 * This allows the router to handle a request other than the current
	 * global request. The original request is restored after dispatching.
	 *
	 * @since 1.0.0
	 */
	public function dispatch( Request $request ): Response
	{
		$current = $this->request;

		$this->request = $request;

		try {
			return $this->response();
		} finally {
			$this->request = $current;
		}
	}

	/**
	 * Returns a cached HTTP Response if global caching is enabled. If not,
	 * returns a new HTTP Response.
	 *
	 * @since 1.0.0
	 */
	public function response(): Response
	{
		$response = $this->buildResponse();

		// Let hooks change the response, such as adding a header. This
		// runs on cached pages too, so it isn't cached itself.
		$filtered = apply_filters( 'response', $response, $this->request() );

		return $filtered instanceof Response ? $filtered : $response;
	}

	/**
	 * Builds the response for the current request, from the cache when the
	 * full-page cache has it.
	 *
	 * @since 1.1.10
	 */
	protected function buildResponse(): Response
	{
		// Media files are normally served by the web server. When the user
		// folder lives somewhere else (see `NOVARIS_USER_PATH`), the web
		// server can't find them under `/user/media`, so serve them here.
		if ( $media = $this->mediaResponse() ) {
			return $media;
		}

		// Just return the response if global caching is disabled.
		if ( ! Config::get( 'cache.global' ) ) {
			return $this->getResponse();
		}

		// Trim slashes from the path.
		$path = Str::trimSlashes( $this->path() );

		// Get excluded paths.
		$exclude = array_merge( [
			'feed',
			'purge/cache'
		], Config::get( 'cache.global_exclude' ) );

		// Don't cache excluded pages or their child paths.
		foreach ( (array) $exclude as $_path ) {
			$_path = Str::trimSlashes( $_path );

			if (
				$path === $_path ||
				Str::startsWith( $path, "{$_path}/" )
			) {
				return $this->getResponse();
			}
		}

		// If the path is empty, name it 'index'.
		if ( ! $path ) {
			$path = 'index';
		}

		$cache_key = static::cacheKey( $path );
		$store     = Cache::store( 'global' );
		$content   = $store->get( $cache_key );
		$response  = false;

		// Throw away the cached page if content or theme files changed
		// after it was cached.
		if ( null !== $content ) {
			$created = (int) $store->created( $cache_key );

			if ( $created <= $this->lastModified() ) {
				$store->forget( $cache_key );
				$content = null;
			}
		}

		// If no cached content, get a new response and cache it.
		if ( null === $content ) {
			$response = $this->getResponse();

			// Only cache status 200 content.
			if ( $response->isOk() && ! $response->headers->getCookies() ) {
				$content = [
					'content' => $response->getContent(),
					'status'  => $response->getStatusCode(),
					'headers' => $response->headers->all()
				];

				$store->put(
					$cache_key,
					$content,
					(int) Config::get( 'cache.expires' )
				);
			}
		}

		// If no response is set, add the cached content to new response.
		if ( ! $response ) {
			if ( is_array( $content ) && array_key_exists( 'content', $content ) ) {
				$response = new Response(
					$content['content'] ?? '',
					$content['status'] ?? Response::HTTP_OK,
					$content['headers'] ?? []
				);
			} else {
				$response = new Response( (string) $content );
			}
		}

		return $response;
	}

	/**
	 * Returns the global cache key for a path, such as `blog.hello` for
	 * `blog/hello`. Characters that could make two paths share a key are
	 * escaped, so `search.json` (`search%2Ejson`) and `search/json`
	 * (`search.json`) are cached separately.
	 *
	 * @since 1.1.7
	 */
	public static function cacheKey( string $path ): string
	{
		$segments = explode( '/', str_replace( '\\', '/', $path ) );

		return implode( '.', array_map(
			fn( string $segment ) => str_replace( [ '%', '.' ], [ '%25', '%2E' ], $segment ),
			$segments
		) );
	}

	/**
	 * Returns a response for a file under `/user/media`, read from the
	 * user folder, or `null` when the request is for something else.
	 *
	 * @since 1.0.8
	 */
	protected function mediaResponse(): ?Response
	{
		$path = rawurldecode( $this->path() );

		if ( ! str_starts_with( $path, '/user/media/' ) ) {
			return null;
		}

		$root = realpath( media_path() );
		$file = $root ? realpath( $root . substr( $path, strlen( '/user/media' ) ) ) : false;

		// Only serve files inside the media folder, never `../` paths.
		if ( ! $file || ! is_file( $file ) || ! str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return new BinaryFileResponse( $file, Response::HTTP_OK, static::mediaHeaders( $file ), true, null, false, true );
	}

	/**
	 * File types a browser runs scripts in when the file is opened
	 * directly, such as an SVG with a `<script>` in it.
	 *
	 * @since 1.1.8
	 */
	protected const ACTIVE_MEDIA_TYPES = [
		'image/svg+xml',
		'text/html',
		'application/xhtml+xml',
		'text/xml',
		'application/xml',
	];

	/**
	 * Returns the headers for a media file. Browsers are told not to guess
	 * a file's type, and files they could run scripts in, such as SVGs, are
	 * sandboxed: they still show, inline and in `<img>`, but their scripts
	 * don't run, even when the file is opened directly. A gzipped `.svgz`
	 * is sent as it is, with `Content-Encoding: gzip`, so the browser
	 * unzips it.
	 *
	 * @since 1.1.8
	 * @return array<string, string>
	 */
	public static function mediaHeaders( string $file ): array
	{
		$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		$type = in_array( $extension, [ 'svg', 'svgz' ], true )
			? 'image/svg+xml'
			: ( mime_content_type( $file ) ?: 'application/octet-stream' );

		$headers = [
			'Content-Type'           => $type,
			'X-Content-Type-Options' => 'nosniff',
		];

		// Only say it's gzipped when it is, so a plain SVG named `.svgz`
		// still shows.
		if ( 'svgz' === $extension && "\x1f\x8b" === (string) file_get_contents( $file, false, null, 0, 2 ) ) {
			$headers['Content-Encoding'] = 'gzip';
		}

		if ( in_array( $type, static::ACTIVE_MEDIA_TYPES, true ) ) {
			$headers['Content-Security-Policy'] = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox";
		}

		return $headers;
	}

	/**
	 * Returns the newest modified time across content and theme files.
	 * Calculated once per request, or once every `cache.global_check`
	 * seconds when that's set.
	 *
	 * @since 1.0.0
	 */
	protected function lastModified(): int
	{
		if ( null !== $this->lastModified ) {
			return $this->lastModified;
		}

		// With `cache.global_check` set, reuse the last result for that
		// many seconds instead of checking every file on every request.
		$interval = (int) Config::get( 'cache.global_check' );
		$store    = Cache::store( 'global' );

		if ( $interval > 0 && is_int( $checked = $store->get( '.last-modified' ) ) ) {
			return $this->lastModified = $checked;
		}

		$time  = 0;
		$paths = [
			content_path(),
			config_path(),
			view_path(),
			theme_path( 'app' ),
			theme_path( 'config' ),
			theme_path( 'resources' ),
		];

		// Include the parent theme when using a child theme.
		if ( parent_theme_path() ) {
			$paths[] = parent_theme_path( 'app' );
			$paths[] = parent_theme_path( 'config' );
			$paths[] = parent_theme_path( 'resources' );
		}

		foreach ( $paths as $path ) {
			if ( ! is_dir( $path ) ) {
				continue;
			}

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator(
					$path,
					\RecursiveDirectoryIterator::SKIP_DOTS
				),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			// Folders count too, so deleted or renamed files are noticed.
			foreach ( $iterator as $item ) {
				$time = max( $time, (int) $item->getMTime() );
			}

			$time = max( $time, (int) filemtime( $path ) );
		}

		// Hooks in `functions.php` can change pages, such as their content.
		foreach ( app()->functionsFiles() as $file ) {
			$time = max( $time, (int) filemtime( $file ) );
		}

		if ( $interval > 0 ) {
			$store->put( '.last-modified', $time, $interval );
		}

		return $this->lastModified = $time;
	}

	/**
	 * Returns an HTTP response.
	 *
	 * @since 1.0.0
	 */
	private function getResponse(): Response
	{
		$path = $this->path();

		// Trim slashes unless homepage.
		if ( '/' !== $path ) {
			$path = Str::trimSlashes( $path );
		}

		// Check for route that is an exact match for the request. This
		// will match route URIs that do not have variables, so we can
		// just return the matched route controller here.
		if ( $this->routes->has( $path ) ) {
			return $this->routes->get( $path )->callback( [
				'path' => $path
			], $this->request() );
		}

		// Loops through the route groups first. This allows us to
		// avoid any unnecessary pattern checks for routes that will
		// never match, at least if the current request happens to match
		// a registered group.
		foreach ( $this->routes->groups() as $group => $grouped_routes ) {

			if ( ! Str::startsWith( $path, "{$group}/" ) ) {
				continue;
			}

			// We have a group match, so let's test to see if any of
			// its routes match the current request.
			if ( $response = $this->locateRoute( $grouped_routes, $path ) ) {
				return $response;
			}
		}

		// Test all routes for matches if we get to this point.
		if ( $response = $this->locateRoute( $this->routes, $path ) ) {
			return $response;
		}

		// If nothing is found, send 404.
		return ( new Error404() )->__invoke( [
			'path' => $path
		], $this->request() );
	}

	/**
	 * Helper method for locating a route from an array of potential matches
	 * when compared to a path string.
	 *
	 * @since 1.0.0
	 */
	private function locateRoute( iterable $routes, string $path ): Response|false
	{
		// Loops through all routes and try to match them based on the
		// params contained in the route URI.
		foreach ( $routes as $route ) {

			// Skip routes without params.
			if ( ! Str::contains( $route->uri(), '{' ) ) {
				continue;
			}

			// Checks for matches against the route regex pattern,
			// e.g., `/path/{var_a}/example/{var_b}`.
			//
			// Individual `{var}` patterns are defined in the
			// `Route` class. If we have a full pattern match, we
			// pull out the `{var}` instances and set them as params
			// and pass them to the route's controller.
			if ( @preg_match( $route->pattern(), $path, $matches ) ) {

				// Removes the full match from the array, which
				// matches the entire URI path. The leftover
				// matches are the parameter values.
				array_shift( $matches );

				// Combines the route vars as array keys and the
				// matches as the values.
				$params = array_combine(
					$route->parameters(),
					$matches
				);

				// If no path set, pass the request path.
				if ( ! isset( $params['path'] ) ) {
					$params['path'] = $path;
				}

				// Invoke the route callback.
				return $route->callback( $params, $this->request() );
			}
		}

		return false;
	}
}