<?php
/**
 * Playground end-to-end boot assertion.
 *
 * Runs inside WordPress Playground (WASM PHP 8.4) after the plugin has been
 * activated. It loads WordPress, verifies the plugin booted cleanly, and prints
 * a sentinel that the smoke-test harness greps for. Any failure throws, so the
 * Playground run exits non-zero. This file lives under tests/ and is never
 * shipped in the release zip.
 *
 * @package Tests\Integration
 * @since   0.1.0
 */

declare(strict_types=1);

require_once '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$plugin = 'kntnt-ai-ready/kntnt-ai-ready.php';

// Exercise the minimum supported major/minor, rather than a newer runtime.
if ( PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 4 ) {
	throw new RuntimeException( 'Expected actual PHP 8.4, got ' . PHP_VERSION );
}

// Activation must have succeeded — a fatal during load would leave it inactive.
if (!is_plugin_active($plugin)) {
    throw new RuntimeException('Plugin is not active after activation.');
}

// The autoloader must resolve the plugin's own namespace.
if (!class_exists(Kntnt\Ai_Ready\Plugin::class)) {
    throw new RuntimeException('Kntnt\\Ai_Ready\\Plugin did not autoload.');
}

// The singleton must expose the header version, proving the bootstrap ran.
// Compare against the header read independently rather than a hardcoded
// literal, so a version bump never breaks this assertion.
$expected = get_plugin_data(WP_PLUGIN_DIR . '/' . $plugin, false, false)['Version'];
$version = Kntnt\Ai_Ready\Plugin::get_version();
if ($version === '' || $version !== $expected) {
    throw new RuntimeException("Plugin version mismatch: get_version()='{$version}', header='{$expected}'");
}

// Reaching this line means every check above passed. The harness treats a
// zero exit code as the authoritative success signal (any failed check throws
// and makes the Playground run exit non-zero); this echo is for human readers
// of a verbose run. STDERR is intentionally not used — it is a CLI-only
// constant and is undefined in Playground's web SAPI.
echo 'KNTNT_AI_READY_BOOT_OK PHP ' . PHP_VERSION . "\n";
