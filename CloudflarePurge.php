<?php

use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

class CloudflarePurge {

	/** @var int Seconds to wait for the TCP/TLS connection to Cloudflare */
	private const CONNECT_TIMEOUT_SECONDS = 5;

	/** @var int Seconds to wait for the whole request, connection included */
	private const TOTAL_TIMEOUT_SECONDS = 15;

	/** @var string One chunk purged successfully */
	public const CHUNK_OK = 'ok';

	/**
	 * @var string One chunk failed for a reason of its own — the retry ladder
	 *   ran out, or the failure was one a retry cannot fix.
	 */
	public const CHUNK_FAILED = 'failed';

	/**
	 * @var string One chunk was cut off by the wall-clock budget rather than by
	 *   anything about the failure itself.
	 *
	 * This is a distinct outcome because it needs a distinct disposition. A
	 * chunk that failed on its merits has had every attempt it was going to
	 * get; a chunk that ran out of time has not, and throwing it away would
	 * turn a slow-but-recoverable purge into a full-TTL stale page — the very
	 * failure this extension exists to prevent.
	 */
	public const CHUNK_OUT_OF_TIME = 'out-of-time';

	/**
	 * @var string One message for both ways a configured budget is declined.
	 *
	 * Shared rather than written twice so that "was the budget on for this
	 * purge?" is a single grep. The two cases differ by {reason} and by
	 * level, not by wording.
	 */
	private const BUDGET_DECLINED_MESSAGE =
		'Cloudflare pre-send purge budget of {budget}s not applied: {reason}';

	/** @var string Declined because this is a command-line entry point */
	private const DECLINED_CLI = 'cli';

	/** @var string Declined because the response was already flushed */
	private const DECLINED_HEADERS_SENT = 'headers-sent';

	/**
	 * @var string A zone is configured but there is nothing to authenticate
	 *   against it with, so no request was sent.
	 *
	 * One constant so "did a lapsed credential stop purging?" is a single
	 * grep. The line carries a {reason} code and never a credential value.
	 */
	private const NO_CREDENTIAL_MESSAGE =
		'Cloudflare purge not sent: a zone is configured but no usable credential is ({reason}); ' .
		'{count} URL(s) will stay stale until their TTL expires';

	/**
	 * @var string[] LinksUpdate causes that never queue a purge from
	 *   onLinksUpdateComplete().
	 *
	 * refresh-links-maintenance is maintenance/refreshLinks.php, the one bulk
	 * source of non-recursive LinksUpdates in core. A whole-wiki run (about
	 * 16,000 pages on the Hebrew main wiki) would queue one Cloudflare request
	 * per page. Job runners draining such queues at once (one per language,
	 * all sharing the token) can pass the API's limit of 1,200 requests per
	 * 5 minutes. Cloudflare then answers 429 with a Retry-After longer than
	 * CloudflarePurgeRetryPolicy::MAX_RETRY_AFTER_SECONDS, so every purge in
	 * that window, editors' included, would be dropped. The script re-derives
	 * link tables; it is not a content change.
	 *
	 * Imports are not listed. A revision that becomes the page's latest is a
	 * changed page, which runs a recursive update and never reaches the
	 * handler.
	 */
	private const SKIPPED_LINKS_UPDATE_CAUSES = [ 'refresh-links-maintenance' ];

	/** @var string Neither a token nor any part of the legacy email + key pair */
	private const NO_CREDENTIAL_NONE = 'no-token';

	/** @var string Half of the legacy email + key pair, which cannot authenticate */
	private const NO_CREDENTIAL_PARTIAL = 'partial-legacy-credential';

	/**
	 * Cloudflare's purge endpoint, as a sprintf pattern over the zone ID.
	 *
	 * Behind a method rather than inline so a test can point the real request
	 * path — timeouts, retry ladder and all — at a socket it controls. See
	 * the note on request().
	 *
	 * @param string $zoneID
	 * @return string
	 */
	protected static function endpointUrl( string $zoneID ): string {
		return 'https://api.cloudflare.com/client/v4/zones/' . $zoneID . '/purge_cache';
	}

	/**
	 * Current wall-clock time. A seam: the retry ladder is a sequence of
	 * waits, and a test that had to sit through them in real time would take
	 * 45 seconds to assert one chunk's worst case.
	 *
	 * @return float
	 */
	protected static function now(): float {
		return microtime( true );
	}

	/**
	 * @param float $seconds
	 */
	protected static function sleepSeconds( float $seconds ) {
		usleep( (int)round( $seconds * 1000000 ) );
	}

	/**
	 * Whether this process is a command-line entry point. A seam, for the
	 * same reason now() is one: MW_ENTRY_POINT is a constant, so a test that
	 * read it directly could only ever reach one of its two branches per process.
	 *
	 * @return bool
	 */
	protected static function isCommandLine(): bool {
		return defined( 'MW_ENTRY_POINT' ) && MW_ENTRY_POINT === 'cli';
	}

	/**
	 * Whether the response has already been flushed. A seam: the only way to
	 * make the real headers_sent() true is to emit output, and this suite
	 * runs under beStrictAboutOutputDuringTests.
	 *
	 * @return bool
	 */
	protected static function headersSent(): bool {
		return headers_sent();
	}

	/**
	 * Subscribe to MediaWiki's own CDN purge stream unless the wiki has
	 * already claimed that channel or has opted out.
	 *
	 * Doing this from the registration callback rather than from
	 * LocalSettings.php keeps the wiring an implementation detail of the
	 * extension: enabling the extension is enough to get complete purging.
	 */
	public static function onRegistration() {
		if ( isset( $GLOBALS['wgCloudflarePurgeUseCdnRelay'] )
			&& !$GLOBALS['wgCloudflarePurgeUseCdnRelay']
		) {
			return;
		}
		if ( isset( $GLOBALS['wgEventRelayerConfig']['cdn-url-purges'] ) ) {
			// Someone else already owns this channel; do not fight over it.
			return;
		}
		$GLOBALS['wgEventRelayerConfig']['cdn-url-purges'] = [
			'class' => CloudflarePurgeRelayer::class,
		];
	}

	/**
	 * @return bool Whether purges arrive via MediaWiki's CDN purge stream
	 */
	protected static function relayEnabled(): bool {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'CloudflarePurgeUseCdnRelay' ) ) {
			return false;
		}
		$relayers = $config->get( 'EventRelayerConfig' );

		return ( $relayers['cdn-url-purges']['class'] ?? null ) === CloudflarePurgeRelayer::class;
	}

	/**
	 * Purge the Cloudflare cache of the changed page
	 *
	 * When the CDN relay is active this is a no-op: core purges the page
	 * itself in WikiPage::onArticleEdit() and queues HTMLCacheUpdateJob for
	 * everything that transcludes or redirects to it, and every one of those
	 * URLs reaches us through CloudflarePurgeRelayer. Purging here as well
	 * would only duplicate the first of those requests.
	 *
	 * @param WikiPage $wikiPage
	 */
	public static function onPageSaveComplete( WikiPage $wikiPage ) {
		if ( self::relayEnabled() ) {
			return;
		}
		$title = $wikiPage->getTitle();
		self::purge( $title->getFullURL() );
	}

	/**
	 * Purge URL when a page is deleted
	 *
	 * As above: WikiPage::onArticleDelete() already purges the page, its talk
	 * page and its backlinks when the relay is active.
	 *
	 * @param MediaWiki\Page\ProperPageIdentity $page
	 */
	public static function onPageDeleteComplete( MediaWiki\Page\ProperPageIdentity $page ) {
		if ( self::relayEnabled() ) {
			return;
		}
		$title = Title::newFromPageIdentity( $page );
		self::purge( $title->getFullURL() );
	}

	/**
	 * Purge a page after a job has re-rendered it, e.g. because a template it
	 * transcludes was edited.
	 *
	 * Core leaves that purge to the page's leaf HTMLCacheUpdateJob, and that
	 * job only purges the pages whose page_touched it bumps itself: its UPDATE
	 * is guarded by `page_touched < rootJobTimestamp`, on the assumption that
	 * whatever bumped a page after the edit also purged it. Semantic MediaWiki
	 * breaks that assumption. Its LinksUpdateComplete handler forces a store
	 * update for every page re-rendered after a template edit, and the store
	 * update calls Title::invalidateCache() on the page, which bumps
	 * page_touched and purges nothing. Whenever the page's refreshLinks job
	 * runs before its htmlCacheUpdate job (JobQueueGroup::pop() picks queue
	 * types in random order), the guard skips the page, no purge is issued,
	 * and the edge keeps the old HTML for a full $wgCdnMaxAge
	 * (kolzchut/kz-infrastructure#615).
	 *
	 * So a non-recursive LinksUpdate, which is what a job-driven re-render
	 * runs (a direct edit runs a recursive one, and core purges the edited
	 * page itself), queues a purge of the page's URLs. It is queued as a job
	 * rather than sent from here because the invalidateCache() above is a
	 * deferred update that runs after this hook. A purge sent before it
	 * lands could be refilled at once from the still-valid parser cache
	 * entry, and the edge would hold the old HTML again. With one job runner
	 * per wiki, the queued job cannot start until this one has finished, by
	 * which time page_touched has been bumped. A second, concurrent runner
	 * could pop it a moment early; that narrows the gap rather than closing
	 * it.
	 *
	 * What it costs: one CdnPurgeJob, and so one Cloudflare API request, per
	 * non-recursive LinksUpdate. There is nothing to batch, because each of
	 * the callers below updates one page at a time:
	 * - a refreshLinks job, one page per job: after a template or file edit
	 *   (one per transcluding page, interleaved with the refreshLinks jobs
	 *   themselves), or an opportunistic one queued by a page view;
	 * - a null edit, which saves no new revision, so core does not purge;
	 * - action=purge with forcelinkupdate, already under the `linkpurge`
	 *   rate limit.
	 * Where the leaf HTMLCacheUpdateJob purged the page as well, the second
	 * purge is redundant and harmless.
	 *
	 * The one bulk caller is skipped: see SKIPPED_LINKS_UPDATE_CAUSES.
	 *
	 * @param MediaWiki\Deferred\LinksUpdate\LinksUpdate $linksUpdate
	 * @param mixed $ticket
	 */
	public static function onLinksUpdateComplete( $linksUpdate, $ticket ) {
		if ( $linksUpdate->isRecursive() ) {
			return;
		}
		if ( in_array( $linksUpdate->getCauseAction(), self::SKIPPED_LINKS_UPDATE_CAUSES, true ) ) {
			return;
		}
		if ( !static::relayEnabled() ) {
			return;
		}
		$urls = static::linksUpdateUrls( $linksUpdate->getTitle() );
		if ( !$urls ) {
			return;
		}
		static::queueCdnPurge( $urls );
	}

	/**
	 * The URLs a re-render can change. A seam, so the handler can be tested
	 * without MediaWiki's services.
	 *
	 * @param MediaWiki\Page\PageReference $page
	 * @return string[]
	 */
	protected static function linksUpdateUrls( $page ): array {
		$htmlCache = MediaWikiServices::getInstance()->getHtmlCacheUpdater();

		return $htmlCache->getUrls( $page, $htmlCache::PURGE_URLS_LINKSUPDATE_ONLY );
	}

	/**
	 * Queue one CdnPurgeJob for the given URLs. A seam, for the same reason
	 * as linksUpdateUrls().
	 *
	 * @param string[] $urls
	 */
	protected static function queueCdnPurge( array $urls ) {
		MediaWikiServices::getInstance()->getJobQueueGroup()->lazyPush(
			new CdnPurgeJob( [ 'urls' => $urls ] )
		);
	}

	/**
	 * Purge the given URL
	 *
	 * @param string $url URL of the page to purge
	 * @return bool Success
	 */
	public static function purge( string $url ) {
		return self::purgeUrls( [ $url ] );
	}

	/**
	 * Purge a batch of URLs.
	 *
	 * Never throws. A purge that fails is a page that stays stale until its
	 * TTL expires, which is bad; a purge that throws is worse, because the
	 * caller is usually a job — and a job that fails without a working retry
	 * path is lost outright while the page_touched bump it already made makes
	 * a re-run a no-op. So failures are logged at error level and reported
	 * through the return value.
	 *
	 * @param string[] $urls
	 * @return bool True if everything that was attempted succeeded
	 */
	public static function purgeUrls( array $urls ) {
		return static::purgeUrlsWithConfig(
			$urls,
			MediaWikiServices::getInstance()->getMainConfig(),
			LoggerFactory::getInstance( 'CloudflarePurge' )
		);
	}

	/**
	 * The body of purgeUrls(), with its two MediaWiki services passed in.
	 *
	 * Split out so the configuration decisions — above all, what happens when
	 * a zone is configured but no credential is — can be tested without a
	 * wiki. Everything purgeUrls() does happens here.
	 *
	 * @param string[] $urls
	 * @param MediaWiki\Config\Config $config Anything with get( $name )
	 * @param Psr\Log\LoggerInterface $logger
	 * @return bool True if everything that was attempted succeeded
	 */
	protected static function purgeUrlsWithConfig( array $urls, $config, $logger ) {
		$zoneID = $config->get( 'CloudflarePurgeZoneID' );
		if ( !$zoneID ) {
			// No zone means no CDN to purge: an unconfigured install, not a
			// failure. Deliberately silent — a line here would fire on every
			// purge of every wiki that does not use Cloudflare.
			return true;
		}

		$headers = self::authHeaders(
			(string)$config->get( 'CloudflarePurgeToken' ),
			(string)$config->get( 'CloudflarePurgeAuthEmail' ),
			(string)$config->get( 'CloudflarePurgeAuthKey' )
		);
		if ( is_string( $headers ) ) {
			// A zone IS configured, so the operator has declared a CDN in
			// front of this wiki; being unable to authenticate against it is
			// "could not do it", not "nothing to do". Until
			// kolzchut/kz-infrastructure#1076 this returned success silently,
			// so a token that lapsed or was rotated away stopped every purge
			// with no signal anywhere — the edit saved, the extension reported
			// success, and readers kept seeing the old page for a full TTL.
			//
			// Nothing is deferred to the job queue: the job would run with the
			// same configuration and fail the same way. Error level because
			// this is a misconfiguration no healthy environment is ever in,
			// and every purge it swallows is a stale page.
			$logger->error( self::NO_CREDENTIAL_MESSAGE, [
				'reason' => $headers,
				'count' => count( $urls ),
				'firstUrl' => $urls ? (string)reset( $urls ) : '',
			] );
			return false;
		}

		$set = CloudflarePurgeUrlSet::fromUrls(
			$urls,
			(array)$config->get( 'CloudflarePurgeExtraHosts' ),
			(int)$config->get( 'CloudflarePurgeMaxUrlsPerBatch' ),
			(int)$config->get( 'CloudflarePurgeUrlsPerRequest' )
		);

		$deferredOk = true;
		if ( $set->getDeferredBatches() ) {
			// Over the cap. The first batch goes now; the rest is handed to
			// the job queue, which paces it (one cdnPurge job is one API
			// request), rather than discarded. Until
			// kolzchut/kz-infrastructure#2888 it was discarded, and every
			// URL past the cap stayed stale for a full TTL.
			//
			// Queued before the send, so that a send which runs long or dies
			// cannot take the overflow with it.
			$batches = $set->getDeferredBatches();
			$deferredOk = static::deferUrlBatches( $batches );
			$deferredCount = $set->getDeferredCount();
			$context = [
				'deferred' => $deferredCount,
				'total' => $deferredCount + $set->getUrlCount(),
				'sent' => $set->getUrlCount(),
				'jobs' => count( $batches ),
				'cap' => (int)$config->get( 'CloudflarePurgeMaxUrlsPerBatch' ),
				'firstUrl' => $batches[0][0] ?? '',
			];
			if ( $deferredOk ) {
				// Info, not a finding: the URLs are not lost. The line stays
				// so a bulk purge can be followed to the jobs it queued.
				$logger->info(
					'Cloudflare purge batch over the cap: {deferred} of {total} URLs ' .
						'queued for the job queue in {jobs} job(s)',
					$context
				);
			} else {
				// The hand-over failed, so these pages stay stale for a full TTL.
				$logger->error(
					'Cloudflare purge batch over the cap: {deferred} of {total} URLs ' .
						'DROPPED, the job queue refused them',
					$context
				);
			}
		}

		if ( $set->isEmpty() ) {
			return true;
		}

		$chunks = $set->getChunks();
		$logger->debug(
			'Purging {count} URL(s) in {requests} request(s): {urls}',
			[
				'count' => $set->getUrlCount(),
				'requests' => count( $chunks ),
				'urls' => implode( ' ', array_slice( array_merge( ...$chunks ), 0, 50 ) ),
			]
		);

		$retries = max( 0, (int)$config->get( 'CloudflarePurgeMaxRetries' ) );
		$budget = static::budgetForThisCall(
			(float)$config->get( 'CloudflarePurgePreSendBudgetSeconds' ), $logger
		);

		$sent = static::sendChunks(
			$chunks, $zoneID, $headers, $retries, $logger, $budget, $set->getUrlCount()
		);

		return $sent && $deferredOk;
	}

	/**
	 * The request headers for whichever credential is configured.
	 *
	 * A token wins over the legacy email + key pair. A value that is empty
	 * or whitespace counts as absent: the token is read from the environment
	 * as `getenv( ... ) ?: ''`, and a blank value there is a lapsed
	 * credential, not a usable one.
	 *
	 * @param string $token
	 * @param string $email
	 * @param string $key
	 * @return string[]|string The headers, or one of the NO_CREDENTIAL_*
	 *   reason codes when nothing usable is configured. Never a value that
	 *   includes the credential in the failure case, so the caller can log
	 *   the return value as-is.
	 */
	private static function authHeaders( string $token, string $email, string $key ) {
		if ( trim( $token ) !== '' ) {
			return [
				'Authorization: Bearer ' . $token,
				'Content-Type: application/json'
			];
		}
		$hasEmail = trim( $email ) !== '';
		$hasKey = trim( $key ) !== '';
		if ( $hasEmail && $hasKey ) {
			return [
				'X-Auth-Email: ' . $email,
				'X-Auth-Key: ' . $key,
				'Content-Type: application/json'
			];
		}

		return ( $hasEmail || $hasKey ) ? self::NO_CREDENTIAL_PARTIAL : self::NO_CREDENTIAL_NONE;
	}

	/**
	 * Send every chunk, stopping if the wall-clock budget runs out.
	 *
	 * Split out from purgeUrls() so the deadline's effect on a multi-chunk
	 * call can be tested without a MediaWiki config.
	 *
	 * @param string[][] $chunks
	 * @param string $zoneID
	 * @param string[] $headers
	 * @param int $retries
	 * @param Psr\Log\LoggerInterface $logger
	 * @param CloudflarePurgeBudget $budget
	 * @param int $totalUrls URLs across all chunks, for the log line
	 * @return bool
	 */
	protected static function sendChunks(
		array $chunks, string $zoneID, array $headers, int $retries, $logger,
		CloudflarePurgeBudget $budget, int $totalUrls
	) {
		$chunks = array_values( $chunks );
		$ok = true;
		$purged = 0;

		foreach ( $chunks as $i => $chunk ) {
			// Two ways the budget can stop us, and both must defer rather than
			// drop. The first is a chunk that never started. The second is the
			// one that actually happens on the pre-send path, where the whole
			// call is a single chunk: the ladder for *this* chunk ran out of
			// time part-way through, so there is no "remainder" to speak of —
			// the abandoned URLs are the ones we were in the middle of.
			if ( $budget->isExhausted( static::now() ) ) {
				return static::abandonFrom(
					$chunks, $i, $totalUrls, $purged, $budget, $logger,
					'no time left to start the request'
				);
			}

			$status = static::sendChunk( $chunk, $zoneID, $headers, $retries, $logger, $budget );

			if ( $status === self::CHUNK_OUT_OF_TIME ) {
				return static::abandonFrom(
					$chunks, $i, $totalUrls, $purged, $budget, $logger,
					'time ran out mid-request'
				);
			}
			if ( $status === self::CHUNK_OK ) {
				$purged += count( $chunk );
			} else {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * Hand every URL from $from onwards to the job queue and say so.
	 *
	 * Shared by both budget exits so that neither can quietly grow a different
	 * disposition from the other.
	 *
	 * @param string[][] $chunks
	 * @param int $from Index of the first chunk that was not purged
	 * @param int $totalUrls
	 * @param int $purged URLs confirmed purged before the budget stopped us
	 * @param CloudflarePurgeBudget $budget
	 * @param Psr\Log\LoggerInterface $logger
	 * @param string $reason
	 * @return false
	 */
	private static function abandonFrom(
		array $chunks, int $from, int $totalUrls, int $purged,
		CloudflarePurgeBudget $budget, $logger, string $reason
	) {
		$unsent = array_merge( ...array_slice( $chunks, $from ) );
		// Clipping the call must not become the very thing this extension
		// exists to prevent, so what the budget did not reach is handed to the
		// job queue rather than dropped. The job runs in CLI, where the budget
		// is unlimited, so it gets the full ladder and cannot re-enter here.
		// Nor can it be split again at the cap: these URLs are part of what
		// was being sent at once, which CloudflarePurgeUrlSet keeps under the
		// cap and closed under the extra-host expansion, so re-expanded on
		// the job runner they are no more than that.
		$deferred = static::deferUrls( $unsent );

		$logger->error(
			'Cloudflare purge stopped by time budget ({reason}): {unsent} of {total} URLs {disposition}',
			[
				'reason' => $reason,
				'unsent' => count( $unsent ),
				'total' => $totalUrls,
				// "queued for" rather than "queued": lazyPush() schedules the
				// enqueue as a post-send deferred update, so a true here means
				// the hand-over was accepted, not that the job reached Redis.
				// A failure after this point is logged by DeferredUpdates, not
				// by us.
				'disposition' => $deferred ? 'queued for the job queue' : 'DROPPED',
				'deferred' => $deferred,
				// 'purged' and 'unsent' are disjoint and both count URLs, so
				// they can be read together. What they do not sum to is the
				// balance: chunks that failed on their own merits before the
				// budget ran out.
				'purged' => $purged,
				'requestsDone' => $from,
				'requestsTotal' => count( $chunks ),
				'budget' => $budget->budgetSeconds(),
				'firstUrl' => $unsent[0] ?? '',
			]
		);

		return false;
	}

	/**
	 * Hand URLs back to MediaWiki's own delayed-purge job.
	 *
	 * CdnPurgeJob::run() calls CdnCacheUpdate::purge(), which broadcasts on
	 * 'cdn-url-purges' and so arrives back here — on the job runner, in CLI,
	 * with no budget. Core uses the same job for its rebound purges.
	 *
	 * lazyPush() rather than push() because this is called from the path where
	 * the response has not been flushed: the enqueue itself must not become
	 * the next thing the editor waits on.
	 *
	 * That choice bounds what the return value can mean. lazyPush() registers
	 * a post-send JobQueueEnqueueUpdate; it does not reach the queue backend
	 * (Redis here) before returning. So true means "the hand-over was
	 * accepted", not "the job is queued" — an enqueue that fails afterwards is
	 * reported by DeferredUpdates, not on this extension's log channel. Using
	 * push() would make the return value exact at the cost of putting a Redis
	 * round-trip on the pre-send path, which is the thing being fixed. The log
	 * wording says "queued for" rather than "queued" so the line does not
	 * claim more than it knows.
	 *
	 * @param string[] $urls
	 * @return bool Whether the hand-over was accepted
	 */
	protected static function deferUrls( array $urls ) {
		return static::deferUrlBatches( [ $urls ] );
	}

	/**
	 * Hand several batches of URLs to the job queue, one CdnPurgeJob each, in
	 * a single hand-over.
	 *
	 * What deferUrls() says about lazyPush() holds here too: on a web request
	 * true means the hand-over was accepted. In CLI, where a bulk purge such
	 * as maintenance/purgeList.php runs, lazyPush() pushes at once, so a
	 * failure to enqueue is caught below and reported as false.
	 *
	 * @param string[][] $batches
	 * @return bool Whether the hand-over was accepted
	 */
	protected static function deferUrlBatches( array $batches ) {
		$batches = array_filter( $batches );
		if ( !$batches ) {
			return true;
		}
		if ( !class_exists( CdnPurgeJob::class ) ) {
			return false;
		}
		try {
			$jobs = [];
			foreach ( $batches as $urls ) {
				$jobs[] = new CdnPurgeJob( [ 'urls' => array_values( $urls ) ] );
			}
			MediaWikiServices::getInstance()->getJobQueueGroup()->lazyPush( $jobs );
		} catch ( Throwable $e ) {
			// Never throw from a purge; see purgeUrls().
			return false;
		}

		return true;
	}

	/**
	 * The wall-clock budget this call gets.
	 *
	 * The budget exists for one situation: a purge running in a *pre-send*
	 * deferred update, where the editor's save is not flushed until the purge
	 * returns and no timeout in the stack will end it (PHP's
	 * max_execution_time is a CPU-time timer and does not tick during a
	 * blocking curl or usleep; $wgRequestTimeLimit only becomes a wall-clock
	 * limit when the Excimer extension is installed). Left unbounded, a
	 * Cloudflare outage stalls every concurrent save at once, each holding a
	 * worker, until the web server's read timeout returns a gateway error for
	 * a save that in fact succeeded.
	 *
	 * It must NOT apply to the job-queue path, which carries the backlink
	 * fan-out — up to $wgUpdateRowsPerQuery pages per leaf job, and many jobs
	 * for a widely transcluded template. Nobody is waiting on those, and
	 * clipping them would trade a bounded editor stall for exactly the stale
	 * pages this extension exists to prevent.
	 *
	 * Two conditions separate the two, and both are needed. Not being in CLI
	 * rules out the dedicated job runner. Headers not yet sent rules out
	 * post-send work inside a web request — $wgJobRunRate defaults to 1, so a
	 * web request may run a job after its response is flushed, and that job's
	 * purge deserves the full ladder. Core makes the same distinction the
	 * same way (DeferredUpdates::doUpdates() tests !headers_sent() to decide
	 * whether a PRESEND update can still affect the response).
	 *
	 * Both of those exits are also logged, because on their own they are
	 * indistinguishable from the case they are not meant to cover. If
	 * anything writes output before the pre-send deferred update runs — a
	 * stray debug print, an extension echoing, an output buffer flushed early
	 * — headers_sent() is true on a path where an editor genuinely is
	 * waiting, and the bound silently does not arm. The only symptom would
	 * then be a save that stalls for the full un-budgeted ladder, which is
	 * exactly the failure the budget exists to prevent and the hardest one to
	 * attribute afterwards. A line here makes "the budget was off" a
	 * greppable fact rather than an inference.
	 * (kolzchut/kz-infrastructure#1039)
	 *
	 * The two levels are chosen by how often each can legitimately fire, and
	 * this channel is why it matters: this extension's log channel is routed to
	 * the error log at DEBUG on both Kol-Zchut wikis, so a debug line here is
	 * really written rather than merely available to whoever turns debugging on.
	 *
	 * - CLI is the dedicated job runner, which is the majority of all purge
	 *   calls. Every one of them declines the budget by design, so this is
	 *   debug: the answer stays available next to the purge it belongs to,
	 *   without putting a per-job line at a level anyone reads as a finding.
	 * - Headers-sent is reached only by a *web* request, the CLI test having
	 *   already returned. On a wiki with $wgJobRunRate = 0 — the only
	 *   configuration in which the pre-send budget is the sole thing standing
	 *   between an editor and a Cloudflare outage — no web request runs a job
	 *   after its response is flushed, so this cannot fire in normal
	 *   operation and info is a rare line worth reading. A wiki that does run
	 *   jobs post-send will see it at that rate instead; there it is expected
	 *   traffic rather than a finding, and the reason code says so.
	 *
	 * Protected, not private, so a test subclass can drive the gate directly:
	 * the two conditions are process-global (a constant, and whether output has
	 * been flushed), which is why both are behind seams above.
	 *
	 * A budget of 0 is NOT logged. It is not a decline — nothing was
	 * configured, so there is nothing to report — and a line there would fire
	 * on every purge call of every wiki that has deliberately removed the
	 * bound. That is the kind of message readers learn to filter, and the two
	 * above would be filtered with it.
	 *
	 * @param float $seconds Configured budget; 0 or less disables it
	 * @param Psr\Log\LoggerInterface $logger
	 * @return CloudflarePurgeBudget
	 */
	protected static function budgetForThisCall(
		float $seconds, $logger
	): CloudflarePurgeBudget {
		if ( $seconds <= 0 ) {
			return CloudflarePurgeBudget::unlimited();
		}
		if ( static::isCommandLine() ) {
			$logger->debug( self::BUDGET_DECLINED_MESSAGE, [
				'budget' => $seconds,
				'reason' => self::DECLINED_CLI,
			] );
			return CloudflarePurgeBudget::unlimited();
		}
		if ( static::headersSent() ) {
			$logger->info( self::BUDGET_DECLINED_MESSAGE, [
				'budget' => $seconds,
				'reason' => self::DECLINED_HEADERS_SENT,
				// Which web entry point flushed early is the first thing
				// anyone chasing this will want, and it is not recoverable
				// from the rest of the line.
				'entryPoint' => defined( 'MW_ENTRY_POINT' ) ? MW_ENTRY_POINT : 'unknown',
			] );
			return CloudflarePurgeBudget::unlimited();
		}

		return CloudflarePurgeBudget::startingAt( $seconds, static::now() );
	}

	/**
	 * @param string[] $urls At most $wgCloudflarePurgeUrlsPerRequest entries
	 * @param string $zoneID
	 * @param string[] $headers
	 * @param int $retries
	 * @param Psr\Log\LoggerInterface $logger
	 * @param CloudflarePurgeBudget $budget Wall-clock deadline for the whole call
	 * @return string One of the CHUNK_* constants. Not a bool, because "failed"
	 *   and "ran out of time" need different dispositions from the caller: the
	 *   first has had all the attempts it was going to get, the second has not.
	 */
	protected static function sendChunk(
		array $urls, string $zoneID, array $headers, int $retries, $logger,
		CloudflarePurgeBudget $budget
	) {
		$attempt = 0;
		while ( true ) {
			$now = static::now();
			// Clamp the per-attempt timeouts to what is left, so the deadline
			// is a real bound and not one checked only between attempts: an
			// unclamped attempt can overrun it by TOTAL_TIMEOUT_SECONDS.
			$result = static::request(
				$urls,
				$zoneID,
				$headers,
				$budget->clampTimeout( self::CONNECT_TIMEOUT_SECONDS, $now ),
				$budget->clampTimeout( self::TOTAL_TIMEOUT_SECONDS, $now )
			);
			if ( $result['ok'] ) {
				return self::CHUNK_OK;
			}

			$transport = $result['status'] === null
				? CloudflarePurgeRetryPolicy::transportFailureClass( $result['curlErrno'] )
				: null;
			$delay = CloudflarePurgeRetryPolicy::retryDelaySeconds(
				$attempt,
				$retries,
				$result['status'],
				$result['curlErrno'],
				$result['retryAfter'],
				$budget->isLimited()
			);

			// Which of the two ended this, when both could have. Retry
			// exhaustion makes $delay null, so gating solely on $delay !== null
			// let exhaustion win every tie — including the case where the
			// budget is what truncated the final allowed attempt. That chunk
			// then read as "failed on its merits" and was dropped rather than
			// deferred, and the log said outOfTime=false about an attempt the
			// deadline had just cut short.
			//
			// It also made CHUNK_OUT_OF_TIME unreachable whenever
			// $wgCloudflarePurgeMaxRetries is 0, since retryDelaySeconds()
			// returns null on the first attempt: the mid-ladder deferral
			// simply never fired.
			//
			// isExhausted() is false for an unlimited budget by construction,
			// so the job path can still never produce CHUNK_OUT_OF_TIME and a
			// deferred purge cannot re-enter the branch that deferred it.
			$outOfTime = $delay === null
				? $budget->isExhausted( static::now() )
				: !$budget->permitsSleep( $delay, static::now() );

			if ( $delay === null || $outOfTime ) {
				$logger->error(
					'Cloudflare purge failed for {count} URLs: {error}',
					[
						'count' => count( $urls ),
						'error' => $result['error'],
						'httpStatus' => $result['status'],
						'curlErrno' => $result['curlErrno'],
						'transport' => $transport,
						'outOfTime' => $outOfTime,
						'retryAfter' => $result['retryAfter'],
						'attempts' => $attempt + 1,
						'firstUrl' => $urls[0] ?? '',
					]
				);

				return $outOfTime ? self::CHUNK_OUT_OF_TIME : self::CHUNK_FAILED;
			}

			$logger->warning(
				'Cloudflare purge attempt {attempt} failed, retrying in {delay}s: {error}',
				[
					'attempt' => $attempt + 1,
					'delay' => $delay,
					'error' => $result['error'],
					'httpStatus' => $result['status'],
				]
			);
			static::sleepSeconds( $delay );
			$attempt++;
		}
	}

	/**
	 * Send one chunk to Cloudflare.
	 *
	 * The timeouts are load-bearing, not defensive tidiness. cURL defaults to
	 * a 300-second connect timeout and no total timeout at all, and this code
	 * now runs on a pre-send deferred update — a blackholed api.cloudflare.com
	 * (dropped SYNs rather than a refusal) would hold the editor's save open
	 * for minutes, and wedge a job runner's whole loop. They arrive already
	 * clamped to whatever is left of the call's wall-clock budget, because
	 * bounding one attempt is not the same as bounding the ladder.
	 *
	 * Overridable so a test can drive the real ladder — real curl, real
	 * timeouts, real clock — against a socket that accepts and never answers,
	 * which is the only way to show that the deadline is what stops it.
	 *
	 * @param string[] $urls
	 * @param string $zoneID
	 * @param string[] $headers
	 * @param float $connectTimeout Seconds, already clamped to the budget
	 * @param float $totalTimeout Seconds, already clamped to the budget
	 * @return array{ok:bool,status:int|null,error:string,curlErrno:int,retryAfter:float|null}
	 *   'status' is the HTTP status, or null for a transport-level failure
	 */
	protected static function request(
		array $urls, string $zoneID, array $headers,
		float $connectTimeout, float $totalTimeout
	) {
		$retryAfter = null;

		$curl = curl_init();
		curl_setopt( $curl, CURLOPT_URL, static::endpointUrl( $zoneID ) );
		curl_setopt( $curl, CURLOPT_RETURNTRANSFER, 1 );
		curl_setopt( $curl, CURLOPT_POST, true );
		curl_setopt( $curl, CURLOPT_POSTFIELDS, json_encode( [ 'files' => $urls ] ) );
		curl_setopt( $curl, CURLOPT_HTTPHEADER, $headers );
		// The _MS variants because a clamped timeout is routinely fractional.
		curl_setopt( $curl, CURLOPT_CONNECTTIMEOUT_MS, (int)round( $connectTimeout * 1000 ) );
		curl_setopt( $curl, CURLOPT_TIMEOUT_MS, (int)round( $totalTimeout * 1000 ) );
		curl_setopt( $curl, CURLOPT_HEADERFUNCTION,
			static function ( $handle, $header ) use ( &$retryAfter ) {
				$parts = explode( ':', $header, 2 );
				if ( count( $parts ) === 2
					&& strcasecmp( trim( $parts[0] ), 'Retry-After' ) === 0
					&& is_numeric( trim( $parts[1] ) )
				) {
					$retryAfter = (float)trim( $parts[1] );
				}
				return strlen( $header );
			}
		);

		$response = curl_exec( $curl );
		$httpStatus = (int)curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		$curlErrno = curl_errno( $curl );
		$curlError = curl_error( $curl );

		if ( $response === false ) {
			return [
				'ok' => false,
				'status' => null,
				'error' => $curlError ?: 'transport failure',
				'curlErrno' => $curlErrno,
				'retryAfter' => $retryAfter,
			];
		}

		$result = json_decode( $response, true );
		if ( !is_array( $result ) || !isset( $result['success'] ) ) {
			return [
				'ok' => false,
				'status' => $httpStatus ?: null,
				'error' => 'invalid response from Cloudflare API',
				'curlErrno' => $curlErrno,
				'retryAfter' => $retryAfter,
			];
		}

		if ( $result['success'] ) {
			return [
				'ok' => true,
				'status' => $httpStatus,
				'error' => '',
				'curlErrno' => 0,
				'retryAfter' => null,
			];
		}

		$messages = [];
		foreach ( $result['errors'] ?? [] as $error ) {
			if ( isset( $error['message'] ) ) {
				$messages[] = $error['message'];
			}
		}

		return [
			'ok' => false,
			'status' => $httpStatus ?: null,
			'error' => $messages ? implode( ', ', $messages ) : 'unknown error',
			'curlErrno' => $curlErrno,
			'retryAfter' => $retryAfter,
		];
	}
}
