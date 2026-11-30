<?php

/**
 * A batch of URLs to hand to the Cloudflare purge API, expanded over the
 * configured extra hosts, de-duplicated, split at the per-call cap into what
 * is sent now and what is queued, and split into API-sized chunks.
 *
 * This class is deliberately free of MediaWiki dependencies so that the
 * fan-out arithmetic — the part that decides how many requests a single edit
 * can turn into — can be tested in isolation.
 */
class CloudflarePurgeUrlSet {

	/**
	 * Ceiling on the URLs one purge call sends at once. What is over it is
	 * returned as job-sized batches (getDeferredBatches()), never discarded.
	 *
	 * MediaWiki hands us at most $wgUpdateRowsPerQuery (100) pages per leaf
	 * HTMLCacheUpdateJob — $wgUpdateRowsPerJob (300) is the partition *range*
	 * BacklinkJobUtils::partitionBacklinkJob() covers, not the number of
	 * titles a leaf job carries — one URL each, multiplied by (1 + extra
	 * hosts). With one extra host that is 200 URLs. The default therefore
	 * never binds in normal operation. It binds on a caller that hands over
	 * an unbounded list — maintenance/purgeList.php sends everything it reads
	 * as one call — and there it paces the purge through the job queue
	 * instead of sending thousands of requests from one process
	 * (kolzchut/kz-infrastructure#2888).
	 */
	public const DEFAULT_MAX_URLS = 1000;

	/**
	 * URLs per API request. Cloudflare caps single-file purge at 100
	 * operations per request on Free/Pro/Business; the 500 figure applies to
	 * Enterprise single-file purge only — purge by hostname, tag or prefix is
	 * capped at 100 per request on every plan.
	 */
	public const DEFAULT_URLS_PER_REQUEST = 100;

	/** @var string[][] */
	private $chunks;

	/** @var int */
	private $count;

	/** @var string[][] */
	private $deferred;

	/**
	 * @param string[][] $chunks
	 * @param int $count
	 * @param string[][] $deferred
	 */
	private function __construct( array $chunks, int $count, array $deferred ) {
		$this->chunks = $chunks;
		$this->count = $count;
		$this->deferred = $deferred;
	}

	/**
	 * Pull the URLs out of a batch of 'cdn-url-purges' events.
	 *
	 * Kept here, next to the rest of the URL handling, so the shape of the
	 * event payload MediaWiki broadcasts can be asserted without a wiki.
	 *
	 * @param array[] $events List of [ 'url' => string, 'timestamp' => float ]
	 * @return string[]
	 */
	public static function urlsFromEvents( array $events ): array {
		$urls = [];
		foreach ( $events as $event ) {
			if ( is_array( $event ) && isset( $event['url'] ) && is_string( $event['url'] ) ) {
				$urls[] = $event['url'];
			}
		}

		return $urls;
	}

	/**
	 * Expand, de-duplicate and split a list of URLs.
	 *
	 * Expanded URLs are grouped by everything but their host: scheme, path
	 * and query. Such a group is closed under the extra-host expansion, since
	 * expanding any member yields only members, and the first URL to bring a
	 * group in brought all of its extra-host variants with it. The split
	 * keeps groups whole, and that is what stops a queued batch from being
	 * queued again: a CdnPurgeJob's URLs come back through this method on
	 * the job runner, expand to exactly themselves, and so arrive no larger
	 * than the batch was. Each batch holds at most min( $urlsPerRequest,
	 * $maxUrls ) URLs, so it is under the cap and is sent as one request.
	 *
	 * A single group bigger than that (an extra-host list longer than the
	 * cap) goes whole into the immediate set or into a batch of its own,
	 * which re-expands to that same one group, is sent at once, and defers
	 * nothing. Either way no URL is queued twice by its own job.
	 *
	 * @param string[] $urls Absolute URLs
	 * @param string[] $extraHosts Additional hostnames serving the same paths
	 * @param int $maxUrls Ceiling on the URLs sent at once; 0 or less means
	 *   no ceiling
	 * @param int $urlsPerRequest URLs per API request, and per deferred
	 *   batch; clamped to at least 1
	 * @return self
	 */
	public static function fromUrls(
		array $urls,
		array $extraHosts = [],
		int $maxUrls = self::DEFAULT_MAX_URLS,
		int $urlsPerRequest = self::DEFAULT_URLS_PER_REQUEST
	): self {
		$hosts = [];
		foreach ( $extraHosts as $host ) {
			$host = trim( (string)$host );
			if ( $host !== '' ) {
				$hosts[] = $host;
			}
		}

		/** @var string[][] $groups Expanded URLs keyed by scheme, path and query */
		$groups = [];
		$seen = [];
		foreach ( $urls as $url ) {
			if ( !is_string( $url ) ) {
				continue;
			}
			$url = trim( $url );
			if ( $url === '' ) {
				continue;
			}
			$parsed = parse_url( $url );
			if ( !is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
				// Cloudflare only accepts absolute URLs; a relative or
				// malformed one would fail the whole request.
				continue;
			}
			$tail = ( $parsed['path'] ?? '' );
			if ( isset( $parsed['query'] ) ) {
				$tail .= '?' . $parsed['query'];
			}
			$key = $parsed['scheme'] . '://' . $tail;

			$variants = [ $url ];
			foreach ( $hosts as $host ) {
				$variants[] = $parsed['scheme'] . '://' . $host . $tail;
			}
			foreach ( $variants as $variant ) {
				if ( !isset( $seen[$variant] ) ) {
					$seen[$variant] = true;
					$groups[$key][] = $variant;
				}
			}
		}
		$groups = array_values( $groups );

		$now = [];
		$taken = 0;
		foreach ( $groups as $group ) {
			if ( $maxUrls > 0 && $now && count( $now ) + count( $group ) > $maxUrls ) {
				break;
			}
			array_push( $now, ...$group );
			$taken++;
		}

		$chunkSize = max( 1, $urlsPerRequest );
		$batchSize = $maxUrls > 0 ? min( $chunkSize, $maxUrls ) : $chunkSize;
		$deferred = [];
		$batch = [];
		foreach ( array_slice( $groups, $taken ) as $group ) {
			if ( $batch && count( $batch ) + count( $group ) > $batchSize ) {
				$deferred[] = $batch;
				$batch = [];
			}
			array_push( $batch, ...$group );
		}
		if ( $batch ) {
			$deferred[] = $batch;
		}

		return new self(
			$now ? array_chunk( $now, $chunkSize ) : [],
			count( $now ),
			$deferred
		);
	}

	/**
	 * @return string[][] One entry per Cloudflare API request sent now
	 */
	public function getChunks(): array {
		return $this->chunks;
	}

	/**
	 * @return int URLs that will be sent now
	 */
	public function getUrlCount(): int {
		return $this->count;
	}

	/**
	 * @return string[][] The URLs over the cap, one entry per job to queue
	 */
	public function getDeferredBatches(): array {
		return $this->deferred;
	}

	/**
	 * @return int URLs over the cap, across all deferred batches
	 */
	public function getDeferredCount(): int {
		return $this->deferred ? count( array_merge( ...$this->deferred ) ) : 0;
	}

	/**
	 * @return bool Whether there is nothing to send now. Implies there is
	 *   nothing to defer either: the first group is always sent now.
	 */
	public function isEmpty(): bool {
		return $this->chunks === [];
	}
}
