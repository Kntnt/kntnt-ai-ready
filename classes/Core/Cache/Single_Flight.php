<?php
/**
 * The single-flight cache materialiser.
 *
 * Wraps a cache read/produce/write in a per-family advisory lock so concurrent
 * misses do not all generate the same artifact (docs/spec/llms-txt.md §3.3). It
 * is the stampede guard the per-page Markdown service and the O(site) llms
 * aggregates share — the aggregates are exactly where single-flight matters most.
 * Each installation has a stable lock per artifact kind, outside the cache tree so
 * locking never depends on the cache directory already existing.
 *
 * @package Kntnt\Ai_Ready
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace Kntnt\Ai_Ready\Core\Cache;

use Kntnt\Ai_Ready\Core\Artifact\Identity;
use Kntnt\Ai_Ready\Core\Logger;
use Kntnt\Ai_Ready\Core\Plugin_Logger;

/**
 * Holds a per-family lock around cache produce-and-write.
 *
 * @since 0.2.0
 */
final class Single_Flight {

	/**
	 * Shares held family inodes across re-entrant same-store objects.
	 *
	 * @since 0.5.2
	 *
	 * @var array<string, array{handle: resource, depth: int}>
	 */
	private static array $held = [];

	/**
	 * The directory the advisory lock files live in.
	 *
	 * @since 0.2.0
	 *
	 * @var string|null
	 */
	private ?string $lock_dir;

	/**
	 * Whether this instance owns (and may auto-create) the lock directory.
	 *
	 * True only when the default location is used; an injected lock_dir is used
	 * verbatim and never created, so a caller can still force a lock failure to
	 * preserve graceful degradation.
	 *
	 * @since 0.2.3
	 *
	 * @var bool
	 */
	private readonly bool $owns_lock_dir;

	/**
	 * Supplies the same controllable time boundary as the early router.
	 *
	 * @since 0.5.2
	 *
	 * @var \Closure(): int
	 */
	private readonly \Closure $clock;

	/**
	 * Binds the materialiser to its cache store and lock directory.
	 *
	 * @since 0.2.0
	 *
	 * @param Store                  $store    The cache store read and written through.
	 * @param string|null            $lock_dir The lock directory; defaults to a plugin-owned
	 *                                         subdirectory of the system temp dir.
	 * @param int                    $ttl      Maximum age in seconds; non-positive disables expiry.
	 * @param (callable(): int)|null $clock Returns current Unix time; defaults to time().
	 * @param Logger                 $logger Receives controlled lock-storage failures.
	 */
	public function __construct(
		private readonly Store $store,
		?string $lock_dir = null,
		private readonly int $ttl = 604800,
		?callable $clock = null,
		private readonly Logger $logger = new Plugin_Logger(),
	) {
		$this->owns_lock_dir = $lock_dir === null;
		$this->lock_dir = $lock_dir;
		$this->clock = $clock === null ? static fn(): int => time() : \Closure::fromCallable( $clock );
	}

	/**
	 * Returns valid bytes and whether their cache publication is available.
	 *
	 * Returns the cached bytes when present; otherwise holds its artifact family
	 * lock, re-checks the cache (a concurrent flight may have filled it),
	 * runs $produce, writes and returns — so concurrent misses do not all generate.
	 * Unavailable locking or a failed write returns persisted=false, even if an
	 * expired older file remains. Producer exceptions propagate without a write
	 * or a result; they are not cache availability failures.
	 *
	 * @since 0.2.0
	 *
	 * @param Identity              $identity The cache identity to materialise under.
	 * @param callable(): string    $produce The producer run on a confirmed miss.
	 * @param callable(): void|null $validate Fresh source validation before hits and publication.
	 * @return Materialisation Valid bytes and the independent persistence outcome.
	 * @throws \Throwable When the producer fails; no stale bytes are substituted.
	 */
	public function once( Identity $identity, callable $produce, ?callable $validate = null ): Materialisation {

		// Capture the epoch before waiting, reading a hit or invoking producers.
		$barrier = $this->store->publication();
		$generation = $barrier->current();
		if ( $validate !== null ) {
			$validate();
		}

		// Serve an existing cache file without producing.
		$cached = $this->read_fresh( $identity );
		if ( $cached !== null ) {
			return $barrier->publish(
				$generation,
				static fn(): Materialisation => new Materialisation( $cached, true ),
			);
		}

		// Single-flight: hold the lock, re-check, then produce and store.
		$lock = $this->acquire_lock( $identity );
		try {

			// Recheck fresh policy and cache after the family lock has been acquired.
			if ( $validate !== null ) {
				$validate();
			}
			$cached = $this->read_fresh( $identity );
			if ( $cached !== null ) {
				return $barrier->publish(
					$generation,
					static fn(): Materialisation => new Materialisation( $cached, true ),
				);
			}

			// Produce outside the publication barrier, then verify current work.
			$barrier->publish( $generation, static fn(): null => null );
			$bytes = $produce();
			if ( $validate !== null ) {
				$validate();
			}

			// Publish atomically only while the captured generation is still valid.
			return $barrier->publish(
				$generation,
				fn(): Materialisation => new Materialisation(
					$bytes,
					$lock !== null && $this->store->write( $identity, $bytes ),
				),
			);

		} finally {
			$this->release_lock( $lock );
		}

	}

	/**
	 * Produces uncached bytes under the same revocation contract as once().
	 *
	 * @since 0.5.2
	 *
	 * @param callable(): string $produce  The uncached public renderer.
	 * @param callable(): void   $validate Checks fresh source eligibility and identity.
	 * @return string Current public bytes.
	 * @throws \DomainException When the work is obsolete or publication is refused.
	 */
	public function uncached( callable $produce, callable $validate ): string {
		$barrier = $this->store->publication();
		$generation = $barrier->current();
		$validate();
		$bytes = $produce();
		$validate();
		return $barrier->publish( $generation, static fn(): string => $bytes );
	}

	/**
	 * Reads only files within the same lifetime enforced by the early router.
	 *
	 * @since 0.5.2
	 *
	 * @param Identity $identity The cache identity.
	 * @return string|null The fresh bytes, or null on a miss or expiry.
	 */
	private function read_fresh( Identity $identity ): ?string {
		$path = $this->store->path_for( $identity );
		clearstatcache( true, $path );
		if ( $this->ttl > 0 && is_file( $path ) && ( $this->clock )() - (int) filemtime( $path ) > $this->ttl ) {
			return null;
		}
		return $this->store->read( $identity );
	}

	/**
	 * Acquires a per-family advisory lock for single-flight generation.
	 *
	 * @since 0.2.0
	 *
	 * @param Identity $identity The identity being generated.
	 * @return string|null The held family path, or null when locking is unavailable.
	 */
	private function acquire_lock( Identity $identity ): ?string {

		// Resolve the installation namespace lazily; HTML requests never need it.
		$namespace = hash( 'sha256', $this->store->base_dir() );
		$this->lock_dir ??= sys_get_temp_dir() . '/kntnt-ai-ready-locks-' . $namespace;

		// Ensure the plugin-owned lock directory exists; an injected dir is used as-is.
		if ( $this->owns_lock_dir && ! is_dir( $this->lock_dir ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable lock storage is logged and uses uncached bytes.
			if ( ! @mkdir( $this->lock_dir, 0700, true ) && ! is_dir( $this->lock_dir ) ) {
				return $this->lock_failed( 'mkdir', $this->lock_dir );
			}
		}

		// Keep one stable inode per store and kind, independent of keys or versions.
		$family = hash( 'sha256', $this->store->base_dir() . "\0" . $identity->kind );
		$path = $this->lock_dir . '/kntnt-ai-ready-' . $family . '.lock';
		if ( isset( self::$held[ $path ] ) ) {
			++self::$held[ $path ]['depth'];
			return $path;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable lock storage is logged and uses uncached bytes.
		$handle = @fopen( $path, 'c' );
		if ( $handle === false ) {
			return $this->lock_failed( 'open', $path );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a stream may open while its backend cannot provide flock.
		if ( ! @flock( $handle, LOCK_EX ) ) {
			fclose( $handle );
			return $this->lock_failed( 'flock', $path );
		}
		self::$held[ $path ] = [
			'handle' => $handle,
			'depth' => 1,
		];

		return $path;

	}

	/**
	 * Releases a lock acquired by acquire_lock().
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $path The held family path, or null.
	 * @return void
	 */
	private function release_lock( ?string $path ): void {

		// Nothing to release when locking was unavailable.
		if ( $path === null ) {
			return;
		}
		$held = self::$held[ $path ];
		if ( --$held['depth'] > 0 ) {
			self::$held[ $path ] = $held;
			return;
		}
		$handle = $held['handle'];
		unset( self::$held[ $path ] );
		flock( $handle, LOCK_UN );
		fclose( $handle );

	}

	/**
	 * Reports missing exclusion without claiming ownership or persistence.
	 *
	 * @since 0.5.2
	 *
	 * @param string $operation The failed lock operation.
	 * @param string $path      The affected coordination path.
	 * @return null Allows validated uncached generation only.
	 */
	private function lock_failed( string $operation, string $path ): null {
		$this->logger->warning(
			'Single-flight lock unavailable',
			[
				'operation' => $operation,
				'path' => $path,
			]
		);
		return null;
	}

}
