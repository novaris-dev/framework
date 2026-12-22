<?php
/**
 * Hook tests.
 *
 * Actions and filters, the `config/hooks.php` files that add them, and the
 * hooks the framework runs.
 *
 * @package   Novaris
 * @author    Benjamin Lu <benlumia007@gmail.com>
 * @copyright 2026 Benjamin Lu
 * @link      https://github.com/novaris-dev/framework
 * @license   https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace Novaris\Tests;

use Novaris\Contracts\Content\{ContentQuery, ContentTypes};
use Novaris\Contracts\Routing\RoutingRouter;
use Novaris\Export\Exporter;
use Novaris\Hooks\Hooks;

class HooksTest extends TestCase
{
	/**
	 * A static method, for removing callbacks given by name.
	 */
	public static function shout( string $value ): string
	{
		return strtoupper( $value );
	}

	public function testFiltersRunByPriorityThenOrderAdded(): void
	{
		$hooks = new Hooks();

		$hooks->add( 'name', fn( $value ) => "{$value}-b" );
		$hooks->add( 'name', fn( $value ) => "{$value}-late", 20 );
		$hooks->add( 'name', fn( $value ) => "{$value}-early", 5 );
		$hooks->add( 'name', fn( $value ) => "{$value}-c" );

		$this->assertSame( 'a-early-b-c-late', $hooks->filter( 'name', 'a' ) );

		// A hook with no callbacks returns the value unchanged.
		$this->assertSame( 'a', $hooks->filter( 'nothing', 'a' ) );
	}

	public function testCallbacksGetAsManyArgumentsAsTheyAccept(): void
	{
		$hooks = new Hooks();

		// A built-in function, which gets only the value (`trim` would
		// otherwise trim the `!` characters), and closures that take fewer
		// or all of the arguments.
		$hooks->add( 'title', 'trim' );
		$hooks->add( 'title', fn( $value, $suffix ) => $value . $suffix );
		$hooks->add( 'title', fn( ...$all ) => implode( '|', $all ) );

		$this->assertSame( 'Hello!|!|extra', $hooks->filter( 'title', '  Hello  ', '!', 'extra' ) );
	}

	public function testActionsRunAndAreCounted(): void
	{
		$hooks = new Hooks();
		$seen  = [];

		$hooks->add( 'saved', function ( $name ) use ( &$seen, $hooks ) {
			$seen[] = $name . ' in ' . $hooks->current();
		} );

		$this->assertSame( 0, $hooks->did( 'saved' ) );

		$hooks->action( 'saved', 'one' );
		$hooks->action( 'saved', 'two' );

		$this->assertSame( [ 'one in saved', 'two in saved' ], $seen );
		$this->assertSame( 2, $hooks->did( 'saved' ) );
		$this->assertNull( $hooks->current() );
	}

	public function testCallbacksCanBeCheckedAndRemoved(): void
	{
		$hooks   = new Hooks();
		$closure = fn( $value ) => "{$value}!";

		$hooks->add( 'name', $closure );
		$hooks->add( 'name', [ self::class, 'shout' ], 20 );
		$hooks->add( 'name', 'Novaris\Tests\HooksTest::shout', 20 );   // The same callback again.

		$this->assertTrue( $hooks->has( 'name' ) );
		$this->assertTrue( $hooks->has( 'name', $closure ) );
		$this->assertFalse( $hooks->has( 'name', fn( $value ) => $value ) );
		$this->assertSame( 'HI!', $hooks->filter( 'name', 'hi' ) );

		// Removing at the wrong priority does nothing.
		$this->assertFalse( $hooks->remove( 'name', $closure, 20 ) );
		$this->assertTrue( $hooks->remove( 'name', $closure ) );
		$this->assertSame( 'HI', $hooks->filter( 'name', 'hi' ) );

		// A static method can be removed by either spelling.
		$this->assertTrue( $hooks->remove( 'name', '\Novaris\Tests\HooksTest::shout' ) );
		$this->assertFalse( $hooks->has( 'name' ) );
	}

	public function testCallbacksAddedWhileAHookRunsWaitForTheNextRun(): void
	{
		$hooks = new Hooks();
		$count = 0;

		$hooks->add( 'tick', function () use ( $hooks, &$count ) {
			$count++;
			$hooks->add( 'tick', function () use ( &$count ) {
				$count += 10;
			} );
		} );

		$hooks->action( 'tick' );
		$this->assertSame( 1, $count );

		$hooks->action( 'tick' );
		$this->assertSame( 12, $count );
	}

	public function testHelperFunctionsUseTheApplicationsHooks(): void
	{
		$this->boot( $this->makeSite() );

		add_filter( 'greeting', fn( $value ) => "{$value}, world" );
		add_action( 'ping', function () {} );

		$this->assertSame( 'Hello, world', apply_filters( 'greeting', 'Hello' ) );
		$this->assertTrue( has_filter( 'greeting' ) );
		$this->assertTrue( has_action( 'ping' ) );

		do_action( 'ping' );
		$this->assertSame( 1, did_action( 'ping' ) );

		// Each application has its own hooks.
		$this->boot( $this->makeSite() );
		$this->assertFalse( has_filter( 'greeting' ) );
	}

	public function testThemeAndSiteHooksFilesAreLoadedInOrder(): void
	{
		$add = fn( string $name ) => "<?php\nadd_filter( 'order', fn( \$list ) => [ ...\$list, '{$name}' ] );\n";

		$site = $this->makeSite( [
			'themes/child/theme.json'    => '{ "name": "Child", "slug": "child", "version": "1.0.0", "parent": "base" }',
			'themes/child/config/hooks.php' => $add( 'child' ),
			'themes/base/theme.json'     => '{ "name": "Base", "slug": "base", "version": "1.0.0" }',
			'themes/base/config/hooks.php'  => $add( 'parent' ),
			'config/hooks.php'             => $add( 'site' ),
		], [
			'private' => false,
			'theme'   => 'child',
		] );

		$app = $this->boot( $site );

		$this->assertSame( [ 'parent', 'child', 'site' ], apply_filters( 'order', [] ) );
		$this->assertCount( 3, $app->hooksFiles() );
		$this->assertSame( 1, did_action( 'app.booted' ) );
	}

	public function testAThemeDevelopedAsItsOwnSiteLoadsItsFileOnce(): void
	{
		$site = $this->makeSite( [
			'config/hooks.php' => "<?php\nadd_action( 'app.booted', function () { \$GLOBALS['novaris_test_loaded'] = ( \$GLOBALS['novaris_test_loaded'] ?? 0 ) + 1; } );\n",
		] );

		$GLOBALS['novaris_test_loaded'] = 0;

		$app = $this->boot( $site );

		$this->assertCount( 1, $app->hooksFiles() );
		$this->assertSame( 1, $GLOBALS['novaris_test_loaded'] );

		unset( $GLOBALS['novaris_test_loaded'] );
	}

	public function testResponseFilterRunsOnCachedPagesToo(): void
	{
		$site = $this->makeSite( [
			'config/hooks.php' => "<?php\nadd_filter( 'response', function ( \$response, \$request ) {\n\t\$response->headers->set( 'X-Path', \$request->getPathInfo() );\n\treturn \$response;\n} );\n",
		], [], [ 'global' => true, 'expires' => 0 ] );

		// The first request caches the page; the second comes from the cache.
		$this->assertSame( '/about', $this->get( $site, '/about' )->headers->get( 'X-Path' ) );
		$this->assertSame( '/about', $this->get( $site, '/about' )->headers->get( 'X-Path' ) );
	}

	public function testContentClassAndSearchFilters(): void
	{
		$site = $this->makeSite( [
			'config/hooks.php' => <<<'PHP'
			<?php
			add_filter( 'entry.content', fn( $html, $entry ) => $html . '<p>Signed, ' . $entry->title() . '.</p>' );
			add_filter( 'post.class', fn( $classes ) => [ ...$classes, 'custom' ] );
			add_filter( 'search.entry', function ( $record, $entry ) {
				if ( 'About' === $entry->title() ) {
					return null;
				}

				return $record + [ 'extra' => 'yes' ];
			} );
			PHP,
		], [ 'supports' => [ 'search' => true ] ] );

		$this->boot( $site );

		$post = app( 'content.query' )->make( [ 'path' => '_posts', 'slug' => 'post-1' ] )->single();

		$this->assertStringEndsWith( '<p>Signed, Post 1.</p>', $post->content() );
		$this->assertStringContainsString( 'custom', post_class( [], $post ) );

		$entries = json_decode( $this->get( $site, '/search.json' )->getContent(), true )['entries'];
		$titles  = array_column( $entries, 'title' );

		$this->assertNotContains( 'About', $titles );
		$this->assertContains( 'Post 1', $titles );
		$this->assertSame( [ 'yes' ], array_unique( array_column( $entries, 'extra' ) ) );

		// The search text includes the filtered content.
		$post1 = $entries[ array_search( 'Post 1', $titles, true ) ];
		$this->assertStringContainsString( 'Signed, Post 1.', $post1['text'] );
	}

	public function testExportHooks(): void
	{
		$site = $this->makeSite( [
			'config/hooks.php' => <<<'PHP'
			<?php
			add_action( 'export.before', function ( $exporter ) {
				$GLOBALS['novaris_export_log'][] = 'before ' . basename( $exporter->path() );
			} );
			add_filter( 'export.paths', fn( $paths ) => [ ...$paths, 'search.json', '/about' ] );
			add_action( 'export.after', function ( $exported, $exporter ) {
				$GLOBALS['novaris_export_log'][] = 'after ' . count( $exported );
				file_put_contents( $exporter->path() . '/extra.txt', 'Written by a hook.' );
			} );
			PHP,
		], [ 'supports' => [ 'search' => false ] ] );

		$GLOBALS['novaris_export_log'] = [];

		$app      = $this->boot( $site );
		$exporter = new Exporter(
			$app->make( RoutingRouter::class ),
			$app->make( ContentTypes::class ),
			$app->make( ContentQuery::class ),
			$app->publicPath()
		);

		$exported = $exporter->export();

		$this->assertSame( [ 'before ' . basename( $app->publicPath() ), 'after ' . count( $exported ) ], $GLOBALS['novaris_export_log'] );
		$this->assertFileExists( $app->publicPath( 'extra.txt' ) );

		// A path with an extension is written as that file. Search is off,
		// so its route doesn't exist and the path is listed as skipped.
		$this->assertSame( [ '/search.json' => 404 ], $exporter->skipped() );
		$this->assertFileExists( $app->publicPath( 'about/index.html' ) );

		unset( $GLOBALS['novaris_export_log'] );
	}

	public function testChangingAHooksFileClearsCachedPages(): void
	{
		$site = $this->makeSite( [
			'config/hooks.php' => "<?php\n",
		], [], [ 'global' => true, 'expires' => 0 ] );

		// Make every site file older than the cached page.
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $site, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST ) as $item ) {
			touch( $item->getPathname(), time() - 120 );
		}

		$this->assertStringNotContainsString( 'Filtered', $this->get( $site, '/about' )->getContent() );

		file_put_contents( "{$site}/config/hooks.php", "<?php\nadd_filter( 'entry.content', fn( \$html ) => \$html . 'Filtered' );\n" );

		$this->assertStringContainsString( 'Filtered', $this->get( $site, '/about' )->getContent() );
	}
}
