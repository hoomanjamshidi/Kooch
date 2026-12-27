<?php
/**
 * What the package has to know about this site.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Facts about the source site.
 */
class Kooch_Site {

	/**
	 * The keys that must travel: some plugins encrypt their settings with them (Rank Math, for one).
	 */
	private const KEYS = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );

	/**
	 * Settings of wp-config.php that belong to this host or this address, not to the site.
	 */
	private const LOCAL = '/^(?:DB_|ABSPATH$|WP_HOME$|WP_SITEURL$|RELOCATE$|WP_CACHE|WPCACHEHOME$|WP_DEBUG|SCRIPT_DEBUG$|SAVEQUERIES$|WP_ENVIRONMENT_TYPE$|WP_DEVELOPMENT_MODE$|(?:SITE|ADMIN_|PLUGINS_)?COOKIE|WP_(?:CONTENT|PLUGIN|LANG|TEMP)_|WPMU_|PLUGINDIR$|MUPLUGINDIR$|FS_|FTP_|WP_REDIS|WP_PROXY|DISABLE_WP_CRON$|ALTERNATE_WP_CRON$|FORCE_SSL)/';

	/**
	 * Plugins that arrive switched off, by folder. They are tied to the old host or address: cached pages and
	 * drop-ins, firewalls with paths and IP addresses, renamed login pages, forced https. On a new host they are
	 * the usual reason for a white page or a locked door.
	 */
	private const RISKY = array(
		'cache'    => array( 'litespeed-cache', 'wp-rocket', 'w3-total-cache', 'wp-super-cache', 'wp-fastest-cache', 'WpFastestCachePremium', 'autoptimize', 'sg-cachepress', 'breeze', 'cache-enabler', 'comet-cache', 'comet-cache-pro', 'rapid-cache', 'hyper-cache', 'hummingbird-performance', 'wp-hummingbird', 'wp-optimize', 'wp-optimize-premium', 'swift-performance', 'swift-performance-lite', 'flying-press', 'nitropack', 'powered-cache', 'phastpress', 'redis-cache', 'object-cache-pro', 'memcached', 'docket-cache', 'wp-cloudflare-page-cache', 'cloudflare', 'nginx-helper', 'varnish-http-purge', 'a2-optimized-wp', 'wp-performance-score-booster' ),
		'security' => array( 'wordfence', 'better-wp-security', 'ithemes-security-pro', 'solid-security-pro', 'all-in-one-wp-security-and-firewall', 'sucuri-scanner', 'ninjafirewall', 'wp-cerber', 'wp-simple-firewall', 'bulletproof-security', 'security-ninja', 'security-ninja-premium', 'defender-security', 'wp-defender', 'secupress', 'secupress-pro', 'malcare-security', 'wp-hide-security-enhancer', 'wp-hide-security-enhancer-pro', 'hide-my-wp', 'hide_my_wp' ),
		'login'    => array( 'wps-hide-login', 'change-wp-admin-login', 'rename-wp-login', 'wps-limit-login', 'limit-login-attempts-reloaded', 'loginizer', 'loginpress-hide-login', 'admin-site-enhancements' ),
		'ssl'      => array( 'really-simple-ssl', 'really-simple-ssl-pro', 'wp-force-ssl', 'easy-https-redirection', 'one-click-ssl', 'ssl-zen', 'http-https-remover' ),
	);

	/**
	 * Reasons a package cannot be built here.
	 *
	 * @return string[]
	 */
	public static function blockers(): array {
		$out = array();
		if ( is_multisite() ) {
			$out[] = __( 'این وردپرس شبکه‌ای (چندسایته) است. کوچ فقط سایت تکی را جابه‌جا می‌کند.', 'kooch' );
		}
		if ( ! function_exists( 'gzdeflate' ) ) {
			$out[] = __( 'افزونهٔ zlib در PHP این هاست خاموش است. از پشتیبانی هاست بخواهید روشنش کند.', 'kooch' );
		}
		if ( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) !== wp_normalize_path( ABSPATH ) . 'wp-content' || untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) !== wp_normalize_path( ABSPATH ) . 'wp-content/plugins' ) {
			$out[] = __( 'پوشهٔ wp-content این سایت جابه‌جا شده است و کوچ از این چیدمان پشتیبانی نمی‌کند.', 'kooch' );
		}
		$uploads = wp_get_upload_dir();
		if ( ! wp_is_writable( $uploads['basedir'] ) ) {
			$out[] = __( 'پوشهٔ uploads قابل نوشتن نیست، پس جایی برای ساخت بسته نیست.', 'kooch' );
		}
		return $out;
	}

	/**
	 * Facts shown on the screen and in the installer.
	 *
	 * @return array<string, mixed>
	 */
	public static function facts(): array {
		$theme  = wp_get_theme();
		$counts = array(
			'posts' => array( __( 'نوشته و برگه', 'kooch' ), (int) wp_count_posts()->publish + (int) wp_count_posts( 'page' )->publish ),
			'media' => array( __( 'رسانه', 'kooch' ), (int) array_sum( (array) wp_count_attachments() ) ),
			'users' => array( __( 'کاربر', 'kooch' ), (int) count_users( 'memory' )['total_users'] ),
		);
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'limit'    => 1,
					'paginate' => true,
					'return'   => 'ids',
				)
			);
			$counts = array(
				'products' => array( __( 'محصول', 'kooch' ), (int) wp_count_posts( 'product' )->publish ),
				'orders'   => array( __( 'سفارش', 'kooch' ), (int) $orders->total ),
			) + $counts;
		}
		return array(
			'name'   => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'url'    => home_url(),
			'theme'  => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'counts' => array_values( $counts ),
		);
	}

	/**
	 * Everything the installer needs to put the site back together.
	 *
	 * @return array<string, mixed>
	 */
	public static function manifest(): array {
		global $wpdb;
		list( $blocks, $rules ) = self::own_rules();
		return self::facts() + array(
			'htaccess'  => $rules,
			'blocks'    => $blocks,
			'urls'      => array_values( array_unique( array( get_option( 'home' ), get_option( 'siteurl' ), home_url(), site_url() ) ) ),
			'dirs'      => array_values( array_unique( array( untrailingslashit( ABSPATH ), (string) realpath( ABSPATH ) ) ) ),
			'prefix'    => $wpdb->base_prefix,
			'wp'        => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'needs_php' => self::needs_php(),
			'hidden'    => ! get_option( 'blog_public' ),
			'constants' => self::constants(),
			'keys'      => array_filter( array_combine( self::KEYS, array_map( static fn( string $key ): string => defined( $key ) ? (string) constant( $key ) : '', self::KEYS ) ) ),
			'pages'     => self::pages(),
			'off'       => self::switched_off(),
			'reminders' => self::reminders(),
		);
	}

	/**
	 * Folders the owner may leave behind: inactive plugins and themes, and folders WordPress does not know.
	 *
	 * @param array<string, int> $sizes Bytes per folder, from the scan.
	 * @return array<int, array{path: string, label: string, note: string, bytes: int, on: bool}>
	 */
	public static function optional( array $sizes ): array {
		$active = array_map( static fn( string $file ): string => 'wp-content/plugins/' . strtok( $file, '/' ), (array) get_option( 'active_plugins', array() ) );
		$themes = array( 'wp-content/themes/' . get_template(), 'wp-content/themes/' . get_stylesheet() );
		$out    = array();
		foreach ( $sizes as $path => $bytes ) {
			$note = '';
			$on   = true;
			if ( 0 === strpos( $path, 'wp-content/plugins/' ) ) {
				$note = in_array( $path, $active, true ) ? '' : __( 'افزونهٔ غیرفعال', 'kooch' );
			} elseif ( 0 === strpos( $path, 'wp-content/themes/' ) ) {
				$note = in_array( $path, $themes, true ) ? '' : __( 'پوستهٔ غیرفعال', 'kooch' );
			} elseif ( 0 !== strpos( $path, 'wp-' ) ) {
				$on   = ! file_exists( ABSPATH . $path . '/wp-config.php' );
				$note = $on ? __( 'پوشهٔ جدا در ریشهٔ هاست', 'kooch' ) : __( 'یک وردپرس دیگر در ریشهٔ هاست', 'kooch' );
			} elseif ( preg_match( '#^wp-content/(?!uploads|languages|mu-plugins)[^/]+$#', $path ) ) {
				$note = __( 'پوشهٔ جدا در wp-content', 'kooch' );
			}
			if ( '' !== $note && ( $bytes >= MB_IN_BYTES || ! $on ) ) {
				$out[] = array(
					'path'  => $path,
					'label' => basename( $path ),
					'note'  => $note,
					'bytes' => $bytes,
					'on'    => $on,
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => $b['bytes'] <=> $a['bytes'] );
		return array_slice( $out, 0, 12 );
	}

	/**
	 * Active plugins that arrive switched off.
	 *
	 * @return array<int, array{file: string, name: string, why: string}>
	 */
	public static function switched_off(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$why   = array(
			'cache'    => __( 'کش', 'kooch' ),
			'security' => __( 'امنیتی', 'kooch' ),
			'login'    => __( 'صفحهٔ ورود', 'kooch' ),
			'ssl'      => __( 'هدایت SSL', 'kooch' ),
		);
		$risky = array();
		foreach ( self::RISKY as $kind => $folders ) {
			$risky += array_fill_keys( $folders, $why[ $kind ] );
		}
		// A cache plugin we do not know still names itself in the file it has put into wp-content.
		foreach ( array( 'advanced-cache.php', 'object-cache.php' ) as $file ) {
			$code = is_readable( WP_CONTENT_DIR . '/' . $file ) ? (string) file_get_contents( WP_CONTENT_DIR . '/' . $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file.
			if ( preg_match_all( '#plugins/([\w.-]+)#', $code, $m ) ) {
				$risky += array_fill_keys( $m[1], $why['cache'] );
			}
		}
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$folder = strtok( $file, '/' );
			/**
			 * Whether an active plugin arrives switched off on the new site.
			 *
			 * @param string $why  Short reason; empty to leave it on.
			 * @param string $file Plugin file, such as «litespeed-cache/litespeed-cache.php».
			 */
			$reason = (string) apply_filters( 'kooch_switch_off', $risky[ $folder ] ?? '', $file );
			if ( '' !== $reason && file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				$out[] = array(
					'file' => $file,
					'name' => (string) get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false )['Name'],
					'why'  => $reason,
				);
			}
		}
		return $out;
	}

	/**
	 * Background jobs (Action Scheduler: queued e-mails, SMS …) that should have run over an hour ago. When the
	 * cron of this site does not work they pile up, and the new site would run them all in its first minute.
	 *
	 * @return int
	 */
	public static function late_jobs(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- another plugin's table.
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'pending' AND scheduled_date_gmt > '2000-01-01' AND scheduled_date_gmt < %s", $table, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB -- same; a live count.
	}

	/**
	 * Orders the last package does not know, or knows only as unpaid. They never reach the new site by themselves, so
	 * the owner gets their numbers.
	 *
	 * @param int $since When the database of that package began to be read; 0 when there is none.
	 * @return array{since: int, made: array{count: int, list: string[][]}, paid: array{count: int, list: string[][]}}|null
	 *         Null when there is nothing to compare. A list holds number and edit address of the first 50.
	 */
	public static function missed( int $since ): ?array {
		if ( ! $since || ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		// The checkout block keeps an open cart as an order, too. Nobody has ordered it yet.
		$states = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
		$find   = static function ( array $when ) use ( $states ): array {
			$found = wc_get_orders(
				$when + array(
					'type'     => 'shop_order',
					'status'   => $states,
					'limit'    => 50,
					'paginate' => true,
					'orderby'  => 'date',
					'order'    => 'ASC',
				)
			);
			return array(
				'count' => (int) $found->total,
				'list'  => array_map( static fn( $order ): array => array( (string) $order->get_order_number(), (string) $order->get_edit_order_url() ), $found->orders ),
			);
		};
		return array(
			'since' => $since,
			'made'  => $find( array( 'date_created' => '>=' . $since ) ),
			// Ordered before, paid after: payment callbacks stay open while a site is closed. A month back is enough, and
			// spares a big shop a search through all of its orders.
			'paid'  => $find(
				array(
					'date_created' => ( $since - MONTH_IN_SECONDS ) . '...' . ( $since - 1 ),
					'date_paid'    => '>=' . $since,
				)
			),
		);
	}

	/**
	 * Highest PHP version WordPress, the theme and the active plugins ask for.
	 *
	 * @return string
	 */
	private static function needs_php(): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$needs = array( (string) $GLOBALS['required_php_version'], (string) wp_get_theme()->get( 'RequiresPHP' ), (string) wp_get_theme( get_template() )->get( 'RequiresPHP' ) );
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				$needs[] = (string) get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false )['RequiresPHP'];
			}
		}
		usort( $needs, 'version_compare' );
		return (string) end( $needs );
	}

	/**
	 * Site settings written in wp-config.php (memory limit, revisions …), without the ones of this host.
	 *
	 * @return array<string, bool|int|float|string>
	 */
	private static function constants(): array {
		$file = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file.
		$out  = array();
		$last = '';
		foreach ( function_exists( 'token_get_all' ) ? token_get_all( $code ) : array() as $token ) {
			if ( ! is_array( $token ) || T_WHITESPACE === $token[0] ) {
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $token[0] && 'define' === $last ) {
				$name = trim( $token[1], '\'"' );
				if ( defined( $name ) && is_scalar( constant( $name ) ) && ! in_array( $name, self::KEYS, true ) && ! preg_match( self::LOCAL, $name ) ) {
					$out[ $name ] = constant( $name );
				}
			}
			$last = strtolower( $token[1] );
		}
		return $out;
	}

	/**
	 * Addresses the installer opens at the end to see that the site works.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function pages(): array {
		$pages = array( array( __( 'صفحهٔ اصلی', 'kooch' ), home_url( '/' ) ) );
		if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
			$pages[] = array( __( 'فروشگاه', 'kooch' ), (string) get_permalink( wc_get_page_id( 'shop' ) ) );
		}
		$types = array(
			'product' => __( 'یک محصول', 'kooch' ),
			'post'    => __( 'یک نوشته', 'kooch' ),
		);
		foreach ( $types as $type => $label ) {
			$ids = post_type_exists( $type ) ? get_posts(
				array(
					'post_type'   => $type,
					'numberposts' => 1,
					'fields'      => 'ids',
				)
			) : array();
			if ( $ids ) {
				$pages[] = array( $label, (string) get_permalink( $ids[0] ) );
			}
		}
		$images = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'inherit',
				'numberposts'    => 1,
				'fields'         => 'ids',
			)
		);
		if ( $images ) {
			$pages[] = array( __( 'یک تصویر', 'kooch' ), (string) wp_get_attachment_url( $images[0] ) );
		}
		$pages[] = array( __( 'صفحهٔ ورود', 'kooch' ), site_url( 'wp-login.php' ) );
		return $pages;
	}

	/**
	 * Work that only the owner can do after the move.
	 *
	 * @return string[]
	 */
	private static function reminders(): array {
		$out = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			$names = array();
			foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
				if ( 'yes' === $gateway->enabled && ! in_array( $gateway->id, array( 'bacs', 'cheque', 'cod', 'wallet' ), true ) ) {
					$names[] = wp_strip_all_tags( $gateway->get_title() );
				}
			}
			if ( $names ) {
				/* translators: %s: gateway names */
				$out[] = sprintf( __( 'درگاه پرداخت (%s): دامنه و IP هاست تازه را در پنل بانک ثبت کنید، بعد یک خرید واقعی انجام دهید.', 'kooch' ), implode( '، ', $names ) );
			}
		}
		$out[] = __( 'لایسنس افزونه‌هایی که به دامنه وابسته‌اند را روی دامنهٔ تازه فعال کنید.', 'kooch' );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$out[] = __( 'سایت قبلی کرون واقعی سرور داشت. در هاست تازه هم برای wp-cron.php یک کرون بسازید.', 'kooch' );
		}
		return $out;
	}

	/**
	 * Rules in .htaccess outside WordPress' own block, in two parts. Blocks a theme or plugin has written («# BEGIN
	 * name») travel when nothing in them depends on this host: the theme's settings say they are there. The rest
	 * is only shown at the end: rules of one host (its PHP handler, for one) can stop another with error 500.
	 *
	 * @return array{0: string, 1: string} Rules to carry over, rules to show.
	 */
	private static function own_rules(): array {
		$file   = ABSPATH . '.htaccess';
		$text   = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file.
		$text   = (string) preg_replace( '/^# BEGIN (WordPress|Kooch[^\n]*)$.*?^# END \1$/ms', '', $text );
		$blocks = array();
		$text   = (string) preg_replace_callback(
			'/^# BEGIN ([^\r\n]+?)\r?\n(.*?)^# END \1\s*$/ms',
			static function ( array $m ) use ( &$blocks ): string {
				$rules = trim( (string) preg_replace( '/^\s*#.*$/m', '', $m[2] ) );
				// Cache plugins write theirs again by themselves, with paths of the new host.
				$known = preg_match( '/lscache|litespeed|rocket|w3tc|supercache|fastest|autoptimize|cpanel/i', $m[1] );
				$bound = preg_match( '/^\s*(?:php_|suphp|AddHandler|SetHandler|Action|Auth|Require|Order|Allow|Deny|RewriteBase|Options)|x-httpd|%\{REMOTE_ADDR\}|' . preg_quote( untrailingslashit( ABSPATH ), '/' ) . '/im', $rules );
				if ( '' === $rules || $known || $bound || ! preg_match( '/^<IfModule\b.*<\/IfModule>$/is', $rules ) ) {
					return $m[0];
				}
				$blocks[] = trim( $m[0] );
				return '';
			},
			$text
		);
		return array( implode( "\n\n", $blocks ), trim( (string) preg_replace( '/\n{3,}/', "\n\n", $text ) ) );
	}
}
