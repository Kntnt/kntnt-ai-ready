<?php
/**
 * Plugin singleton — bootstrap and metadata access.
 *
 * Wires the plugin's components, holds the absolute path to the main plugin
 * file, and exposes the static helpers the Updater and other consumers need.
 * It boots the four content modules (Markdown, llms.txt, Link headers, Content
 * Signals) against the Core service graph.
 *
 * @package Kntnt\Ai_Ready
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace Kntnt\Ai_Ready;

use Kntnt\Ai_Ready\Core\Artifact\Artifact_Registry;
use Kntnt\Ai_Ready\Core\Cache\Cache_Version;
use Kntnt\Ai_Ready\Core\Cache\File_Store;
use Kntnt\Ai_Ready\Core\Cache\Serve_Router;
use Kntnt\Ai_Ready\Core\Cache\Single_Flight;
use Kntnt\Ai_Ready\Core\Content\Content_Matrix;
use Kntnt\Ai_Ready\Core\Content\Content_Settings;
use Kntnt\Ai_Ready\Core\Content\Exclusion_Settings;
use Kntnt\Ai_Ready\Core\Content\Exclusions;
use Kntnt\Ai_Ready\Core\Content\Exposure_Invalidation;
use Kntnt\Ai_Ready\Core\Core;
use Kntnt\Ai_Ready\Core\Eligibility;
use Kntnt\Ai_Ready\Core\Front_Matter;
use Kntnt\Ai_Ready\Core\Markdown_Alternate;
use Kntnt\Ai_Ready\Core\Http\Request_Factory;
use Kntnt\Ai_Ready\Core\Page_Markdown_Service;
use Kntnt\Ai_Ready\Core\Plugin_Logger;
use Kntnt\Ai_Ready\Core\Settings\Settings;
use Kntnt\Ai_Ready\Core\Site_Url;
use LogicException;

/**
 * Singleton entry point for the Kntnt AI Ready plugin.
 *
 * Constructed once by get_instance(); the constructor instantiates every
 * component in dependency order and registers its WordPress hooks, so the
 * constructor stays the single authoritative place to trace the hook graph.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * The sole instance of this class.
	 *
	 * @since 0.1.0
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Absolute path to the main plugin file (kntnt-ai-ready.php).
	 *
	 * Set once during bootstrap and consumed by get_plugin_file(),
	 * get_plugin_data(), get_slug(), and get_plugin_dir().
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private static string $plugin_file = '';

	/**
	 * Cached return value of get_plugin_data() / get_file_data().
	 *
	 * Populated lazily on the first call to get_plugin_data(). WordPress's
	 * get_plugin_data() returns a typed shape (mostly strings, Network as a
	 * bool); get_file_data() returns string[]. Both are accepted as
	 * array<mixed>.
	 *
	 * @since 0.1.0
	 *
	 * @var array<mixed>|null
	 */
	private static ?array $plugin_data = null;

	/**
	 * The Core service facade the feature modules are booted against.
	 *
	 * Built once in the constructor and consumed by serve_early(), which runs
	 * the early cache router before WordPress routing.
	 *
	 * @since 0.1.0
	 *
	 * @var Core
	 */
	private readonly Core $core;

	/**
	 * Returns (and on the first call, creates) the singleton instance.
	 *
	 * The first call must pass the absolute path to the main plugin file so the
	 * metadata helpers can work without globals. Subsequent calls ignore the
	 * argument and return the existing instance.
	 *
	 * @since 0.1.0
	 *
	 * @param string $plugin_file Absolute path to kntnt-ai-ready.php.
	 *                            Ignored on calls after the first.
	 * @return self
	 */
	public static function get_instance( string $plugin_file = '' ): self {

		// Return early when already bootstrapped.
		if ( self::$instance !== null ) {
			return self::$instance;
		}

		// Capture the plugin file path and initialise the singleton.
		self::$plugin_file = $plugin_file;
		self::$instance    = new self();

		return self::$instance;

	}

	/**
	 * Returns the absolute path to the main plugin file.
	 *
	 * Required by Updater::check_for_updates() to build the plugin slug path
	 * via plugin_basename().
	 *
	 * @since 0.1.0
	 *
	 * @return string Absolute path to kntnt-ai-ready.php.
	 */
	public static function get_plugin_file(): string {
		return self::$plugin_file;
	}

	/**
	 * Returns the parsed plugin header, cached after the first call.
	 *
	 * The array keys match what get_plugin_data() / get_file_data() return:
	 * 'Name', 'Version', 'PluginURI', 'Description', 'Author', 'AuthorURI',
	 * 'TextDomain', 'DomainPath', 'RequiresWP', 'RequiresPHP'. Required by
	 * Updater::check_for_updates() to read 'Version' and 'PluginURI'.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public static function get_plugin_data(): array {

		// Return the cached result to avoid repeated file reads.
		if ( self::$plugin_data !== null ) {
			return self::$plugin_data;
		}

		// Header map for the get_file_data() fallback used before the full
		// plugin API is loaded (e.g. on plugins_loaded).
		$default_headers = [
			'Name'        => 'Plugin Name',
			'PluginURI'   => 'Plugin URI',
			'Version'     => 'Version',
			'Description' => 'Description',
			'Author'      => 'Author',
			'AuthorURI'   => 'Author URI',
			'TextDomain'  => 'Text Domain',
			'DomainPath'  => 'Domain Path',
			'RequiresWP'  => 'Requires at least',
			'RequiresPHP' => 'Requires PHP',
		];

		// Prefer the WordPress function when available; fall back to
		// get_file_data() so the header is still readable outside admin
		// context. Translation is disabled to avoid triggering a just-in-time
		// textdomain load before `init`.
		if ( function_exists( 'get_plugin_data' ) ) {
			self::$plugin_data = get_plugin_data( self::$plugin_file, false, false );
		} else {
			self::$plugin_data = get_file_data( self::$plugin_file, $default_headers );
		}

		return self::$plugin_data;

	}

	/**
	 * Returns the plugin version from the plugin header.
	 *
	 * @since 0.1.0
	 *
	 * @return string The version string, or '' when the header is unreadable.
	 */
	public static function get_version(): string {
		$data = self::get_plugin_data();
		return isset( $data['Version'] ) && is_string( $data['Version'] ) ? $data['Version'] : '';
	}

	/**
	 * Returns the plugin slug derived from the main plugin filename.
	 *
	 * @since 0.1.0
	 *
	 * @return string The slug, e.g. 'kntnt-ai-ready'.
	 */
	public static function get_slug(): string {
		return basename( self::$plugin_file, '.php' );
	}

	/**
	 * Returns the absolute path to the plugin directory, with a trailing slash.
	 *
	 * @since 0.1.0
	 *
	 * @return string Absolute path to the plugin directory.
	 */
	public static function get_plugin_dir(): string {
		return plugin_dir_path( self::$plugin_file );
	}

	/**
	 * Cleans up on deactivation: rewrite rules and the file cache.
	 *
	 * Drops both modules' owned rewrite rules and clears the file cache
	 * (docs/adr/0007). Before wp_loaded the flush is deferred until WordPress has
	 * constructed WP_Rewrite and other owners have registered their rules. The
	 * settings option is preserved; only uninstall removes it (docs/spec §7).
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function deactivate(): void {

		// Remove both modules' in-memory entries before WordPress regenerates.
		Markdown\Request_Handler::unregister_rewrite_rules();
		Llms\Request_Handler::unregister_rewrite_rules();
		if ( did_action( 'wp_loaded' ) ) {
			flush_rewrite_rules();
		} else {
			add_action( 'wp_loaded', 'flush_rewrite_rules' );
		}

		// Clear the cached Markdown files; the settings option stays put.
		( new File_Store( static fn(): string => self::cache_dir() ) )->flush_all();

	}

	/**
	 * Wires the plugin's components and registers their WordPress hooks.
	 *
	 * Instantiated once by get_instance(). The Updater is wired here because
	 * GitHub-hosted self-updates are core infrastructure (see docs/adr/0003),
	 * not a content module. It then builds the Core service graph and boots the
	 * four feature modules in dependency order: the Markdown alternate, llms.txt,
	 * Link headers and Content Signals.
	 *
	 * @since 0.1.0
	 */
	private function __construct() {

		// Wire the GitHub-release update checker into the WordPress update
		// transient so installs can self-update from the project's releases.
		$updater = new Updater();
		add_filter( 'pre_set_site_transient_update_plugins', [ $updater, 'check_for_updates' ] );

		// Build the Core service graph — the shared services modules depend on
		// (docs/adr/0006). The cache base directory resolves lazily on first use,
		// so an ordinary HTML request pays nothing here. The TTL safety net is
		// filterable and bounds staleness from changes no hook catches.
		$logger = new Plugin_Logger( null, defined( 'WP_DEBUG' ) && WP_DEBUG );
		$settings = new Settings();
		$settings->register();
		$artifacts = new Artifact_Registry();
		$store = new File_Store( static fn(): string => self::cache_dir(), $logger );
		$ttl = apply_filters( 'kntnt_ai_ready_cache_ttl', WEEK_IN_SECONDS );
		$single_flight = new Single_Flight(
			$store,
			ttl: is_numeric( $ttl ) ? (int) $ttl : WEEK_IN_SECONDS,
			logger: $logger,
		);
		$router = new Serve_Router(
			$store,
			$artifacts,
			$logger,
			is_numeric( $ttl ) ? (int) $ttl : WEEK_IN_SECONDS,
			base_path: static fn(): string => rtrim( (string) wp_parse_url( Site_Url::home( '/' ), PHP_URL_PATH ), '/' ),
			cache_version: static fn(): int => ( new Cache_Version() )->current(),
			canonical_origin: static function (): string {
				$home = Site_Url::home( '/' );
				$scheme = wp_parse_url( $home, PHP_URL_SCHEME );
				$host   = wp_parse_url( $home, PHP_URL_HOST );
				$port   = wp_parse_url( $home, PHP_URL_PORT );
				return is_string( $scheme ) && is_string( $host )
					? $scheme . '://' . $host . ( is_int( $port ) ? ':' . $port : '' )
					: '';
			},
		);

		// The content-type matrix and the eligibility predicate are Core concepts
		// the modules contribute columns to and read their type sets from
		// (docs/spec/llms-txt.md §2). The matrix reads its saved cells from the
		// `content_types` slice of the single option.
		$matrix = new Content_Matrix( static fn(): array => self::content_types_option() );
		$exclusions = new Exclusions( static fn(): string => self::exclusion_patterns_option(), static fn(): string => Site_Url::home() );
		$eligibility = new Eligibility( $matrix, $exclusions );
		$markdown_alternate = new Markdown_Alternate();
		$publication_source = new \Kntnt\Ai_Ready\Core\Publication_Source(
			static fn(): Eligibility => new Eligibility(
				$matrix,
				new Exclusions( static fn(): string => self::exclusion_patterns_option(), static fn(): string => Site_Url::home() ),
			),
			$markdown_alternate,
		);
		$page_markdown = new Page_Markdown_Service( new Front_Matter(), $single_flight, $logger, publication_source: $publication_source );
		$this->core = new Core( $artifacts, $settings, $page_markdown, $logger, $store, $router, $matrix, $eligibility, $markdown_alternate, $single_flight );

		// Core owns the settings sections: the content-type matrix with the
		// clear-cache action beside it, and the path-exclusion patterns that curate
		// individual entries out of every artifact. Modules contribute only their
		// matrix columns.
		$content_settings = new Content_Settings( $matrix, $store, new Cache_Version( $store ) );
		$settings->register_section( $content_settings->section() );
		$content_settings->register();

		$exclusion_settings = new Exclusion_Settings();
		$settings->register_section( $exclusion_settings->section() );
		( new Exposure_Invalidation( $store, new Cache_Version( $store ) ) )->register();

		// Boot the feature modules against Core, in dependency order. The Markdown
		// module registers the `.md` column the llms columns depend on, so it boots
		// first; the llms module then contributes its columns and singletons.
		( new Markdown\Module() )->boot( $this->core );
		( new Llms\Module() )->boot( $this->core );
		( new Links\Module() )->boot( $this->core );
		( new Signals\Module() )->boot( $this->core );

	}

	/**
	 * Serves a cache-grade artifact from the file cache, as early as possible.
	 *
	 * Called from the main plugin file right after bootstrap — before WordPress
	 * routing — so a cache hit emits its headers and bytes and exits, skipping
	 * the WordPress lifecycle entirely (docs/adr/0007). On a miss it returns and
	 * WordPress proceeds; the matching provider then generates and serves lazily.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function serve_early(): void {
		$this->core->router()->serve( Request_Factory::from_globals() );
	}

	/**
	 * Returns the absolute path to the Core-owned artifact cache directory.
	 *
	 * The single source of truth for the cache location, shared by the file
	 * store, deactivation cleanup and uninstall (docs/adr/0007).
	 *
	 * @since 0.1.0
	 *
	 * @return string The cache directory path, without a trailing slash.
	 */
	public static function cache_dir(): string {

		// Resolve the uploads base, falling back to the content directory when
		// the uploads array is unavailable (e.g. very early in the lifecycle).
		$uploads = wp_upload_dir();
		$base = is_array( $uploads ) && isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] )
			? $uploads['basedir']
			: WP_CONTENT_DIR . '/uploads';

		return $base . '/kntnt-ai-ready-cache';

	}

	/**
	 * Reads the saved content-type matrix slice from the single option.
	 *
	 * The matrix lives under `content_types` in the `kntnt_ai_ready` option;
	 * an unsaved install returns an empty matrix so the column defaults apply
	 * (docs/spec/llms-txt.md §6).
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, mixed> The saved cells, or an empty matrix.
	 */
	private static function content_types_option(): array {

		// Resolve the option, then the namespaced slice, defaulting both to empty.
		$option = get_option( 'kntnt_ai_ready', [] );
		$slice = is_array( $option ) && isset( $option['content_types'] ) ? $option['content_types'] : [];

		// Keep only string-keyed entries (post-type slugs) so the matrix reader
		// receives a clean type => cells map.
		$matrix = [];
		foreach ( is_array( $slice ) ? $slice : [] as $type => $cells ) {
			if ( is_string( $type ) ) {
				$matrix[ $type ] = $cells;
			}
		}

		return $matrix;

	}

	/**
	 * Reads the saved path-exclusion patterns from the single option.
	 *
	 * The patterns live as newline-separated text under `exclusions.paths` in the
	 * `kntnt_ai_ready` option; an unsaved install returns an empty string so
	 * no path is excluded (pure zero-config).
	 *
	 * @since 0.5.0
	 *
	 * @return string The raw pattern text, or an empty string.
	 */
	private static function exclusion_patterns_option(): string {

		// Resolve the option, then the namespaced slice, defaulting both to empty.
		$option = get_option( 'kntnt_ai_ready', [] );
		$slice = is_array( $option ) && isset( $option[ Exclusion_Settings::SECTION_ID ] ) && is_array( $option[ Exclusion_Settings::SECTION_ID ] )
			? $option[ Exclusion_Settings::SECTION_ID ]
			: [];
		$value = $slice[ Exclusion_Settings::FIELD_KEY ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';

	}

	/**
	 * Prevents cloning of the singleton.
	 *
	 * @since 0.1.0
	 *
	 * @throws LogicException Always, because a singleton must not be cloned.
	 *
	 * @return void
	 */
	public function __clone() {
		throw new LogicException( 'Cannot clone a singleton.' );
	}

	/**
	 * Prevents unserialisation of the singleton.
	 *
	 * @since 0.1.0
	 *
	 * @throws LogicException Always, because a singleton must not be unserialised.
	 *
	 * @return void
	 */
	public function __wakeup() {
		throw new LogicException( 'Cannot unserialize a singleton.' );
	}

}
