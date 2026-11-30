<?php

use PHPUnit\Framework\TestCase;

/**
 * @covers CloudflarePurgeUrlSet
 */
class CloudflarePurgeUrlSetTest extends TestCase {

	/**
	 * A page with nothing pointing at it purges exactly itself.
	 */
	public function testSingleUrlProducesOneRequest() {
		$set = CloudflarePurgeUrlSet::fromUrls( [ 'https://example.org/wiki/Lonely' ] );

		$this->assertSame( 1, $set->getUrlCount() );
		$this->assertSame( [], $set->getDeferredBatches() );
		$this->assertSame(
			[ [ 'https://example.org/wiki/Lonely' ] ],
			$set->getChunks()
		);
	}

	/**
	 * The URLs MediaWiki hands us for a template's backlinks all survive, and
	 * they are split into requests Cloudflare will accept.
	 */
	public function testBacklinkUrlsAreChunkedAtTheApiLimit() {
		$urls = [];
		for ( $i = 0; $i < 250; $i++ ) {
			$urls[] = "https://example.org/wiki/Page$i";
		}

		$set = CloudflarePurgeUrlSet::fromUrls( $urls );

		$this->assertSame( 250, $set->getUrlCount() );
		$this->assertSame( [], $set->getDeferredBatches() );

		$chunks = $set->getChunks();
		$this->assertCount( 3, $chunks );
		$this->assertCount( 100, $chunks[0] );
		$this->assertCount( 100, $chunks[1] );
		$this->assertCount( 50, $chunks[2] );
		$this->assertSame( $urls, array_merge( ...$chunks ) );
	}

	/**
	 * @param int $n
	 * @param string $host
	 * @return string[]
	 */
	private static function pages( int $n, string $host = 'example.org' ): array {
		$urls = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$urls[] = "https://$host/wiki/Page$i";
		}

		return $urls;
	}

	/**
	 * A call exactly at the cap is sent whole, with nothing queued.
	 */
	public function testCallAtTheCapIsSentWhole() {
		$urls = self::pages( 1000 );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, [], 1000, 100 );

		$this->assertSame( 1000, $set->getUrlCount() );
		$this->assertCount( 10, $set->getChunks() );
		$this->assertSame( $urls, array_merge( ...$set->getChunks() ) );
		$this->assertSame( [], $set->getDeferredBatches() );
		$this->assertSame( 0, $set->getDeferredCount() );
	}

	/**
	 * Over the cap, the first batch is sent now and every remaining URL is
	 * returned for the job queue, in batches of one API request each. Nothing
	 * is discarded (kolzchut/kz-infrastructure#2888).
	 */
	public function testCallOverTheCapDefersTheRest() {
		$urls = self::pages( 1500 );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, [], 1000, 100 );

		$this->assertSame( 1000, $set->getUrlCount() );
		$this->assertCount( 10, $set->getChunks() );
		$this->assertSame( 500, $set->getDeferredCount() );
		$batches = $set->getDeferredBatches();
		$this->assertCount( 5, $batches );
		foreach ( $batches as $batch ) {
			$this->assertCount( 100, $batch );
		}
		$this->assertSame(
			$urls,
			array_merge( ...$set->getChunks(), ...$batches ),
			'every URL is either sent now or deferred, once, in order'
		);
	}

	/**
	 * The prod case from kolzchut/kz-infrastructure#2886: purgeList.php sent
	 * 2,126 pages on one host plus one extra host, 4,252 URLs, and 3,252 of
	 * them were discarded.
	 */
	public function testPurgeListSizedCallLosesNothing() {
		$urls = self::pages( 2126, 'www.example.org' );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, [ 'kiosk.example.org' ], 1000, 100 );

		$this->assertSame( 1000, $set->getUrlCount() );
		$this->assertSame( 3252, $set->getDeferredCount() );
		$this->assertCount( 33, $set->getDeferredBatches() );
		$all = array_merge( ...$set->getChunks(), ...$set->getDeferredBatches() );
		$this->assertCount( 4252, $all );
		$this->assertCount( 4252, array_unique( $all ) );
	}

	public function testCapCanBeDisabled() {
		$urls = self::pages( 1200 );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, [], 0, 100 );

		$this->assertSame( 1200, $set->getUrlCount() );
		$this->assertCount( 12, $set->getChunks() );
		$this->assertSame( [], $set->getDeferredBatches() );
	}

	/**
	 * Extra hosts multiply the fan-out, so they must be counted against the
	 * cap rather than added after it.
	 */
	public function testExtraHostsCountTowardsTheCap() {
		$urls = self::pages( 400 );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, [ 'kiosk.example.org' ], 500, 100 );

		$this->assertSame( 500, $set->getUrlCount() );
		$this->assertSame( 300, $set->getDeferredCount() );
		$this->assertCount( 3, $set->getDeferredBatches() );
	}

	/**
	 * A page and its extra-host copies are never split between the call and
	 * the queue, or between two jobs: a split copy would come back with its
	 * siblings when the job re-expands it, and the job would outgrow its
	 * batch.
	 */
	public function testHostVariantsOfAPageStayTogether() {
		$set = CloudflarePurgeUrlSet::fromUrls(
			self::pages( 10 ), [ 'kiosk.example.org' ], 5, 3
		);

		// 5 does not divide into pairs: the third pair waits.
		$this->assertSame( 4, $set->getUrlCount() );
		$this->assertSame( [
			[
				'https://example.org/wiki/Page0',
				'https://kiosk.example.org/wiki/Page0',
				'https://example.org/wiki/Page1',
			],
			[ 'https://kiosk.example.org/wiki/Page1' ],
		], $set->getChunks() );
		// Batches of at most 3 hold one pair each.
		foreach ( $set->getDeferredBatches() as $i => $batch ) {
			$n = $i + 2;
			$this->assertSame(
				[ "https://example.org/wiki/Page$n", "https://kiosk.example.org/wiki/Page$n" ],
				$batch
			);
		}
		$this->assertCount( 8, $set->getDeferredBatches() );
	}

	/**
	 * @return array[]
	 */
	public static function provideDrainConfigs() {
		return [
			'prod shape' => [ 2126, [ 'kiosk.example.org' ], 1000, 100 ],
			'staging shape' => [ 1064, [ 'kiosk.example.org', 'm.example.org', 'x.example.org' ], 1000, 100 ],
			'no extra hosts' => [ 1500, [], 1000, 100 ],
			'cap below a request' => [ 300, [ 'kiosk.example.org' ], 50, 100 ],
			'odd sizes' => [ 777, [ 'kiosk.example.org', 'm.example.org' ], 97, 13 ],
			'cap below one page' => [ 20, [ 'a.example.org', 'b.example.org', 'c.example.org' ], 2, 100 ],
			'request size 1' => [ 30, [ 'kiosk.example.org' ], 7, 1 ],
		];
	}

	/**
	 * A deferred batch comes back through fromUrls() when its CdnPurgeJob
	 * runs, because the job broadcasts on 'cdn-url-purges' again. Each one
	 * must be sent then, not deferred again, or a bulk purge would queue jobs
	 * forever. This drains the queue the way the job runner would and checks
	 * that it terminates after one round, sends every URL exactly once, and
	 * spends one request per job when a batch fits in one.
	 *
	 * @dataProvider provideDrainConfigs
	 * @param int $pages
	 * @param string[] $hosts
	 * @param int $cap
	 * @param int $perRequest
	 */
	public function testDeferredBatchesAreSentWhenTheirJobRuns(
		int $pages, array $hosts, int $cap, int $perRequest
	) {
		$urls = self::pages( $pages, 'www.example.org' );
		$expected = CloudflarePurgeUrlSet::fromUrls( $urls, $hosts, 0, $perRequest );

		$set = CloudflarePurgeUrlSet::fromUrls( $urls, $hosts, $cap, $perRequest );
		$sent = array_merge( ...$set->getChunks() );
		$this->assertLessThanOrEqual( max( $cap, 1 + count( $hosts ) ), count( $sent ) );

		foreach ( $set->getDeferredBatches() as $batch ) {
			$this->assertLessThanOrEqual(
				max( min( $cap, $perRequest ), 1 + count( $hosts ) ), count( $batch )
			);
			$job = CloudflarePurgeUrlSet::fromUrls( $batch, $hosts, $cap, $perRequest );
			$this->assertSame( [], $job->getDeferredBatches(), 'a queued batch must not be queued again' );
			$this->assertSame( $batch, array_merge( ...$job->getChunks() ),
				'a queued batch re-expands to exactly itself' );
			if ( count( $batch ) <= $perRequest ) {
				$this->assertCount( 1, $job->getChunks() );
			}
			array_push( $sent, ...$batch );
		}

		$this->assertSame( array_merge( ...$expected->getChunks() ), $sent );
	}

	/**
	 * A batch that the budget path defers, rather than the cap, is a subset of
	 * what was being sent now. Re-expanded it stays within that set, so it is
	 * under the cap and is sent when its job runs.
	 */
	public function testAPartOfTheImmediateSetIsNotDeferredAgain() {
		$hosts = [ 'kiosk.example.org' ];
		$set = CloudflarePurgeUrlSet::fromUrls(
			self::pages( 2000, 'www.example.org' ), $hosts, 1000, 100
		);
		// The budget abandons from an arbitrary chunk, which may split a pair.
		$unsent = array_slice( array_merge( ...$set->getChunks() ), 333 );

		$job = CloudflarePurgeUrlSet::fromUrls( $unsent, $hosts, 1000, 100 );

		$this->assertSame( [], $job->getDeferredBatches() );
	}

	public function testExtraHostsPreservePathAndQuery() {
		$set = CloudflarePurgeUrlSet::fromUrls(
			[ 'https://example.org/wiki/Page?action=history' ],
			[ 'kiosk.example.org' ]
		);

		$this->assertSame(
			[ [
				'https://example.org/wiki/Page?action=history',
				'https://kiosk.example.org/wiki/Page?action=history',
			] ],
			$set->getChunks()
		);
	}

	/**
	 * Core de-duplicates its own list, but extra-host expansion and several
	 * purge sources in one request can still collide, and every duplicate
	 * spends quota.
	 */
	public function testDuplicatesAreCollapsed() {
		$set = CloudflarePurgeUrlSet::fromUrls( [
			'https://example.org/wiki/A',
			'https://example.org/wiki/A',
			'https://example.org/wiki/B',
		] );

		$this->assertSame( 2, $set->getUrlCount() );
	}

	/**
	 * A relative or empty URL would make Cloudflare reject the whole request,
	 * taking the valid URLs in the same chunk down with it.
	 */
	public function testUnusableUrlsAreDiscarded() {
		$set = CloudflarePurgeUrlSet::fromUrls( [
			'https://example.org/wiki/Good',
			'/wiki/Relative',
			'',
			'   ',
			'not a url',
		] );

		$this->assertSame( [ [ 'https://example.org/wiki/Good' ] ], $set->getChunks() );
	}

	public function testEmptyInputSendsNothing() {
		$set = CloudflarePurgeUrlSet::fromUrls( [] );

		$this->assertTrue( $set->isEmpty() );
		$this->assertSame( [], $set->getChunks() );
	}

	/**
	 * The payload MediaWiki broadcasts on 'cdn-url-purges' is a list of
	 * [ 'url' => ..., 'timestamp' => ... ] maps; the relayer forwards exactly
	 * the URLs out of it.
	 */
	public function testUrlsAreExtractedFromPurgeEvents() {
		$urls = CloudflarePurgeUrlSet::urlsFromEvents( [
			[ 'url' => 'https://example.org/wiki/A', 'timestamp' => 1.0 ],
			[ 'url' => 'https://example.org/wiki/B', 'timestamp' => 1.0 ],
		] );

		$this->assertSame(
			[ 'https://example.org/wiki/A', 'https://example.org/wiki/B' ],
			$urls
		);
	}

	/**
	 * A malformed event must not take the rest of the batch down with it.
	 */
	public function testMalformedPurgeEventsAreSkipped() {
		$urls = CloudflarePurgeUrlSet::urlsFromEvents( [
			[ 'timestamp' => 1.0 ],
			[ 'url' => [ 'not', 'a', 'string' ] ],
			'not an event',
			[ 'url' => 'https://example.org/wiki/Good' ],
		] );

		$this->assertSame( [ 'https://example.org/wiki/Good' ], $urls );
	}
}
