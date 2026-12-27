<?php
/**
 * After the move: closes this (old) site in one of two ways. «move» sends visitors to the same page of the
 * new address; «repair» keeps the site where it is and shows them one page. Scheduled work can stop with
 * it, so that nothing (orders, SMS, e-mails) happens on two sites at once.
 *
 * The admin screens and the login page stay open, and so do payment callbacks: someone may be at the bank while the
 * site is being closed. Everything ends when the site is opened again or the plugin is switched off.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * The closed old site.
 */
class Kooch_Moved {

	/**
	 * Option: mode («move» or «repair»), url, title, text, and jobs (whether scheduled work stops). Options that
	 * start with «kooch_» are never packed.
	 */
	private const OPTION = 'kooch_closed';

	/**
	 * How the site is closed.
	 *
	 * @return array{mode: string, url: string, title: string, text: string, jobs: bool} Mode is empty while the site is open.
	 */
	public static function state(): array {
		$state = get_option( self::OPTION );
		return ( is_array( $state ) ? $state : array() ) + array(
			'mode'  => '',
			'url'   => '',
			'title' => __( 'به‌زودی برمی‌گردیم', 'kooch' ),
			'text'  => __( 'داریم دستی به سر و روی سایت می‌کشیم. کمی بعد دوباره سر بزنید.', 'kooch' ),
			'jobs'  => true,
		);
	}

	/**
	 * Hooks; loaded on every request.
	 */
	public static function hooks(): void {
		add_action( 'init', array( self::class, 'preview' ), 0 );
		$state = self::state();
		if ( '' === $state['mode'] ) {
			return;
		}
		add_action( 'init', array( self::class, 'visitor' ), 0 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		if ( $state['jobs'] ) {
			add_filter( 'pre_get_ready_cron_jobs', array( self::class, 'only_own_cron' ) );
			add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
			add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );
		}
	}

	/**
	 * Send a visitor to the new address, or show the page.
	 */
	public static function visitor(): void {
		if ( is_admin() || wp_doing_cron() || 'cli' === PHP_SAPI || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri  = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, then cleaned by wp_redirect().
		$path = (string) strtok( $uri, '?' );
		if ( isset( $_GET['wc-api'] ) || false !== strpos( $path, '/wc-api/' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only looked at.
			return;
		}
		// Screens of wp-admin (the editor, WooCommerce, SEO plugins) work through the REST API.
		$rest = isset( $_GET['rest_route'] ) || false !== strpos( $path, '/' . rest_get_url_prefix() . '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same.
		if ( $rest && current_user_can( 'edit_posts' ) ) {
			return;
		}
		// Plugins that rename the login page change this address, too.
		$login = untrailingslashit( (string) wp_parse_url( wp_login_url(), PHP_URL_PATH ) );
		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) || untrailingslashit( $path ) === $login ) {
			return;
		}
		$state = self::state();
		if ( 'repair' === $state['mode'] ) {
			// Whoever looks after the site sees it as it is; search engines may read robots.txt, or they stop coming.
			if ( ! current_user_can( 'edit_others_posts' ) && '/robots.txt' !== substr( $path, -11 ) ) {
				self::start_cron();
				self::page( $state, 503 );
			}
			return;
		}
		self::start_cron();
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $home && 0 === strpos( $uri, $home ) ) {
			$uri = substr( $uri, strlen( $home ) );
		}
		$reading = in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true );
		// Search engines take 301 as «moved for good»; browsers may remember it for an hour only, so that
		// opening the site again works.
		header( 'Cache-Control: ' . ( $reading ? 'public, max-age=3600' : 'no-store' ) );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		wp_redirect( untrailingslashit( $state['url'] ) . '/' . ltrim( $uri, '/' ), $reading ? 301 : 303, 'Kooch' ); // phpcs:ignore WordPress.Security.SafeRedirect -- another site on purpose; the address is set by an administrator.
		exit;
	}

	/**
	 * WP-Cron is started by visitors, and here they are sent away before WordPress gets to it. Kooch needs it on a closed
	 * site, too: it looks after a package that is being built, and deletes old ones.
	 */
	private static function start_cron(): void {
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			spawn_cron(); // Does nothing unless a job is due, and once a minute at most.
		}
	}

	/**
	 * Let an administrator see the page before visitors do: «?kooch_preview=1».
	 */
	public static function preview(): void {
		if ( isset( $_GET['kooch_preview'] ) && ! is_admin() && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a page.
			self::page( self::state(), 200 );
		}
	}

	/**
	 * Print the page and stop.
	 *
	 * @param array<string, mixed> $state How the site is closed.
	 * @param int                  $code  HTTP status; 503 tells search engines that it will not last.
	 */
	private static function page( array $state, int $code ): void {
		status_header( $code );
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( 503 === $code ) {
			header( 'Retry-After: 3600' );
		}
		echo Kooch_Page::html( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $state['title'], $state['text'], KOOCH_URL . 'assets/fonts/Estedad-Variable.woff2' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Kooch_Page.
		exit;
	}

	/**
	 * Of the scheduled jobs only Kooch's own run: they delete old packages and go on with one that is being built.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function only_own_cron(): array {
		$due = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			$own = is_array( $hooks ) ? array_intersect_key( $hooks, array_flip( array( Kooch_Builder::CRON, Kooch_Background::CRON ) ) ) : array();
			if ( $time <= time() && $own ) {
				$due[ $time ] = $own;
			}
		}
		return $due;
	}

	/**
	 * Reminder on every admin screen.
	 */
	public static function notice(): void {
		$state = self::state();
		$text  = 'repair' === $state['mode']
			? esc_html__( 'این سایت در حالت تعمیر است و بازدیدکننده‌ها فقط صفحهٔ «به‌زودی برمی‌گردیم» را می‌بینند.', 'kooch' )
			/* translators: %s: new address */
			: sprintf( esc_html__( 'این سایت کوچ کرده و بسته است. بازدیدکننده‌ها به %s می‌روند.', 'kooch' ), '<bdi dir="ltr">' . esc_html( $state['url'] ) . '</bdi>' );
		if ( $state['jobs'] ) {
			$text .= ' ' . esc_html__( 'کارهای زمان‌بندی‌شده هم اجرا نمی‌شوند.', 'kooch' );
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			$text, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_url( admin_url( 'admin.php?page=kooch' ) ),
			esc_html__( 'باز کردن دوباره', 'kooch' )
		);
	}

	/**
	 * Close the site.
	 *
	 * @param array{mode: string, url: string, title: string, text: string, jobs: bool} $wanted How.
	 * @param bool                                                                      $force  Close even when the new address could not be checked.
	 * @return array{doubt: string, state: array<string, mixed>} Doubt says why it was not closed yet.
	 * @throws RuntimeException When the address cannot be used.
	 */
	public static function close( array $wanted, bool $force ): array {
		$usual = self::state();
		$state = array(
			'mode'  => 'repair' === $wanted['mode'] ? 'repair' : 'move',
			'url'   => '',
			'title' => '' === $wanted['title'] ? $usual['title'] : $wanted['title'],
			'text'  => $wanted['text'],
			'jobs'  => $wanted['jobs'],
		);
		$doubt = '';
		if ( 'move' === $state['mode'] ) {
			$state['url'] = self::check_address( $wanted['url'] );
			$doubt        = $force ? '' : self::doubt( $state['url'] );
		}
		if ( '' === $doubt ) {
			update_option( self::OPTION, $state, true );
			self::forget_pages();
		}
		return array(
			'doubt' => $doubt,
			'state' => self::state(),
		);
	}

	/**
	 * Open the site again. The texts are kept for the next time.
	 */
	public static function open(): void {
		$state         = self::state();
		$state['mode'] = '';
		update_option( self::OPTION, $state, true );
		self::forget_pages();
	}

	/**
	 * A new address that can be used.
	 *
	 * @param string $url Address as typed.
	 * @return string
	 * @throws RuntimeException When it is no address, or this site's own.
	 */
	private static function check_address( string $url ): string {
		$url = untrailingslashit( esc_url_raw( trim( $url ), array( 'http', 'https' ) ) );
		if ( ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			throw new RuntimeException( esc_html__( 'نشانی تازه را کامل بنویسید. نمونه: https://example.com', 'kooch' ), 422 );
		}
		$plain = static fn( string $address ): string => (string) preg_replace( '#^https?://(?:www\.)?#', '', strtolower( untrailingslashit( $address ) ) );
		if ( $plain( $url ) === $plain( home_url() ) ) {
			throw new RuntimeException( esc_html__( 'این نشانی خود همین سایت است. نشانی جایی را بنویسید که سایت به آن رفته.', 'kooch' ), 422 );
		}
		return $url;
	}

	/**
	 * Why the new address does not look like this site; empty when it does. A wrong address here would send
	 * every visitor away, so it is looked at first.
	 *
	 * @param string $url New address.
	 * @return string
	 */
	private static function doubt( string $url ): string {
		$answer = wp_remote_get(
			$url . '/',
			array(
				'timeout'   => 20,
				'sslverify' => false, // Only read; a fresh certificate may not be known to this host yet.
			)
		);
		if ( is_wp_error( $answer ) ) {
			return __( 'از این هاست به نشانی تازه دسترسی نبود، پس نتوانستیم ببینیم سایت آنجا بالاست یا نه.', 'kooch' );
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		if ( 200 !== $code ) {
			/* translators: %s: HTTP status */
			return sprintf( __( 'نشانی تازه پاسخ %s داد. اول مطمئن شوید سایت آنجا درست باز می‌شود.', 'kooch' ), Kooch_Util::fa( (string) $code ) );
		}
		$name = get_bloginfo( 'name' );
		if ( '' !== $name && false === strpos( html_entity_decode( wp_remote_retrieve_body( $answer ), ENT_QUOTES ), html_entity_decode( $name, ENT_QUOTES ) ) ) {
			/* translators: %s: site name */
			return sprintf( __( 'در صفحهٔ اصلی نشانی تازه نام «%s» پیدا نشد. شاید سایت دیگری آنجاست.', 'kooch' ), $name );
		}
		return '';
	}

	/**
	 * Empty the page caches: a cached page is served without PHP and would not be redirected.
	 */
	private static function forget_pages(): void {
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own.
		foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache', 'wpfc_clear_all_cache' ) as $purge ) {
			if ( function_exists( $purge ) ) {
				$purge();
			}
		}
	}
}
