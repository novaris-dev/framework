# Novaris Framework

Novaris is a lightweight PHP framework designed to provide the core foundation for building flat-file, content-driven websites and applications.

It provides the underlying architecture for the **Novaris Content Management System (CMS)**, including content management, routing, caching, configuration, templates, service providers, dependency injection, and other tools needed to build dynamic websites without requiring a traditional database.

## Requirements

- PHP 8.1 or higher
- Composer

PHP 8.2 or newer is recommended for development.

## Installation

Install Novaris using Composer:

```bash
composer require novaris-dev/framework
```

## Content folder

A site's content and media live in its `user/` folder, in `user/content` and `user/media`.

To use another folder for a while, such as a clone of [theme-test-data](https://github.com/novaris-dev/theme-test-data) when testing a theme, add `NOVARIS_USER_PATH` to the site's `.env`:

```
NOVARIS_USER_PATH=../theme-test-data
```

The folder needs `content` and `media` folders, like `user/`. A relative path is relative to the site root. Remove the line to go back to the site's own `user/` folder.

Content links to images as `/user/media/...`, and Novaris rewrites those links to wherever the folder is:

- **A folder inside the site**, such as `NOVARIS_USER_PATH="theme-test-data"`: images link to `/theme-test-data/media/...`, so the web server serves them directly. Nothing else to set up.
- **A folder outside the site**, such as `../theme-test-data`: images keep their `/user/media/...` links and Novaris serves them, which works with servers that send missing files to `index.php`. PHP's built-in server doesn't, so use `vendor/bin/novaris serve` with it.

Resized images are saved next to the originals, so they are written into that folder.

### Serving media safely

An SVG can contain a script, and if someone opens the file directly, the script runs as part of your site. The same goes for HTML and XML files. When Novaris serves a media file itself, it sends headers that stop this: `X-Content-Type-Options: nosniff` on every file and, on SVG, HTML and XML files, a `Content-Security-Policy` with `sandbox`. SVGs still show, inline and in `<img>` tags. Only their scripts are blocked.

Most of the time the web server serves `/user/media` directly, without Novaris, so add the same headers there. With nginx, in the site's `server` block:

```nginx
location ~* ^/user/media/.+\.svgz$ {
    add_header Content-Encoding "gzip" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox" always;
}

location ~* ^/user/media/.+\.(svg|html?|xhtml|xml)$ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox" always;
}
```

The `.svgz` block comes first, because nginx uses the first matching one. It tells the browser that the file is gzipped, which it needs to show it.

nginx drops `add_header` lines from the `server` block inside a `location` that has its own, so repeat any you rely on, such as `Strict-Transport-Security`, in it.

With Apache and `mod_headers`, in the site's `.htaccess` (the last two lines let browsers show gzipped `.svgz` files):

```apache
<If "%{REQUEST_URI} =~ m#^/user/media/.+\.(svgz?|html?|xhtml|xml)$#i">
    Header always set X-Content-Type-Options "nosniff"
    Header always set Content-Security-Policy "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox"
</If>

AddType image/svg+xml .svgz
AddEncoding gzip .svgz
```

If `NOVARIS_USER_PATH` points at a folder inside the site, use its media path, such as `/theme-test-data/media/`, instead of `/user/media/`. Static exports copy media to `user/media`, so set the same headers on the static host if it lets you.

## Search

Novaris can build a search index that themes search in the browser, so search works the same on live sites and static exports. Turn it on in `config/app.php`, under `supports`:

```php
'supports' => [
    'search' => true,                  // or [ 'length' => 5000 ]
],
```

A theme can turn it on in its own `config/app.php`, and a site can turn it off with `'search' => false`.

With search on:

- **`/search.json`** lists every public post and page: its `title`, `url`, content `type`, `date`, `terms` (such as categories), a short `excerpt`, and its `text` as plain text, without Markdown or HTML. Hidden entries (`visibility: hidden`), private content types and private `_` folders are left out, and so are taxonomies such as categories. `length` sets the most characters of text per entry (default 5000).
- **`/search`** is a page for the results. It uses the theme's `search` template, or the `page` template if there isn't one, and `is_search()` is true on it.
- **`novaris export`** writes both, as `search.json` and `search/index.html`, with URLs for the exported site.

A content type can be left out, or a taxonomy added, with its `search` option in `config/content.php`:

```php
'post' => [ 'path' => '_posts', 'search' => false ],
```

Themes show the search box and results. These functions in `Novaris\Theme\Site` help:

| Function | Returns |
|----------|---------|
| `search_enabled()` | Whether search is on |
| `search_url( $query = '' )` | The search page URL, such as `/search?q=gallery` |
| `search_index_url()` | The URL of `search.json`, for the theme's script to load |
| `search_query()` | The `?q=` query on live sites, for filling in the search box. Static exports have no request, so scripts should read the query from the address |

## Embeds

With embeds on, a link on its own line in Markdown becomes an embed:

```markdown
Some text.

https://www.youtube.com/watch?v=dQw4w9WgXcQ

https://vimeo.com/76979871

/user/media/clip.mp4
```

- **YouTube** (`youtube.com/watch`, `youtu.be`, `/shorts/`, `/live/`, `/embed/`, with a `t=` start time) and **Vimeo** (including unlisted and channel links) become videos.
- **Video and audio files** (`.mp4`, `.webm`, `.ogv`, `.mov`, `.mp3`, `.m4a`, `.ogg`, `.wav`, `.flac`, `.opus`) get a `<video>` or `<audio>` player.

Nothing is fetched from the internet while building the page, so embeds work the same on live sites and static exports. Links inside a sentence, links with their own text (`[My video](…)`), and links to anything else stay links.

Turn embeds on in `config/app.php`, under `supports`:

```php
'supports' => [
    'embeds' => true,   // or [ 'click_to_load' => true, 'privacy' => true ]
],
```

- **`click_to_load`** (default `true`): YouTube and Vimeo show a play button, with the video's thumbnail for YouTube, and the theme's script swaps in the real player when it's clicked (`.embed__play[data-embed-src]`). The provider's scripts only load for people who play the video, and without the script the play button is a link to the video. Set it to `false` to put the player in the page straight away, as a lazy-loaded iframe, with no script needed.
- **`privacy`** (default `true`): YouTube players use youtube-nocookie.com and Vimeo players use `dnt=1`.

Embeds render as `<figure class="embed embed--youtube">` (or `--vimeo`, `--video`, `--audio`), with the player inside `.embed__frame`. Themes style them, usually as a 16:9 box.

## Feeds and sitemaps

Content types with `'feed' => true` in `config/content.php` get an RSS feed (such as `/blog/feed`) and an Atom feed (`/blog/feed/atom`). With `'sitemap' => true` in `config/app.php`, `/sitemap` lists a sitemap for each public content type, such as `/sitemap/post` and `/sitemap/page`.

The framework renders them with its own templates in `resources/views` (`feed/rss.php`, `feed/atom.php`, `sitemap.php` and `sitemap-index.php`). A theme can replace any of them with a template of the same name, or with `feed.php` for both feed formats.

`novaris export` writes them as `.xml` files, such as `blog/feed.xml` and `sitemap/post.xml`, so static hosts serve them as XML, and points links to them at those files.

## Post formats

A post format lets a theme show some posts differently, as in ClassicPress: a quote post can show just the quote, a link post can link straight to the page it's about, and so on. A post sets its format in its front matter:

```yaml
format: quote
```

The formats are `aside`, `audio`, `chat`, `gallery`, `image`, `link`, `quote`, `status` and `video`. A theme lists the ones it supports in its `config/app.php`:

```php
'supports' => [
    'post-formats' => [ 'aside', 'link', 'quote' ],   // or true for all
],
```

A post whose format the theme doesn't support, or that has none, is `standard`.

In templates:

- `$entry->format()` returns the format, and `$entry->hasFormat( 'quote' )` checks it.
- `post_class( [], $entry )` adds a `format-quote` class.
- Single posts use a `single-post-quote` or `single-format-quote` template if the theme has one.
- For lists, `$engine->each( 'entry', $entries, 'entry', fn( $entry ) => $entry->formatHierarchy( 'collection' ) )` uses `entry/collection-quote.php` for quote posts and `entry/collection.php` for the rest.

## Hooks

Hooks let a theme or site add to the framework without changing it, with actions and filters as in ClassicPress:

- An **action** runs your code at a moment, such as after an export.
- A **filter** passes a value through your code, which returns it, changed or not.

Add them in a `config/hooks.php` file. Novaris loads the parent theme's, then the theme's, then the site's, after everything else has booted. The file is optional, and themes already include their `config` folder in their package:

```php
<?php
// Add a class to every entry.
add_filter( 'post.class', fn( $classes ) => [ ...$classes, 'has-hooks' ] );

// Write an extra file after every export.
add_action( 'export.after', function ( $exported, $exporter ) {
    file_put_contents( $exporter->path() . '/humans.txt', 'Made with Novaris.' );
} );
```

The functions are `add_action()`, `add_filter()`, `remove_action()`, `remove_filter()`, `has_action()`, `has_filter()`, `do_action()`, `apply_filters()`, `did_action()` and `current_hook()`. A priority, the third argument (default 10), sets the order: lower numbers run first. Your callback gets every argument the hook passes, up to as many as it accepts. Built-in PHP functions such as `trim` get only the first.

Use closures, or check `function_exists()` before declaring a named function, since a file can be loaded more than once in one process, such as in tests. Editing a `config/hooks.php` file clears the full-page cache, like any other config file.

### Built-in hooks

| Hook | Type | Arguments | Runs |
|------|------|-----------|------|
| `app.booted` | action | `$app` | After the application boots and the `config/hooks.php` files load |
| `response` | filter | `$response`, `$request` | On every response before it's sent, cached pages included. Return the Symfony `Response` |
| `entry.content` | filter | `$html`, `$entry` | When an entry's content is read, so it changes the page, excerpts, feeds and search |
| `post.class` | filter | `$classes`, `$entry` | In `post_class()`, with the array of classes |
| `search.entry` | filter | `$record`, `$entry` | For each entry in `/search.json`. Return `null` to leave the entry out |
| `export.before` | action | `$exporter` | When `novaris export` starts, after the export folder is ready |
| `export.paths` | filter | `$paths`, `$exporter` | Extra paths to export. A path with an extension, such as `/feed.json`, is written as that file |
| `export.after` | action | `$exported`, `$exporter` | When the export has finished. `$exporter->path()` is the export folder |

Themes can add their own, such as `<?php do_action( 'theme.footer' ); ?>` in a template.

## Themes

A site picks its theme in `config/app.php`:

```php
'theme' => 'amicable',             // installs from novaris-dev/amicable
'theme' => 'someone/their-theme',  // installs from any GitHub user or organization
```

A missing theme is downloaded from the repository's latest GitHub release into `themes/{slug}`.

### theme.json

Every theme has a `theme.json` at its root:

```json
{
    "$schema": "https://raw.githubusercontent.com/novaris-dev/framework/develop/schemas/theme.schema.json",
    "name": "Amicable",
    "slug": "amicable",
    "version": "0.2.0",
    "repository": "novaris-dev/amicable"
}
```

| Field | Required | Description |
|---|---|---|
| `name` | Yes | Theme name shown to people. |
| `slug` | Yes | Folder name. Must match the GitHub repository name. |
| `version` | Yes | Version without a leading `v`, such as `1.0.0`. |
| `repository` | For updates | GitHub repository updates come from, as `owner/slug`. |
| `parent` | No | Parent theme, as `slug` or `owner/slug`. |

Theme features, such as featured images and custom headers, are configured in `config/app.php` under `supports`, not in `theme.json`.

The `$schema` line is optional. It gives editors such as VS Code autocomplete and warnings for missing or misspelled fields. This file is not the WordPress `theme.json` format.

To be installable, a theme's GitHub release needs an attached zip named `{slug}.{version}.zip`, such as `amicable.0.2.0.zip`, containing the theme folder and its `theme.json`.
