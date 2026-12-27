<?php
/**
 * Goes on with a package while nobody looks at the screen.
 *
 * An open screen asks for one step after another and rests between them (app/src/lib/request.ts). When it is closed
 * or put away it says so («leave»), and from then on every step asks this site for the next one, in a request of its
 * own. The screen takes over again with its first step after coming back (Kooch_Builder::back()).
 *
 * WP-Cron looks after it once a minute: a closed laptop says nothing, a host may kill a step, and some hosts do not
 * let a site call itself. In the last case the steps are done right there.
 *
 * Only one driver counts at a time. A request carries the number of steps done when it was sent; if another one has
 * done a step since, it goes home (Kooch_Builder::step()).
 *
 * Loaded on every request, but the classes that pack are not: kooch_load().
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Building without a screen.
 */
class Kooch_Background {

	/**
	 * Hook of the look once a minute. Single events, not a schedule of our own: the list of events travels with the
	 * site, and there a single one without a plugin disappears silently.
	 */
	public const CRON = 'kooch_work';

	/**
	 * Option with the reason why a package was deleted while nobody was looking.
	 */
	private const FAILED = 'kooch_failed';

	/**
	 * Longest step in seconds. Nobody waits for news here, so there is no reason to start WordPress more often.
	 */
	private const SECONDS = 8;

	/**
	 * Slowest answers of the site at which a level is still right; the same as in app/src/lib/request.ts.
	 */
	private const ANSWERS = array( 0.35, 0.9, 2 );

	/**
	 * What the site answers when it has taken a step over.
	 */
	private const TAKEN = 'kooch';

	/**
	 * Hooks; loaded on every request.
	 */
	public static function hooks(): void {
		add_action( self::CRON, array( self::class, 'look_after' ) );
		add_action( 'wp_ajax_nopriv_kooch_work', array( self::class, 'work' ) ); // The site itself is not signed in.
	}

	/**
	 * Get a new package ready to be built without a screen, and find out whether this host allows that.
	 *
	 * @param string $id Package id.
	 */
	public static function begin( string $id ): void {
		self::watch();
		delete_option( self::FAILED );
		Kooch_Builder::allow_background( $id, self::send( $id, -1, 0, 5 ) );
	}

	/**
	 * Why the last package was deleted without anybody seeing it; told once.
	 *
	 * @return string
	 */
	public static function failure(): string {
		$text = (string) get_option( self::FAILED, '' );
		if ( '' !== $text ) {
			delete_option( self::FAILED );
		}
		return $text;
	}

	/**
	 * Look after the work in a minute.
	 */
	public static function watch(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON );
		}
	}

	/**
	 * The screen has been closed or put away.
	 *
	 * @param string $id    Package id.
	 * @param string $visit Name of the stay on the screen that has ended.
	 */
	public static function leave( string $id, string $visit ): void {
		Kooch_Builder::leave( $id, $visit );
		self::watch();
		self::answer( '' ); // The browser does not wait, and some web servers stop PHP when it is gone.
		self::pass_on( $id, 1 );
	}

	/**
	 * After a step the screen has asked for: when the screen was closed meanwhile, go on without it.
	 *
	 * @param string $id Package id.
	 */
	public static function stand_by( string $id ): void {
		register_shutdown_function( array( self::class, 'pass_on' ), $id, 1 );
	}

	/**
	 * A request of this site to itself: do one step and ask for the next.
	 */
	public static function work(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nobody is signed in here; the key of the package is checked instead.
		$id    = isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '';
		$key   = isset( $_POST['key'] ) ? sanitize_key( $_POST['key'] ) : '';
		$turn  = isset( $_POST['turn'] ) ? (int) $_POST['turn'] : -1;
		$level = isset( $_POST['level'] ) ? absint( $_POST['level'] ) : 0;
		$sent  = isset( $_POST['sent'] ) ? (float) $_POST['sent'] : 0;
		// phpcs:enable
		if ( ! Kooch_Builder::is_key( $id, $key ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		// What a visitor waits for as well: WordPress starting up, and the wait for a free PHP process.
		$wait = microtime( true ) - $sent;
		self::answer( self::TAKEN );
		if ( $turn >= 0 ) { // Less is only the question whether this way is open.
			$slow = count( array_filter( self::ANSWERS, static fn( float $limit ): bool => $wait > $limit ) );
			self::step( $id, $turn, max( 1, $slow, $level - 1 ) ); // Slow down at once, speed up one level at a time.
		}
		exit;
	}

	/**
	 * WP-Cron, once a minute while a package is being built: go on when nobody does.
	 */
	public static function look_after(): void {
		kooch_load();
		$job = Kooch_Builder::working();
		if ( ! $job ) {
			return;
		}
		self::watch(); // Before the work: a request that gets killed must not end the watch.
		if ( ! $job['quiet'] ) {
			return;
		}
		Kooch_Builder::leave( $job['id'], '' );
		if ( self::send( $job['id'], $job['turn'], 1 ) ) {
			return;
		}
		$limit = (int) ini_get( 'max_execution_time' );
		$until = microtime( true ) + ( $limit > 0 ? min( 40, $limit / 2 ) : 40 );
		do {
			$step = self::attempt( $job['id'], $job['turn'], 1 );
			$job  = Kooch_Builder::working();
		} while ( is_array( $step ) && $job && microtime( true ) < $until && Kooch_Builder::is_alone( $job['id'] ) );
	}

	/**
	 * Ask for the next step, unless a screen is there, the work is over, or it keeps failing. Runs at the end of a
	 * request, also after a fatal error.
	 *
	 * @param string $id    Package id.
	 * @param int    $level Pace so far, see Kooch_Pace.
	 */
	public static function pass_on( string $id, int $level ): void {
		$job = Kooch_Builder::working();
		// After the second failure only WP-Cron tries again: what is wrong may need a minute to pass.
		if ( $job && $id === $job['id'] && $job['tries'] < 2 && Kooch_Builder::is_alone( $id ) ) {
			self::send( $id, $job['turn'], $level ) || self::send( $id, $job['turn'], $level );
		}
	}

	/**
	 * Do one step and see that the next one follows.
	 *
	 * @param string $id    Package id.
	 * @param int    $turn  Steps done when this one was asked for.
	 * @param int    $level Pace.
	 */
	private static function step( string $id, int $turn, int $level ): void {
		$mine = true;
		register_shutdown_function(
			static function () use ( &$mine, $id, &$level ): void {
				if ( $mine ) {
					self::pass_on( $id, $level );
				}
			}
		);
		$step = self::attempt( $id, $turn, $level );
		if ( is_array( $step ) ) {
			$level = $step['level'];
		} else {
			$mine = $step;
		}
	}

	/**
	 * Do one step; what goes wrong is kept for the owner.
	 *
	 * @param string $id    Package id.
	 * @param int    $turn  Steps done when this one was asked for.
	 * @param int    $level Pace.
	 * @return array<string, mixed>|bool The step; true when it has failed and may be tried again; false when another
	 *                                   request has done it, or the failure could not even be counted.
	 */
	private static function attempt( string $id, int $turn, int $level ) {
		try {
			return Kooch_Builder::step( $id, self::SECONDS, $level, $turn ) ?? false;
		} catch ( Throwable $e ) {
			$kept = Kooch_Builder::trouble( $id, $e->getMessage() );
			if ( ! $kept && 507 === $e->getCode() ) {
				update_option( self::FAILED, $e->getMessage(), false ); // The package is gone, so the reason is kept elsewhere.
			}
			return $kept;
		}
	}

	/**
	 * Send a request to this site itself. The other side answers before it starts to work, so this one is held only
	 * until WordPress has started there.
	 *
	 * @param string $id      Package id.
	 * @param int    $turn    Steps done so far; -1 only asks whether the way is open.
	 * @param int    $level   Pace.
	 * @param int    $timeout Seconds to wait for the answer.
	 * @return bool Whether it has been taken.
	 */
	private static function send( string $id, int $turn, int $level, int $timeout = 10 ): bool {
		$key = Kooch_Builder::key( $id );
		if ( '' === $key ) {
			return false;
		}
		$answer = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'sslverify'   => false, // This site itself; many hosts do not know their own certificate.
				'headers'     => array( 'Accept-Encoding' => 'identity' ), // A compressed answer is held back until the end.
				'body'        => array( // Not in the address: that would be in the log of the web server.
					'action' => 'kooch_work',
					'id'     => $id,
					'key'    => $key,
					'turn'   => $turn,
					'level'  => $level,
					'sent'   => sprintf( '%.3F', microtime( true ) ),
				),
			)
		);
		return ! is_wp_error( $answer ) && self::TAKEN === trim( wp_remote_retrieve_body( $answer ) );
	}

	/**
	 * Answer now and keep working.
	 *
	 * @param string $text Answer.
	 */
	private static function answer( string $text ): void {
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		while ( ob_get_level() && ob_end_clean() ) {
			continue;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Content-Length: ' . strlen( $text ) );
			header( 'Connection: close' );
		}
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a constant of this class, as plain text.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			flush();
		}
	}
}
