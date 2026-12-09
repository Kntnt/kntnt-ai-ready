<?php
/**
 * GitHub-based plugin update checker.
 *
 * Hooks into the WordPress update transient to check for new releases on the
 * plugin's GitHub repository and present them in the admin UI. The target
 * repository is derived from the Plugin URI header, so this class is pointed at
 * Kntnt/kntnt-ai-ready without any hard-coded slug (see docs/adr/0003 and
 * docs/adr/0013 — the release asset is identified by content type, not name).
 *
 * @package Kntnt\Ai_Ready
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace Kntnt\Ai_Ready;

/**
 * Handles checking for plugin updates from GitHub.
 *
 * Compares the installed version with the latest release tag on the GitHub
 * repository named by the Plugin URI header, and advertises the release's ZIP
 * asset as the update package when a newer version exists.
 *
 * @since 0.1.0
 */
final class Updater {

	/**
	 * Checks for new plugin releases on GitHub.
	 *
	 * This is the callback for 'pre_set_site_transient_update_plugins'. It
	 * compares the installed version with the latest release tag on GitHub.
	 *
	 * The parameter type is intentionally `mixed` rather than `\stdClass`: the
	 * filter fires from `set_site_transient()` with whatever the caller passed,
	 * and although core always passes a stdClass for the update_plugins
	 * transient, third-party code can legitimately call
	 * `set_site_transient( 'update_plugins', false )` to clear it. A narrower
	 * signature would throw a fatal TypeError in that case.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $transient The update transient passed by the filter.
	 *                          Normally a stdClass; possibly false during a reset.
	 * @return mixed The (potentially modified) transient.
	 */
	public function check_for_updates( mixed $transient ): mixed {

		// Pass non-object payloads straight through — only stdClass values have
		// the structure this updater expects to mutate.
		if ( ! ( $transient instanceof \stdClass ) ) {
			return $transient;
		}

		// If WordPress hasn't checked recently, don't check again.
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		// Read the plugin header and extract the GitHub repository slug.
		$plugin_data = Plugin::get_plugin_data();
		$github_uri  = $this->str_field( $plugin_data, 'PluginURI' );
		$github_repo = $this->get_github_repo_from_uri( $github_uri );
		if ( $github_repo === null ) {
			return $transient;
		}

		// Fetch the latest release information from the GitHub API.
		$latest_release = $this->get_latest_github_release( $github_repo );
		if ( $latest_release === null ) {
			return $transient;
		}

		// Bail when the installed version is already current or newer.
		$current_version = $this->str_field( $plugin_data, 'Version' );
		$latest_version  = ltrim( $this->str_field( $latest_release, 'tag_name' ), 'v' );
		if ( ! version_compare( $current_version, $latest_version, '<' ) ) {
			return $transient;
		}

		// Bail when no ZIP asset is attached to the release.
		$package_url = $this->find_zip_asset_url( $latest_release );
		if ( $package_url === null ) {
			return $transient;
		}

		// Build the update record from the plugin header and release data.
		$plugin_slug_path = plugin_basename( Plugin::get_plugin_file() );
		$req_wp           = $this->str_field( $plugin_data, 'RequiresWP' );
		$requires_wp      = $req_wp !== '' ? $req_wp : get_bloginfo( 'version' );
		$update_info              = new \stdClass();
		$update_info->slug        = dirname( $plugin_slug_path );
		$update_info->plugin      = $plugin_slug_path;
		$update_info->new_version = $latest_version;
		$update_info->url         = $this->str_field( $latest_release, 'html_url' );
		$update_info->package     = $package_url;
		$update_info->tested      = $requires_wp;

		// Inject the update record into the transient's response array.
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = [];
		}
		$transient->response[ $plugin_slug_path ] = $update_info;

		return $transient;

	}

	/**
	 * Fetches the latest release data from the GitHub API.
	 *
	 * Returns an associative array on success so callers can access fields
	 * without triggering static-analysis property errors on stdClass. The
	 * response is cached in a site transient to avoid hammering the GitHub
	 * API on every update check (60 req/hr unauthenticated rate limit).
	 *
	 * @since 0.1.0
	 *
	 * @param string $repo The repository name in 'user/repo' format.
	 * @return array<mixed>|null Release data on success, null on failure.
	 */
	private function get_latest_github_release( string $repo ): ?array {

		// Serve from the site transient when a previously decoded response exists.
		$cached = get_site_transient( 'kntnt_ai_ready_update_check' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// Fetch the latest release from the GitHub REST API.
		$request_uri = "https://api.github.com/repos/{$repo}/releases/latest";
		$response    = wp_remote_get( $request_uri );

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}

		// Decode as an associative array so static analysis can reason about it.
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) || ! isset( $decoded['tag_name'], $decoded['assets'] ) ) {
			return null;
		}

		// Cache only successful decodes; failures are not worth caching.
		$filtered = apply_filters( 'kntnt_ai_ready_update_check_ttl', 6 * HOUR_IN_SECONDS );
		$ttl      = max( 1, is_int( $filtered ) ? $filtered : 6 * HOUR_IN_SECONDS );
		set_site_transient( 'kntnt_ai_ready_update_check', $decoded, $ttl );

		return $decoded;

	}

	/**
	 * Locates the first ZIP asset URL in a release's asset list.
	 *
	 * Returns null when no ZIP asset is attached, or when the asset's download
	 * host is not in the GitHub allowlist (github.com /
	 * objects.githubusercontent.com) — the Updater then skips advertising the
	 * update rather than offering a broken or untrusted package URL. The match
	 * is by content type, not filename, so the version-less asset name
	 * (docs/adr/0013) stays compatible with self-update.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $release Decoded GitHub release data.
	 * @return string|null The download URL of the first ZIP asset, or null.
	 */
	private function find_zip_asset_url( array $release ): ?string {

		// Walk the assets array looking for the first application/zip entry.
		if ( empty( $release['assets'] ) || ! is_array( $release['assets'] ) ) {
			return null;
		}

		// Allowlisted GitHub download hosts; anything else is rejected.
		$allowed_hosts = [ 'github.com', 'objects.githubusercontent.com' ];

		foreach ( $release['assets'] as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}
			$is_zip = isset( $asset['content_type'] ) && $asset['content_type'] === 'application/zip';
			if ( ! $is_zip ) {
				continue;
			}
			$url  = $asset['browser_download_url'] ?? null;
			$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;
			if ( is_string( $host ) && in_array( $host, $allowed_hosts, true ) ) {
				return $url;
			}
		}

		return null;

	}

	/**
	 * Parses the GitHub repository slug from a URI.
	 *
	 * Extracts the 'user/repo' part from a full GitHub URL such as
	 * 'https://github.com/user/repo'.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uri The full GitHub Plugin URI from the plugin header.
	 * @return string|null The 'user/repo' slug on success, or null if invalid.
	 */
	private function get_github_repo_from_uri( string $uri ): ?string {

		// Reject non-GitHub URIs quickly.
		if ( $uri === '' || ! str_contains( $uri, 'github.com' ) ) {
			return null;
		}

		// Extract the path component and split it into owner/repo segments.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || $path === '' ) {
			return null;
		}

		$parts = explode( '/', trim( $path, '/' ) );
		if ( count( $parts ) >= 2 ) {
			return "{$parts[0]}/{$parts[1]}";
		}

		return null;

	}

	/**
	 * Safely reads a string field from a mixed-typed array.
	 *
	 * Returns an empty string when the field is absent or not a string, so
	 * callers can inline the call without a ternary ladder.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $data The source array.
	 * @param string       $key  The key to look up.
	 * @return string The string value, or '' if missing or non-string.
	 */
	private function str_field( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

}
