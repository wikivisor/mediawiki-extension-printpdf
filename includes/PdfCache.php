<?php

namespace MediaWiki\Extension\PrintPdf;

use FilesystemIterator;
use MediaWiki\Logger\LoggerFactory;
use RuntimeException;
use UnexpectedValueException;

/**
 * Rendered PDFs on disk, and the locks that bound rendering.
 *
 * A PDF is stored as `<page id>-<revision id>-<key>.pdf`, where the key hashes everything the
 * rendering depends on. Publishing a PDF removes the page's other PDFs. A PDF older than the
 * expiry is rendered again, so dependencies the key can't see (images and fonts referenced by
 * CSS) catch up within that time; an occasional sweep removes expired PDFs and temporary files
 * of failed renders.
 *
 * Locks are flock()ed files in `locks/`:
 * - tickets: requests rendering or waiting at once, taken without waiting, so PDF requests
 *   can't hold more than renders + WAITERS PHP workers;
 * - one lock per page bucket, so requests for a page wait for one render instead of starting
 *   their own, and a page's PDFs are replaced one at a time;
 * - render slots, so at most that many Chromiums run at once.
 *
 * The directory must be dedicated to PrintPdf, owned by the PHP user and writable only by it.
 */
class PdfCache {

	/** Requests that may wait (for a page's render or a slot) besides the rendering ones */
	public const WAITERS = 4;

	/** Page buckets: lock files per cache, whatever the number of pages */
	private const PAGE_BUCKETS = 256;

	/** One publication in this many sweeps the directory */
	private const SWEEP_EVERY = 100;

	/** Seconds between attempts to take a lock */
	private const POLL = 0.2;

	/** Cached PDF names: page id, revision id, key */
	private const ENTRY = '/\A(\d+)-\d+-[0-9a-f]{64}\.pdf\z/';

	public function __construct(
		private readonly string $directory,
		private readonly int $renderSlots,
		private readonly int $expiryDays
	) {
	}

	/**
	 * Create the directory if needed and check that only the PHP user can write to it.
	 *
	 * @throws RuntimeException if it can't be created or others could change it
	 */
	public function ensureTrusted(): void {
		$locks = "{$this->directory}/locks";
		if ( !is_dir( $locks ) && !@mkdir( $locks, 0700, true ) && !is_dir( $locks ) ) {
			throw new RuntimeException( "can't create {$this->directory}" );
		}
		foreach ( [ $this->directory, $locks ] as $dir ) {
			clearstatcache( true, $dir );
			if ( is_link( $dir ) || ( fileperms( $dir ) & 0022 )
				|| ( function_exists( 'posix_geteuid' ) && fileowner( $dir ) !== posix_geteuid() )
			) {
				throw new RuntimeException( "$dir must be owned by the PHP user and writable only by it" );
			}
		}
	}

	/**
	 * The cached PDF, opened for reading, or null if it isn't cached, has expired or is broken.
	 *
	 * @return resource|null
	 */
	public function open( int $pageId, int $revisionId, string $key ) {
		$handle = @fopen( $this->path( $pageId, $revisionId, $key ), 'rb' );
		if ( $handle === false ) {
			return null;
		}
		$stat = fstat( $handle );
		if ( time() - $stat['mtime'] > $this->expiryDays * 86400 || fread( $handle, 5 ) !== '%PDF-' ) {
			fclose( $handle );
			return null;
		}
		rewind( $handle );
		return $handle;
	}

	/**
	 * Run $callback holding a ticket; there are renderSlots + WAITERS, taken without waiting.
	 *
	 * @throws PdfCacheBusy if all tickets are taken
	 */
	public function withTicket( callable $callback ): mixed {
		$tickets = array_map( static fn ( $i ) => "ticket-$i", range( 0, $this->slots() + self::WAITERS - 1 ) );
		return $this->withLock( $tickets, 0, $callback );
	}

	/**
	 * Run $callback holding the lock of the page's bucket.
	 *
	 * @throws PdfCacheBusy if it isn't free within $timeout seconds
	 */
	public function withPageLock( int $pageId, float $timeout, callable $callback ): mixed {
		return $this->withLock( [ 'page-' . ( $pageId % self::PAGE_BUCKETS ) ], $timeout, $callback );
	}

	/**
	 * Run $callback holding one of the render slots.
	 *
	 * @throws PdfCacheBusy if none is free within $timeout seconds
	 */
	public function withRenderSlot( float $timeout, callable $callback ): mixed {
		$slots = array_map( static fn ( $i ) => "slot-$i", range( 0, $this->slots() - 1 ) );
		return $this->withLock( $slots, $timeout, $callback );
	}

	/**
	 * A new temporary file in the cache directory, for a PDF being rendered.
	 */
	public function newTemporaryFile(): ?string {
		$path = tempnam( $this->directory, 'render-' );
		return $path === false ? null : $path;
	}

	/**
	 * Move a rendered PDF into the cache, then remove the page's other PDFs. Call it holding
	 * the page's lock.
	 *
	 * @return bool whether the PDF was published
	 */
	public function publish( string $temporaryFile, int $pageId, int $revisionId, string $key ): bool {
		$path = $this->path( $pageId, $revisionId, $key );
		if ( !rename( $temporaryFile, $path ) ) {
			return false;
		}
		foreach ( glob( "{$this->directory}/$pageId-*.pdf", GLOB_NOSORT ) ?: [] as $file ) {
			if ( $file !== $path && preg_match( self::ENTRY, basename( $file ), $m ) && (int)$m[1] === $pageId ) {
				@unlink( $file );
			}
		}
		if ( random_int( 1, self::SWEEP_EVERY ) === 1 ) {
			try {
				$this->sweep();
			} catch ( RuntimeException | UnexpectedValueException $e ) {
				// The PDF is published; cleanup is best-effort
				LoggerFactory::getInstance( 'PrintPdf' )->warning( 'Sweep failed: {message}', [ 'message' => $e->getMessage() ] );
			}
		}
		return true;
	}

	/**
	 * Remove expired PDFs and temporary files of failed renders (older than an hour).
	 */
	public function sweep(): void {
		$now = time();
		$cutoff = $now - $this->expiryDays * 86400;
		foreach ( new FilesystemIterator( $this->directory ) as $entry ) {
			$name = $entry->getFilename();
			$file = $entry->getPathname();
			if ( str_starts_with( $name, 'render-' ) ) {
				if ( $this->isOlderThan( $file, $now - 3600 ) ) {
					@unlink( $file );
				}
				continue;
			}
			if ( !preg_match( self::ENTRY, $name, $match ) || !$this->isOlderThan( $file, $cutoff ) ) {
				continue;
			}
			try {
				$this->withPageLock( (int)$match[1], 0, function () use ( $file, $cutoff ) {
					// A render may have replaced this path since the first check.
					if ( $this->isOlderThan( $file, $cutoff ) ) {
						@unlink( $file );
					}
				} );
			} catch ( PdfCacheBusy ) {
				// Leave active buckets for another sweep, including the publisher's bucket.
			}
		}
	}

	private function path( int $pageId, int $revisionId, string $key ): string {
		return "{$this->directory}/$pageId-$revisionId-$key.pdf";
	}

	private function slots(): int {
		return max( 1, $this->renderSlots );
	}

	private function isOlderThan( string $file, int $cutoff ): bool {
		clearstatcache( true, $file );
		$mtime = @filemtime( $file );
		return $mtime !== false && $mtime < $cutoff;
	}

	/**
	 * Take the first free lock of $names (retried until the timeout; 0: one attempt), run
	 * $callback, release the lock.
	 *
	 * @param string[] $names
	 * @param float $timeout
	 * @param callable():mixed $callback
	 * @return mixed the callback's result
	 * @throws PdfCacheBusy if all locks stay taken
	 * @throws RuntimeException if a lock file can't be opened or locked
	 */
	private function withLock( array $names, float $timeout, callable $callback ): mixed {
		$deadline = microtime( true ) + $timeout;
		while ( true ) {
			foreach ( $names as $name ) {
				$file = "{$this->directory}/locks/$name.lock";
				$handle = @fopen( $file, 'c' );
				if ( $handle === false ) {
					throw new RuntimeException( "can't open $file" );
				}
				if ( flock( $handle, LOCK_EX | LOCK_NB, $wouldBlock ) ) {
					try {
						return $callback();
					} finally {
						flock( $handle, LOCK_UN );
						fclose( $handle );
					}
				}
				fclose( $handle );
				if ( !$wouldBlock ) {
					throw new RuntimeException( "can't lock $file" );
				}
			}
			if ( microtime( true ) >= $deadline ) {
				throw new PdfCacheBusy( implode( ', ', $names ) );
			}
			usleep( (int)( self::POLL * 1e6 ) );
		}
	}
}
