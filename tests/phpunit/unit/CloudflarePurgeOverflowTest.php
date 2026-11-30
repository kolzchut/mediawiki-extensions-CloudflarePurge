<?php

use PHPUnit\Framework\TestCase;

/**
 * A purge call over $wgCloudflarePurgeMaxUrlsPerBatch sends the first batch
 * and queues the rest; it does not discard it.
 *
 * Until kolzchut/kz-infrastructure#2888 the URLs past the cap were dropped
 * with an error line. On prod, one purgeList.php run lost 3,252 of 4,252 URLs
 * that way (kolzchut/kz-infrastructure#2886), each a page left stale at the
 * edge for a full TTL.
 *
 * @covers CloudflarePurge
 * @covers CloudflarePurgeUrlSet
 */
class CloudflarePurgeOverflowTest extends TestCase {

	private const SETTINGS = [
		'CloudflarePurgeZoneID' => 'zone-123',
		'CloudflarePurgeToken' => 'token',
	];

	private const OVER_THE_CAP =
		'Cloudflare purge batch over the cap: {deferred} of {total} URLs ' .
		'queued for the job queue in {jobs} job(s)';

	private const DROPPED =
		'Cloudflare purge batch over the cap: {deferred} of {total} URLs ' .
		'DROPPED, the job queue refused them';

	protected function setUp(): void {
		parent::setUp();
		CloudflarePurgeConfigProbe::reset();
	}

	/**
	 * @param int $n
	 * @return string[]
	 */
	private static function pages( int $n ): array {
		$urls = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$urls[] = "https://www.example.org/wiki/Page$i";
		}

		return $urls;
	}

	/**
	 * @return string[] Every URL sent in a request, in order
	 */
	private static function sentUrls(): array {
		$sent = [];
		foreach ( CloudflarePurgeConfigProbe::$requests as [ , , $urls ] ) {
			array_push( $sent, ...$urls );
		}

		return $sent;
	}

	/**
	 * @param CloudflarePurgeArrayLogger $logger
	 * @param string $message
	 * @return array[] Contexts of the lines with that message
	 */
	private static function linesWith( CloudflarePurgeArrayLogger $logger, string $message ): array {
		$out = [];
		foreach ( $logger->lines as [ $level, $lineMessage, $context ] ) {
			if ( $lineMessage === $message ) {
				$out[] = [ $level, $context ];
			}
		}

		return $out;
	}

	public function testCallAtTheCapIsSentWithNothingQueued() {
		$logger = new CloudflarePurgeArrayLogger();
		$urls = self::pages( 1000 );

		$ok = CloudflarePurgeConfigProbe::run( $urls, self::SETTINGS, $logger );

		$this->assertTrue( $ok );
		$this->assertCount( 10, CloudflarePurgeConfigProbe::$requests );
		$this->assertSame( $urls, self::sentUrls() );
		$this->assertSame( [], CloudflarePurgeConfigProbe::$deferred );
		$this->assertSame( [], self::linesWith( $logger, self::OVER_THE_CAP ) );
		$this->assertSame( [], $logger->contextsAt( 'error' ) );
	}

	public function testCallOverTheCapSendsTheFirstBatchAndQueuesTheRest() {
		$logger = new CloudflarePurgeArrayLogger();
		$urls = self::pages( 2126 );

		$ok = CloudflarePurgeConfigProbe::run(
			$urls,
			self::SETTINGS + [ 'CloudflarePurgeExtraHosts' => [ 'kiosk.example.org' ] ],
			$logger
		);

		$this->assertTrue( $ok );
		// The first 1,000 URLs, in ten requests of 100, now.
		$this->assertCount( 10, CloudflarePurgeConfigProbe::$requests );
		$sent = self::sentUrls();
		$this->assertCount( 1000, $sent );

		// The other 3,252 as jobs of at most one request each.
		$deferred = CloudflarePurgeConfigProbe::$deferred;
		$this->assertCount( 33, $deferred );
		foreach ( $deferred as $batch ) {
			$this->assertLessThanOrEqual( 100, count( $batch ) );
		}
		$all = array_merge( $sent, ...$deferred );
		$this->assertCount( 4252, $all );
		$this->assertCount( 4252, array_unique( $all ), 'nothing is sent and queued both' );
		foreach ( $urls as $url ) {
			$this->assertContains( $url, $all );
			$this->assertContains( str_replace( '//www.', '//kiosk.', $url ), $all );
		}

		$this->assertSame( [ [ 'info', [
			'deferred' => 3252,
			'total' => 4252,
			'sent' => 1000,
			'jobs' => 33,
			'cap' => 1000,
			'firstUrl' => 'https://www.example.org/wiki/Page500',
		] ] ], self::linesWith( $logger, self::OVER_THE_CAP ) );
		$this->assertSame( [], $logger->contextsAt( 'error' ),
			'a deferral is not an error: nothing was lost' );
		foreach ( $logger->lines as [ , $message ] ) {
			$this->assertStringNotContainsString( 'discarded', $message );
		}
	}

	/**
	 * What a queued job does when it runs: its URLs come back through the
	 * same purge path, and they must be sent, not queued again.
	 */
	public function testAQueuedJobIsSentWhenItRuns() {
		$settings = self::SETTINGS + [ 'CloudflarePurgeExtraHosts' => [ 'kiosk.example.org' ] ];
		CloudflarePurgeConfigProbe::run(
			self::pages( 2126 ), $settings, new CloudflarePurgeArrayLogger()
		);
		$jobs = CloudflarePurgeConfigProbe::$deferred;
		$this->assertNotEmpty( $jobs );

		foreach ( $jobs as $urls ) {
			CloudflarePurgeConfigProbe::reset();
			$logger = new CloudflarePurgeArrayLogger();

			$ok = CloudflarePurgeConfigProbe::run( $urls, $settings, $logger );

			$this->assertTrue( $ok );
			$this->assertSame( [], CloudflarePurgeConfigProbe::$deferred );
			$this->assertCount( 1, CloudflarePurgeConfigProbe::$requests, 'one job, one request' );
			$this->assertSame( $urls, self::sentUrls() );
			$this->assertSame( [], self::linesWith( $logger, self::OVER_THE_CAP ) );
		}
	}

	/**
	 * If the job queue refuses the overflow, those pages really are lost, so
	 * that is an error and a failed purge. The first batch is still sent.
	 */
	public function testARefusedHandOverIsAnError() {
		CloudflarePurgeConfigProbe::$deferSucceeds = false;
		$logger = new CloudflarePurgeArrayLogger();

		$ok = CloudflarePurgeConfigProbe::run( self::pages( 1500 ), self::SETTINGS, $logger );

		$this->assertFalse( $ok );
		$this->assertCount( 10, CloudflarePurgeConfigProbe::$requests );
		$lines = self::linesWith( $logger, self::DROPPED );
		$this->assertCount( 1, $lines );
		$this->assertSame( 'error', $lines[0][0] );
		$this->assertSame( 500, $lines[0][1]['deferred'] );
		$this->assertSame( [], self::linesWith( $logger, self::OVER_THE_CAP ) );
	}
}
