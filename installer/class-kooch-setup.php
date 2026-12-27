<?php
/**
 * The installer: installer.php is this class, the classes it uses, and the screen, in one file.
 *
 * Order of work: a closed-door wp-config.php first (visitors get a short «we are moving» page, and nobody
 * can reach WordPress' own setup screens on the half-built site), then the database, the files, the
 * settings, and the real wp-config.php as the very last act.
 *
 * @package Kooch
 */

/**
 * Installer application.
 */
class Kooch_Setup {

	/**
	 * Wrong codes before a pause, and the pause in seconds.
	 */
	const TRIES = 5;
	const PAUSE = 600;

	/**
	 * Text files of uploads that hold addresses (styles of page builders, for one).
	 */
	const TEXT = '#^wp-content/uploads/.+\.(?:css|js|json|html?|xml|txt|svg)$#i';

	/**
	 * First line of the temporary wp-config.php, to know it again.
	 */
	const DOOR = '<?php // kooch: moving';

	/**
	 * Folder the site is installed in, and this file.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * This file.
	 *
	 * @var string
	 */
	private $self;

	/**
	 * Values of this package: token, file, code (hash of the password, or empty), version.
	 *
	 * @var array<string, string>
	 */
	private $config;

	/**
	 * Progress, kept in a file beside the installer.
	 *
	 * @var array<string, mixed>
	 */
	private $state;

	/**
	 * Set up.
	 *
	 * @param string                $dir    Folder of the installer.
	 * @param string                $file   The installer file.
	 * @param array<string, string> $config Values of this package.
	 */
	public function __construct( $dir, $file, array $config ) {
		$this->dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$this->self   = $file;
		$this->config = $config;
	}

	/**
	 * Answer the request.
	 */
	public function run() {
		Kooch_Pace::memory(); // Remember the host's own limit before it is raised below.
		error_reporting( E_ALL ); // phpcs:ignore -- into the log only; see the next line.
		if ( function_exists( 'ini_set' ) ) {
			ini_set( 'display_errors', '0' ); // phpcs:ignore -- a notice would break the JSON answers.
			if ( Kooch_Pace::memory() > 0 && Kooch_Pace::memory() < 268435456 ) {
				@ini_set( 'memory_limit', '256M' ); // phpcs:ignore -- as WordPress does for heavy admin work; hosts may refuse.
			}
		}
		header( 'Cache-Control: no-store' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			$this->page();
			return;
		}
		ob_start();
		register_shutdown_function( array( $this, 'crashed' ) );
		header( 'Content-Type: application/json; charset=utf-8' );
		try {
			$do = isset( $_POST['do'] ) ? (string) $_POST['do'] : '';
			// One request at a time: a wrong code typed elsewhere must not write an older state over a running step.
			$lock = Kooch_Util::lock( $this->state_file() . '.lock', 'step' !== $do );
			if ( $lock || 'step' !== $do ) {
				$this->state = Kooch_Util::read_json( $this->state_file() );
				$this->state = $this->state ? $this->state : array( 'tries' => 0, 'last' => 0, 'phase' => 'new' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
			}
			$answer = array(
				'ok'   => true,
				'data' => $lock || 'step' !== $do ? $this->answer( $do ) : null, // Null: the step before is still running.
			);
		} catch ( Throwable $e ) {
			$answer = array(
				'ok'    => false,
				'error' => $e->getMessage(),
				'code'  => $e->getCode(),
			);
		}
		ob_end_clean();
		echo json_encode( $answer, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * A fatal error still answers in JSON, so the screen can say what happened.
	 */
	public function crashed() {
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			echo json_encode( array( 'ok' => false, 'error' => 'PHP در این هاست متوقف شد: ' . $error['message'], 'code' => 500 ), JSON_UNESCAPED_UNICODE ); // phpcs:ignore
		}
	}

	/**
	 * Do what the screen asks. All but «open» need the key that «open» gives.
	 *
	 * @param string $what Request.
	 * @return mixed
	 * @throws RuntimeException When it is not allowed.
	 */
	private function answer( $what ) {
		if ( 'open' === $what ) {
			return $this->open( isset( $_POST['code'] ) ? (string) $_POST['code'] : '' );
		}
		$key = isset( $_POST['key'] ) ? (string) $_POST['key'] : '';
		if ( empty( $this->state['key'] ) || ! hash_equals( $this->state['key'], hash( 'sha256', $key ) ) ) {
			throw new RuntimeException( 'صفحه را تازه کنید و دوباره وارد شوید.', 401 );
		}
		switch ( $what ) {
			case 'look':
				return $this->look();
			case 'database':
				return $this->database();
			case 'start':
				return $this->start();
			case 'step':
				return $this->step();
			case 'loosen':
				return $this->loosen();
			case 'reset':
				return $this->reset();
			case 'clean':
				return $this->clean();
		}
		throw new RuntimeException( 'درخواست ناشناخته', 400 );
	}

	/**
	 * Let the owner in: check the password when the package has one.
	 *
	 * @param string $code Password as typed.
	 * @return array<string, mixed>
	 * @throws RuntimeException When it is wrong, or was wrong too often.
	 */
	private function open( $code ) {
		$wait = $this->state['last'] + self::PAUSE - time();
		if ( $this->state['tries'] >= self::TRIES && $wait > 0 ) {
			throw new RuntimeException( 'رمز چند بار اشتباه وارد شد. ' . Kooch_Util::fa( (int) ceil( $wait / 60 ) ) . ' دقیقهٔ دیگر دوباره امتحان کنید.', 429 );
		}
		if ( '' !== $this->config['code'] && ! password_verify( Kooch_Cipher::tidy( $code ), $this->config['code'] ) ) {
			$this->state['tries'] = $wait > 0 ? $this->state['tries'] + 1 : 1;
			$this->state['last']  = time();
			$this->save();
			throw new RuntimeException( 'این رمز درست نیست. رمز هر بسته در صفحهٔ «کوچ» سایت مبدا، روی بلیت همان بسته نوشته شده است.', 403 );
		}
		$key                  = bin2hex( random_bytes( 32 ) );
		$this->state['tries'] = 0;
		$this->state['key']   = hash( 'sha256', $key );
		$this->save();
		return array( 'key' => $key ) + $this->look();
	}

	/**
	 * What is in the package and whether this host can take it.
	 *
	 * @return array<string, mixed>
	 */
	private function look() {
		$out = array(
			'phase'  => $this->state['phase'],
			'url'    => $this->here(),
			'file'   => $this->config['file'],
			'site'   => null,
			'checks' => array(),
			'form'   => isset( $this->state['form'] ) ? $this->state['form'] : null, // What was typed before «start over».
		);
		if ( 'done' === $this->state['phase'] ) {
			return $out + array( 'report' => $this->state['report'] );
		}
		$add = function ( $level, $title, $text ) use ( &$out ) {
			$out['checks'][] = array( $level, $title, $text );
		};
		try {
			$zip  = $this->zip();
			$site = $this->manifest( $zip );
		} catch ( RuntimeException $e ) {
			$add( 'bad', 'فایل زیپ', $e->getMessage() );
			return $out;
		}
		$out['site'] = array_intersect_key( $site, array_flip( array( 'name', 'url', 'theme', 'counts', 'files', 'bytes', 'date', 'wp', 'hidden', 'prefix' ) ) );
		$add( 'ok', 'فایل زیپ', 'کامل و سالم است؛ ' . Kooch_Util::fa( $zip->count ) . ' فایل در آن است.' );

		$php = version_compare( PHP_VERSION, $site['needs_php'], '>=' );
		$add( $php ? 'ok' : 'bad', 'PHP', $php ? 'نسخهٔ ' . Kooch_Util::fa( PHP_VERSION ) . ' مناسب است.' : 'این هاست PHP ' . Kooch_Util::fa( PHP_VERSION ) . ' دارد، ولی سایت دست‌کم به ' . Kooch_Util::fa( $site['needs_php'] ) . ' نیاز دارد. نسخه را از پنل هاست (Select PHP Version یا MultiPHP) عوض کنید.' );

		$missing = array();
		foreach ( array( 'mysqli', 'zlib', 'json', 'mbstring', 'curl', 'dom', 'gd' ) as $name ) {
			if ( ! extension_loaded( $name ) && ! ( 'gd' === $name && extension_loaded( 'imagick' ) ) ) {
				$missing[] = $name;
			}
		}
		foreach ( array( 'glob', 'ini_set', 'chmod' ) as $name ) { // WordPress cannot start without the first two, nor write files without the third.
			if ( ! function_exists( $name ) ) {
				$missing[] = $name . '()';
			}
		}
		$needed = array_intersect( $missing, array( 'mysqli', 'zlib', 'json', 'glob()', 'ini_set()' ) );
		$add( $needed ? 'bad' : ( $missing ? 'warn' : 'ok' ), 'افزونه‌ها و توابع PHP', $missing ? 'این‌ها خاموش‌اند: ' . implode( '، ', $missing ) . '. از پنل هاست روشنشان کنید.' : 'همه روشن‌اند.' );

		$memory = Kooch_Pace::memory();
		$small  = $memory > 0 && $memory < 134217728;
		$add( $small ? 'warn' : 'ok', 'حافظهٔ PHP', $small ? 'سقف این هاست ' . Kooch_Util::size( $memory ) . ' است. نصب انجام می‌شود، ولی خود سایت به ۱۲۸ مگابایت یا بیشتر نیاز دارد. memory_limit را از پنل هاست بالا ببرید.' : ( $memory > 0 ? Kooch_Util::size( $memory ) . '؛ کافی است.' : 'سقفی ندارد.' ) );

		$limit = (int) ini_get( 'max_execution_time' );
		$add( 'ok', 'زمان اجرای PHP', $limit > 0 ? Kooch_Util::fa( $limit ) . ' ثانیه؛ کار به گام‌های کوتاه‌تر از این تقسیم می‌شود.' : 'محدودیتی ندارد.' );

		$writable = is_writable( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- no WordPress here.
		$add( $writable ? 'ok' : 'bad', 'اجازهٔ نوشتن', $writable ? 'پوشهٔ سایت قابل نوشتن است.' : 'اینستالر نمی‌تواند در این پوشه فایل بسازد. مجوز پوشه را ۷۵۵ کنید.' );

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $this->dir ) : false; // phpcs:ignore -- forbidden on some hosts.
		if ( is_float( $free ) ) {
			$enough = $free > $site['bytes'] * 1.1;
			$add( $enough ? 'ok' : 'bad', 'فضای خالی', $enough ? 'سایت ' . Kooch_Util::size( $site['bytes'] ) . ' جا می‌خواهد و دیسک سرور جا دارد. سهم خودتان از هاست را در پنل ببینید.' : 'سایت ' . Kooch_Util::size( $site['bytes'] ) . ' جا می‌خواهد، ولی فقط ' . Kooch_Util::size( $free ) . ' خالی است.' );
		}

		$door = (string) @file_get_contents( $this->dir . '/wp-config.php', false, null, 0, 40 ); // phpcs:ignore -- usually missing.
		$old  = 'new' === $this->state['phase'] && ( ( '' !== $door && 0 !== strpos( $door, self::DOOR ) ) || is_dir( $this->dir . '/wp-includes' ) || is_dir( $this->dir . '/wp-content' ) );
		$add( $old ? 'bad' : 'ok', 'پوشهٔ سایت', $old ? 'اینجا هنوز فایل‌های یک وردپرس هست. اینستالر روی سایت دیگری نمی‌نویسد؛ آن‌ها را پاک کنید و فقط اینستالر و فایل زیپ را نگه دارید.' : 'خالی و آماده است.' );

		if ( ! preg_match( '#^http://(?:localhost|127\.|[^/]+\.(?:test|local))#', $this->here() ) ) {
			$safe = 0 === strpos( $this->here(), 'https://' );
			$add( $safe ? 'ok' : 'warn', 'قفل امن (SSL)', $safe ? 'فعال است.' : 'این صفحه بدون https باز شده است. اگر SSL دامنه فعال است، نشانی را با https باز کنید تا لینک‌های سایت هم امن ساخته شوند.' );
		}
		return $out;
	}

	/**
	 * Try the database login; before that make the database, when the owner has asked for a new one.
	 *
	 * @return array{checks: array<int, string[]>, tables: string[], sites: string[], own: bool, seal: string}
	 */
	private function database() {
		$login = $this->login();
		$site  = $this->manifest( $this->zip() );
		if ( ! empty( $_POST['make'] ) ) {
			$this->make( $login );
		}
		$db       = new Kooch_Import( $login );
		$contents = $db->contents();
		$sites    = $db->sites( $contents );
		return array(
			'checks' => $db->checks( $site['prefix'], count( $contents ) ),
			'tables' => array_map( 'strval', array_keys( $contents ) ),
			'sites'  => $sites,
			'own'    => (bool) array_intersect( array_map( array( __CLASS__, 'bare' ), $sites ), array_map( array( __CLASS__, 'bare' ), $site['urls'] ) ),
			'seal'   => self::seal( $contents ),
		);
	}

	/**
	 * Make the database. One that this installer has made already is taken as it is, so the button can be pressed
	 * again and «start over» comes back to it.
	 *
	 * @param array{host: string, name: string, user: string, pass: string} $login Login.
	 * @throws RuntimeException When the name does not fit or the server refuses.
	 */
	private function make( array $login ) {
		if ( ! preg_match( '/^[A-Za-z0-9_$-]{1,64}$/D', $login['name'] ) ) {
			throw new RuntimeException( 'نام پایگاه داده فقط می‌تواند حروف انگلیسی، عدد، «_» و «-» داشته باشد و حداکثر ۶۴ نویسه است.', 422 );
		}
		$mine   = $login['host'] . '/' . $login['name'];
		$server = new Kooch_Import( array( 'name' => '' ) + $login );
		try {
			$server->create( $login['name'] );
		} catch ( RuntimeException $e ) {
			if ( 1007 === $e->getCode() && isset( $this->state['made'] ) && $mine === $this->state['made'] ) {
				return;
			}
			throw $e;
		}
		$this->state['made'] = $mine;
		$this->save();
	}

	/**
	 * Fingerprint of the tables the owner has seen. It comes back with «start», so nothing is deleted that was not
	 * on the list.
	 *
	 * @param array<string, string> $contents What Kooch_Import::contents() gave.
	 * @return string
	 */
	private static function seal( array $contents ) {
		return $contents ? hash( 'sha256', (string) json_encode( $contents ) ) : '';
	}

	/**
	 * Address without scheme, «www.» and last slash, to compare two of them.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function bare( $url ) {
		return rtrim( (string) preg_replace( '#^https?://(?:www\.)?#', '', strtolower( $url ) ), '/' );
	}

	/**
	 * Begin the installation.
	 *
	 * @return array<string, mixed>
	 * @throws RuntimeException When something is missing.
	 */
	private function start() {
		if ( 'new' !== $this->state['phase'] ) {
			return $this->view();
		}
		foreach ( $this->look()['checks'] as $check ) {
			if ( 'bad' === $check[0] ) {
				throw new RuntimeException( $check[1] . ': ' . $check[2] );
			}
		}
		$url = rtrim( trim( isset( $_POST['url'] ) ? (string) $_POST['url'] : '' ), '/' );
		if ( ! preg_match( '#^https?://[^\s/?\#"\'<>]+(?:/[^\s?\#"\'<>]*)?$#', $url ) ) {
			throw new RuntimeException( 'نشانی تازهٔ سایت درست نیست. نمونه: https://example.com', 422 );
		}
		$login    = $this->login();
		$db       = new Kooch_Import( $login );
		$zip      = $this->zip();
		$site     = $this->manifest( $zip );
		$contents = $db->contents();
		if ( $contents && ! hash_equals( self::seal( $contents ), isset( $_POST['drop'] ) ? (string) $_POST['drop'] : '' ) ) {
			throw new RuntimeException( 'این پایگاه داده خالی نیست، یا جدول‌هایش بعد از بررسی عوض شده‌اند. «دوباره بررسی کن» را بزنید و پاک شدن جدول‌ها را تأیید کنید.', 409 );
		}
		$rules = $this->dir . '/.htaccess';
		$this->write( 'wp-config.php', $this->door( $site['name'] ) );
		$db->begin( $site['prefix'], $zip->start, $contents );
		$this->state = array(
			'phase'   => 'database',
			'login'   => $login,
			'make'    => ! empty( $_POST['make'] ),
			'url'     => $url,
			'emails'  => ! empty( $_POST['emails'] ),
			'visible' => ! empty( $_POST['visible'] ),
			'unify'   => ! empty( $_POST['unify'] ),
			'rules'   => is_file( $rules ) ? (string) file_get_contents( $rules ) : null, // The host's own .htaccess, to go back to.
			'aside'   => array(),
			'at'      => $zip->start,
			'open'    => null,
			'files'   => 0,
			'changed' => 0,
			'left'    => array(),
			'dropped' => array(),
			'table'   => '',
			'rows'    => 0,
			'started' => time(),
		) + $this->state;
		$this->save();
		return $this->view();
	}

	/**
	 * Do one step.
	 *
	 * @return array<string, mixed>
	 */
	private function step() {
		if ( ! in_array( $this->state['phase'], array( 'database', 'files', 'settings' ), true ) ) {
			return $this->view();
		}
		$pace     = Kooch_Pace::step( isset( $_POST['seconds'] ) ? (int) $_POST['seconds'] : 0, isset( $_POST['level'] ) ? (int) $_POST['level'] : 0 );
		$zip      = $this->zip();
		$site     = $this->manifest( $zip );
		$replacer = new Kooch_Replacer( $site['urls'], $this->state['url'], $site['dirs'], $this->dir, $this->state['emails'] );
		if ( 'database' === $this->state['phase'] ) {
			$this->import( $zip, $site, $replacer, $pace );
		}
		if ( 'files' === $this->state['phase'] && ! $pace->is_over() ) {
			$this->extract( $zip, $replacer, $pace );
		}
		$this->state['changed'] += $replacer->count;
		if ( 'settings' === $this->state['phase'] && ! $pace->is_over() ) {
			$this->finish( $site, $replacer );
		}
		$this->save();
		return $this->view() + array(
			'level' => $pace->level,
			'spent' => $pace->spent(),
		);
	}

	/**
	 * Import database parts until the time is up.
	 *
	 * @param Kooch_Zip_Reader     $zip      Archive.
	 * @param array<string, mixed> $site     Manifest.
	 * @param Kooch_Replacer       $replacer Address rewriter.
	 * @param Kooch_Pace           $pace     Pace.
	 */
	private function import( $zip, array $site, $replacer, $pace ) {
		$db   = new Kooch_Import( $this->state['login'] );
		$at   = $db->position( $site['prefix'] );
		$name = 'kooch-' . $this->config['token'] . '/db/';
		do {
			$entry = $zip->entry( $at );
			if ( ! $entry || 0 !== strpos( $entry['name'], $name ) ) {
				$this->state['at']    = $at;
				$this->state['phase'] = 'files';
				break;
			}
			$done                 = $db->part( $zip->content( $entry ), $replacer, $site['prefix'], $entry['next'] );
			$at                   = $entry['next'];
			$this->state['table'] = $done['table'];
			$this->state['rows'] += $done['rows'];
			if ( $done['left'] ) {
				$before                                = isset( $this->state['left'][ $done['table'] ] ) ? $this->state['left'][ $done['table'] ] : 0;
				$this->state['left'][ $done['table'] ] = $before + $done['left'];
			}
		} while ( ! $pace->is_over() );
		foreach ( $db->dropped as $table => $count ) {
			$this->state['dropped'][ $table ] = $count + ( isset( $this->state['dropped'][ $table ] ) ? $this->state['dropped'][ $table ] : 0 );
		}
	}

	/**
	 * Extract files until the time is up.
	 *
	 * @param Kooch_Zip_Reader $zip      Archive.
	 * @param Kooch_Replacer   $replacer Address rewriter.
	 * @param Kooch_Pace       $pace     Pace.
	 * @throws RuntimeException When a file cannot be written.
	 */
	private function extract( $zip, $replacer, $pace ) {
		$made = array();
		do {
			$entry = $zip->entry( $this->state['at'] );
			if ( ! $entry ) {
				$this->state['phase'] = 'settings';
				return;
			}
			$name = $entry['name'];
			if ( 0 !== strpos( $name, 'kooch-' . $this->config['token'] . '/' ) ) {
				if ( ! Kooch_Zip_Reader::is_safe( $name ) || in_array( $name, array( 'wp-config.php', basename( $this->self ) ), true ) ) {
					throw new RuntimeException( 'نام یک فایل در زیپ مجاز نیست: ' . $name );
				}
				$folder = dirname( $this->dir . '/' . $name );
				if ( ! isset( $made[ $folder ] ) && ! is_dir( $folder ) && ! @mkdir( $folder, 0755, true ) && ! is_dir( $folder ) ) { // phpcs:ignore -- reported.
					throw new RuntimeException( 'پوشهٔ «' . dirname( $name ) . '» ساخته نشد. اجازهٔ نوشتن را بررسی کنید.' );
				}
				$made[ $folder ] = true;
				if ( 8 === $entry['method'] || $entry['length'] <= Kooch_Zip_Writer::WHOLE ) {
					$data = $zip->content( $entry );
					$this->write( $name, preg_match( self::TEXT, $name ) ? $replacer->text( $data ) : $data );
				} elseif ( ! $zip->copy( $entry, $this->dir . '/' . $name, $this->state['open'], $pace ) ) {
					return; // The rest of this file comes in the next step.
				}
				++$this->state['files'];
			}
			$this->state['at'] = $entry['next'];
		} while ( ! $pace->is_over() );
	}

	/**
	 * Settings of the new address, then open the door.
	 *
	 * @param array<string, mixed> $site     Manifest.
	 * @param Kooch_Replacer       $replacer Address rewriter.
	 */
	private function finish( array $site, $replacer ) {
		$db     = new Kooch_Import( $this->state['login'] );
		$prefix = $site['prefix'];
		$db->set_option( $prefix, 'home', $this->state['url'] );
		$db->set_option( $prefix, 'siteurl', $this->state['url'] );
		$db->set_option( $prefix, 'rewrite_rules', '' ); // WordPress writes them again on the first visit.
		if ( $this->state['visible'] ) {
			$db->set_option( $prefix, 'blog_public', '1' );
		}
		$off     = isset( $site['off'] ) ? $site['off'] : array(); // Cache, security and login plugins of the old host.
		$plugins = @unserialize( (string) $db->option( $prefix, 'active_plugins' ), array( 'allowed_classes' => false ) ); // phpcs:ignore -- a list of file names.
		if ( is_array( $plugins ) ) {
			$db->set_option( $prefix, 'active_plugins', serialize( array_values( array_diff( $plugins, array( 'kooch/kooch.php' ), array_column( $off, 'file' ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- WordPress' own format.
		}

		$short = array();
		foreach ( $site['tables'] as $table => $rows ) {
			$have = $db->count( $table );
			if ( $have !== $rows ) {
				$short[ $table ] = array( $rows, $have );
			}
		}
		$db->end( $prefix );

		// Hosts put their own welcome page here, and it would win over index.php.
		foreach ( array( 'index.html', 'index.htm', 'default.html', 'default.htm' ) as $name ) {
			if ( is_file( $this->dir . '/' . $name ) && rename( $this->dir . '/' . $name, $this->dir . '/' . $name . '.old' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- no WordPress here.
				$this->state['aside'][] = $name;
			}
		}
		$this->htaccess( $replacer->text( isset( $site['blocks'] ) ? $site['blocks'] : '' ), $this->state['unify'] );
		$this->guard();

		$pages = array();
		foreach ( $site['pages'] as $page ) {
			$pages[] = array( $page[0], $replacer->text( $page[1] ) );
		}
		$hosts = array();
		foreach ( $site['urls'] as $url ) {
			$hosts[] = (string) parse_url( $url, PHP_URL_HOST );
		}
		$this->state['report'] = array(
			'url'       => $this->state['url'],
			'from'      => $site['url'],
			'name'      => $site['name'],
			'tables'    => count( $site['tables'] ),
			'rows'      => array_sum( $site['tables'] ),
			'files'     => $this->state['files'],
			'changed'   => $this->state['changed'],
			'left'      => $this->state['left'],
			'short'     => $short,
			'dropped'   => $this->state['dropped'],
			'notes'     => $site['notes'],
			'aside'     => $this->state['aside'],
			'unify'     => $this->state['unify'],
			'loosened'  => false,
			'pages'     => $pages,
			'reminders' => $site['reminders'],
			'off'       => $off,
			'htaccess'  => $site['htaccess'],
			'seconds'   => time() - $this->state['started'],
			'hosts'     => array_values( array_unique( $hosts ) ),
		);
		$this->write( 'wp-config.php', $this->wp_config( $site, $replacer ) );
		Kooch_Util::chmod( $this->dir . '/wp-config.php', 0640 );
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $this->dir . '/wp-config.php', true ); // phpcs:ignore -- the closed-door version may be cached.
		}
		$this->state['phase'] = 'done';
	}

	/**
	 * The new site does not open. Rules may be the reason: first those of the old site go, at the second call the
	 * single address, too.
	 *
	 * @return array{report: array<string, mixed>}
	 * @throws RuntimeException When the installation is not finished.
	 */
	private function loosen() {
		if ( 'done' !== $this->state['phase'] ) {
			throw new RuntimeException( 'نصب هنوز تمام نشده است.' );
		}
		$unify = $this->state['unify'] && ! $this->state['report']['loosened'];
		$this->htaccess( '', $unify );
		$this->state['report']['loosened'] = true;
		$this->state['report']['unify']    = $unify;
		$this->save();
		return array( 'report' => $this->state['report'] );
	}

	/**
	 * Start over: take away everything this installer has made, and only that. The folder held no WordPress and
	 * the database nothing at all when it began, so WordPress' three folders and those tables are its
	 * own; from the site root only files that are in the archive go. The archive and the installer stay.
	 *
	 * @return array<string, mixed> «done» false: ask again.
	 */
	private function reset() {
		if ( 'new' === $this->state['phase'] ) {
			return array( 'done' => true ) + $this->look();
		}
		$pace = Kooch_Pace::step( isset( $_POST['seconds'] ) ? (int) $_POST['seconds'] : 5, 0 );
		$zip  = $this->zip();
		if ( 'reset' !== $this->state['phase'] ) {
			$site = $this->manifest( $zip );
			$this->write( 'wp-config.php', $this->door( $site['name'] ) );
			$this->state['phase'] = 'reset';
			$this->state['at']    = $zip->start;
			$this->save();
			$db = new Kooch_Import( $this->state['login'] );
			$db->drop( $site['prefix'] );
		}
		foreach ( array( 'wp-content', 'wp-includes', 'wp-admin' ) as $name ) {
			if ( ! $this->wipe( $this->dir . '/' . $name, $pace ) ) {
				return array( 'done' => false );
			}
		}
		while ( $entry = $zip->entry( $this->state['at'] ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition -- until the last entry.
			$name = $entry['name'];
			if ( Kooch_Zip_Reader::is_safe( $name ) && ! preg_match( '#^(?:wp-content|wp-includes|wp-admin|kooch-' . $this->config['token'] . ')/#', $name ) && is_file( $this->dir . '/' . $name ) ) {
				unlink( $this->dir . '/' . $name );
				for ( $folder = dirname( $name ); '.' !== $folder && @rmdir( $this->dir . '/' . $folder ); $folder = dirname( $folder ) ) { // phpcs:ignore -- only empty folders go.
					continue;
				}
			}
			$this->state['at'] = $entry['next'];
			if ( $pace->is_over() ) {
				$this->save();
				return array( 'done' => false );
			}
		}
		foreach ( $this->state['aside'] as $name ) {
			@rename( $this->dir . '/' . $name . '.old', $this->dir . '/' . $name ); // phpcs:ignore -- the host's welcome page; no harm when it is gone.
		}
		if ( null === $this->state['rules'] ) {
			@unlink( $this->dir . '/.htaccess' ); // phpcs:ignore -- may not have been written yet.
		} else {
			$this->write( '.htaccess', $this->state['rules'] );
		}
		unlink( $this->dir . '/wp-config.php' );
		$this->state = array(
			'phase' => 'new',
			'tries' => 0,
			'last'  => 0,
			'key'   => $this->state['key'],
			'made'  => isset( $this->state['made'] ) ? $this->state['made'] : '',
			'form'  => array(
				'make' => ! empty( $this->state['make'] ),
				'name' => $this->state['login']['name'],
				'user' => $this->state['login']['user'],
				'host' => $this->state['login']['host'],
				'url'  => $this->state['url'],
			),
		);
		$this->save();
		return array( 'done' => true ) + $this->look();
	}

	/**
	 * Delete a folder. Links are removed, never followed.
	 *
	 * @param string     $path Folder or file.
	 * @param Kooch_Pace $pace Pace.
	 * @return bool False to continue later.
	 * @throws RuntimeException When something cannot be deleted.
	 */
	private function wipe( $path, $pace ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			if ( ! @unlink( $path ) ) { // phpcs:ignore -- reported.
				throw new RuntimeException( 'فایل «' . basename( $path ) . '» پاک نشد. اجازهٔ نوشتن در پوشه را بررسی کنید.' );
			}
			return true;
		}
		if ( ! is_dir( $path ) ) {
			return true;
		}
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
			if ( $pace->is_over() || ! $this->wipe( $path . '/' . $name, $pace ) ) {
				return false;
			}
		}
		if ( ! @rmdir( $path ) ) { // phpcs:ignore -- reported.
			throw new RuntimeException( 'پوشهٔ «' . basename( $path ) . '» پاک نشد. اجازهٔ نوشتن در پوشه را بررسی کنید.' );
		}
		return true;
	}

	/**
	 * Progress for the screen.
	 *
	 * @return array<string, mixed>
	 */
	private function view() {
		$phase = $this->state['phase'];
		$out   = array( 'phase' => $phase );
		if ( 'done' === $phase ) {
			$out['progress'] = 1;
			$out['report']   = $this->state['report'];
		} elseif ( 'new' !== $phase && 'reset' !== $phase ) {
			$zip  = $this->zip();
			$site = $this->manifest( $zip );
			$rows = max( 1, array_sum( $site['tables'] ) );
			$out += array(
				'table'    => $this->state['table'],
				'rows'     => array( $this->state['rows'], $rows ),
				'files'    => array( $this->state['files'], $site['files'] ),
				'progress' => 'database' === $phase ? 0.3 * min( 1, $this->state['rows'] / $rows ) : ( 'files' === $phase ? 0.3 + 0.68 * min( 1, $this->state['files'] / max( 1, $site['files'] ) ) : 0.98 ),
			);
		}
		return $out;
	}

	/**
	 * Delete the installer, the archive and everything it wrote for itself.
	 *
	 * @return array{left: string[]}
	 * @throws RuntimeException When the installation is not finished.
	 */
	private function clean() {
		if ( 'done' !== $this->state['phase'] ) {
			throw new RuntimeException( 'نصب هنوز تمام نشده است.' );
		}
		$left = array();
		foreach ( array( $this->config['file'], 'wp-content/mu-plugins/kooch-cleanup.php', basename( $this->state_file() ) . '.lock', basename( $this->state_file() ), basename( $this->self ) ) as $name ) {
			if ( is_file( $this->dir . '/' . $name ) && ! @unlink( $this->dir . '/' . $name ) ) { // phpcs:ignore -- reported.
				$left[] = $name;
			}
		}
		return array( 'left' => $left );
	}

	/**
	 * Open the archive. Its password, when it has one, comes with every request and is not kept on the host.
	 *
	 * @return Kooch_Zip_Reader
	 */
	private function zip() {
		return new Kooch_Zip_Reader( $this->archive(), Kooch_Cipher::tidy( isset( $_POST['secret'] ) ? (string) $_POST['secret'] : '' ) );
	}

	/**
	 * Archive of this package. A browser may have renamed the download («… (1).zip»), so any ZIP with the
	 * right mark is taken.
	 *
	 * @return string
	 * @throws RuntimeException When it is not here.
	 */
	private function archive() {
		$file = $this->dir . '/' . $this->config['file'];
		if ( is_file( $file ) ) {
			return $file;
		}
		foreach ( (array) @scandir( $this->dir ) as $other ) { // phpcs:ignore -- an unreadable folder holds nothing.
			$other = $this->dir . '/' . $other;
			if ( '.zip' !== strtolower( substr( $other, -4 ) ) ) {
				continue;
			}
			$tail = (string) file_get_contents( $other, false, null, max( 0, filesize( $other ) - 60 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file.
			if ( false !== strpos( $tail, 'kooch:' . $this->config['token'] . ':' ) ) {
				$this->config['file'] = basename( $other );
				return $other;
			}
		}
		throw new RuntimeException( 'فایل زیپ این بسته کنار اینستالر نیست یا آپلودش تمام نشده. نام فایل: ' . $this->config['file'], 404 );
	}

	/**
	 * Manifest of the archive.
	 *
	 * @param Kooch_Zip_Reader $zip Archive.
	 * @return array<string, mixed>
	 * @throws RuntimeException When the archive belongs to another installer.
	 */
	private function manifest( $zip ) {
		$mark = explode( ':', $zip->comment );
		if ( 3 !== count( $mark ) || $mark[1] !== $this->config['token'] ) {
			throw new RuntimeException( 'این فایل زیپ مال این اینستالر نیست. هر دو فایل را از یک بسته دانلود کنید.' );
		}
		$data = json_decode( $zip->content( $zip->entry( $zip->start + (int) $mark[2] ) ), true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'مشخصات بسته خوانده نشد. زیپ را دوباره آپلود کنید.' );
		}
		return $data;
	}

	/**
	 * Database login from the form.
	 *
	 * @return array{host: string, name: string, user: string, pass: string}
	 * @throws RuntimeException When a field is empty.
	 */
	private function login() {
		$out = array();
		foreach ( array( 'host', 'name', 'user', 'pass' ) as $field ) {
			$out[ $field ] = isset( $_POST[ $field ] ) ? (string) $_POST[ $field ] : '';
		}
		$out['host'] = '' === trim( $out['host'] ) ? 'localhost' : trim( $out['host'] );
		$out['name'] = trim( $out['name'] );
		$out['user'] = trim( $out['user'] );
		if ( '' === $out['name'] || '' === $out['user'] ) {
			throw new RuntimeException( 'نام پایگاه داده و نام کاربری را وارد کنید.', 422 );
		}
		return $out;
	}

	/**
	 * Address of the folder this file was opened in.
	 *
	 * @return string
	 */
	private function here() {
		$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( $_SERVER['HTTPS'] ) ) || $this->behind_https() || ( isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) $_SERVER['SERVER_PORT'] );
		$host  = isset( $_SERVER['HTTP_HOST'] ) && preg_match( '/^[A-Za-z0-9.\-]+(?::\d+)?$/', $_SERVER['HTTP_HOST'] ) ? strtolower( $_SERVER['HTTP_HOST'] ) : 'example.com';
		return ( $https ? 'https' : 'http' ) . '://' . $host . rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' );
	}

	/**
	 * Whether a CDN in front of the host does the https part.
	 *
	 * @return bool
	 */
	private function behind_https() {
		return isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( strtok( $_SERVER['HTTP_X_FORWARDED_PROTO'], ',' ) );
	}

	/**
	 * Temporary wp-config.php: every WordPress address answers 503 with a short page.
	 *
	 * @param string $name Site name.
	 * @return string
	 */
	private function door( $name ) {
		$html = Kooch_Page::html( $name, 'سایت در حال جابه‌جایی است', 'چند دقیقهٔ دیگر همین‌جا برگردید.' );
		return self::DOOR . "\nhttp_response_code( 503 );\nheader( 'Retry-After: 300' );\nheader( 'Cache-Control: no-store' );\nexit( " . var_export( $html, true ) . " );\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- quoted text for the file.
	}

	/**
	 * The real wp-config.php.
	 *
	 * @param array<string, mixed> $site     Manifest.
	 * @param Kooch_Replacer       $replacer Address rewriter.
	 * @return string
	 */
	private function wp_config( array $site, $replacer ) {
		$define = function ( $name, $value ) {
			return "define( '" . $name . "', " . var_export( $value, true ) . " );\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- code for the file.
		};
		$login  = $this->state['login'];
		$code   = "<?php\n/**\n * پیکربندی وردپرس؛ ساختهٔ کوچ در " . gmdate( 'Y-m-d' ) . ".\n */\n\n";
		$code  .= $define( 'DB_NAME', $login['name'] ) . $define( 'DB_USER', $login['user'] ) . $define( 'DB_PASSWORD', $login['pass'] ) . $define( 'DB_HOST', $login['host'] ) . $define( 'DB_CHARSET', 'utf8mb4' ) . $define( 'DB_COLLATE', '' );
		$code  .= "\n// Same keys as on the old site: some plugins encrypt their settings with them.\n";
		foreach ( $site['keys'] as $name => $value ) {
			$code .= $define( $name, $value );
		}
		$code .= "\n\$table_prefix = " . var_export( $site['prefix'], true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- code for the file.
		if ( $site['constants'] ) {
			$code .= "\n// Settings carried over from the old wp-config.php.\n";
			foreach ( $site['constants'] as $name => $value ) {
				if ( preg_match( '/^[A-Za-z_]\w*$/', $name ) ) {
					$code .= $define( $name, is_string( $value ) ? $replacer->text( $value ) : $value );
				}
			}
		}
		if ( ! isset( $site['constants']['WP_MEMORY_LIMIT'] ) && Kooch_Pace::memory() > 0 && Kooch_Pace::memory() < 268435456 ) {
			$code .= "\n// This host gives PHP little memory; WordPress asks for more where it may.\n" . $define( 'WP_MEMORY_LIMIT', '256M' );
		}
		$code .= "\n" . $define( 'WP_DEBUG', false );
		if ( $this->behind_https() && 0 === strpos( $this->state['url'], 'https://' ) ) {
			$code .= "\n// A CDN in front of this host does the https part.\nif ( isset( \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) {\n\t\$_SERVER['HTTPS'] = 'on';\n}\n";
		}
		return $code . "\nif ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\n\nrequire_once ABSPATH . 'wp-settings.php';\n";
	}

	/**
	 * Write .htaccess: the lines the host has put there (its PHP version), rules carried over from the old site,
	 * the single address, and WordPress' block. Servers without .htaccess get the single address as a plugin.
	 *
	 * @param string $blocks Rules of the old site's theme and plugins.
	 * @param bool   $unify  Send every visitor to one form of the address.
	 */
	private function htaccess( $blocks, $unify ) {
		$path  = rtrim( (string) parse_url( $this->state['url'], PHP_URL_PATH ), '/' ) . '/'; // phpcs:ignore WordPress.WP.AlternativeFunctions -- no WordPress here.
		$core  = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase $path\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$path}index.php [L]\n</IfModule>\n# END WordPress";
		$host  = trim( preg_replace( '/# BEGIN WordPress\b.*?# END WordPress/s', '', (string) $this->state['rules'] ) );
		$rules = $unify ? $this->address_rules() : '';
		$file  = $this->dir . '/wp-content/mu-plugins/kooch-address.php';
		if ( '' !== $rules && ! preg_match( '/apache|litespeed/i', isset( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : '' ) ) {
			if ( is_dir( dirname( $file ) ) || @mkdir( dirname( $file ), 0755 ) ) { // phpcs:ignore -- the site works without it.
				$this->write( 'wp-content/mu-plugins/kooch-address.php', $this->address_plugin() );
			}
			$rules = '';
		} elseif ( is_file( $file ) ) {
			unlink( $file );
		}
		$this->write( '.htaccess', implode( "\n\n", array_filter( array( $host, trim( $blocks ), $rules, $core ) ) ) . "\n" );
	}

	/**
	 * The other form of the site's host (with or without www) and whether http may be sent to https. That is
	 * done only when this very page came over https: otherwise the certificate is not there yet, or a CDN hides
	 * it, and the site would redirect for ever.
	 *
	 * @return array{twin: string, https: bool, to: string}
	 */
	private function address() {
		$url  = parse_url( $this->state['url'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- no WordPress here.
		$name = isset( $url['port'] ) || ! strpos( $url['host'], '.' ) || preg_match( '/^[\d.]+$/', $url['host'] ) ? '' : strtolower( $url['host'] );
		return array(
			'twin'  => '' === $name ? '' : ( 0 === strpos( $name, 'www.' ) ? substr( $name, 4 ) : 'www.' . $name ),
			'https' => 'https' === $url['scheme'] && 0 === strpos( $this->here(), 'https://' ),
			'to'    => $url['scheme'] . '://' . $url['host'] . ( isset( $url['port'] ) ? ':' . $url['port'] : '' ),
		);
	}

	/**
	 * Rules for one form of the address. Only pages that are read are redirected: a bank's POST must arrive.
	 * «.well-known» is left alone for the renewal of the certificate; THE_REQUEST still names it after
	 * WordPress' rules have turned a missing file into index.php.
	 *
	 * @return string
	 */
	private function address_rules() {
		$a    = $this->address();
		$read = "RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$\n";
		$to   = 'RewriteRule ^ ' . $a['to'] . "%{REQUEST_URI} [R=301,L]\n";
		$out  = '' === $a['twin'] ? '' : $read . 'RewriteCond %{HTTP_HOST} ^' . preg_quote( $a['twin'] ) . "$ [NC]\n" . $to; // phpcs:ignore WordPress.PHP.PregQuoteDelimiter -- an Apache rule has none.
		$out .= ! $a['https'] ? '' : $read . "RewriteCond %{HTTPS} !=on\nRewriteCond %{SERVER_PORT} !=443\nRewriteCond %{HTTP:X-Forwarded-Proto} !=https\nRewriteCond %{THE_REQUEST} !\\s/\\.well-known/\n" . $to;
		return '' === $out ? '' : "# BEGIN Kooch address\n<IfModule mod_rewrite.c>\nRewriteEngine On\n" . $out . "</IfModule>\n# END Kooch address";
	}

	/**
	 * The same as a must-use plugin, for nginx and others.
	 *
	 * @return string
	 */
	private function address_plugin() {
		$a     = $this->address();
		$twin  = var_export( $a['twin'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- code for the file.
		$https = var_export( $a['https'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- same.
		$to    = var_export( $a['to'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- same.
		return <<<PHP
<?php
/**
 * Plugin Name: کوچ: نشانی یکتای سایت
 * Description: http را به https و نشانی با و بدون www را به یکی می‌فرستد. اگر این کار را در تنظیمات هاست انجام دادید، این فایل را پاک کنید.
 */

defined( 'ABSPATH' ) || exit;

if ( isset( \$_SERVER['HTTP_HOST'], \$_SERVER['REQUEST_URI'], \$_SERVER['REQUEST_METHOD'] ) && in_array( \$_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) && 'cli' !== PHP_SAPI ) {
	\$kooch_secure = is_ssl() || ( isset( \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === \$_SERVER['HTTP_X_FORWARDED_PROTO'] );
	if ( $twin === strtolower( \$_SERVER['HTTP_HOST'] ) || ( $https && ! \$kooch_secure ) ) {
		header( 'Location: ' . $to . \$_SERVER['REQUEST_URI'], true, 301 );
		exit;
	}
}

PHP;
	}

	/**
	 * A must-use plugin that reminds the owner of the installer files, and deletes them after a day. The
	 * archive holds the whole database; it must not stay on a public host because a tab was closed. While it is
	 * there it also holds back automatic updates: the owner checks the same site that was packed, not one that
	 * WordPress has changed in its first minute. On the first visit it lets Rank Math make tables that the old
	 * site did not have.
	 */
	private function guard() {
		$files = var_export( array( basename( $this->self ), $this->config['file'], basename( $this->state_file() ), basename( $this->state_file() ) . '.lock' ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- code for the file.
		$until = time() + 86400;
		$code  = <<<PHP
<?php
/**
 * Plugin Name: کوچ: پاک‌سازی فایل‌های نصب
 * Description: فایل‌های اینستالر را یک روز بعد از نصب پاک می‌کند و بعد خودش هم حذف می‌شود. تا آن موقع جلوی به‌روزرسانی خودکار را می‌گیرد.
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'automatic_updater_disabled', '__return_true' );

// Rank Math makes its tables when a part of it is switched on by hand, not when its settings were imported.
// Such a site brings no tables, and every page logs a database error. Its own function adds only what is missing.
add_action(
	'init',
	static function () {
		\$parts = get_option( 'rank_math_modules' );
		if ( ! is_array( \$parts ) || ! is_callable( array( 'RankMath\\Installer', 'create_tables' ) ) ) {
			return;
		}
		global \$wpdb;
		foreach ( array( '404-monitor' => 'rank_math_404_logs', 'redirections' => 'rank_math_redirections', 'link-counter' => 'rank_math_internal_links' ) as \$part => \$table ) {
			if ( in_array( \$part, \$parts, true ) && ! \$wpdb->get_var( \$wpdb->prepare( 'SHOW TABLES LIKE %s', \$wpdb->esc_like( \$wpdb->prefix . \$table ) ) ) ) {
				RankMath\\Installer::create_tables( array( \$part ) );
			}
		}
	},
	1
);

add_action(
	'admin_init',
	static function () {
		\$files = array_filter( array_map( static function ( \$name ) { return ABSPATH . \$name; }, $files ), 'is_file' );
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! \$files || time() > $until || ( isset( \$_GET['kooch_clean'] ) && check_admin_referer( 'kooch_clean' ) ) ) {
			array_map( 'wp_delete_file', \$files );
			wp_delete_file( __FILE__ );
			return;
		}
		add_action(
			'admin_notices',
			static function () {
				echo '<div class="notice notice-warning"><p>فایل‌های نصب سایت هنوز روی هاست‌اند و یک نسخهٔ کامل از اطلاعات سایت در آن‌هاست. <a href="' . esc_url( wp_nonce_url( admin_url( '?kooch_clean=1' ), 'kooch_clean' ) ) . '">همین حالا پاکشان کن</a></p></div>';
			}
		);
	}
);

PHP;
		if ( is_dir( $this->dir . '/wp-content/mu-plugins' ) || @mkdir( $this->dir . '/wp-content/mu-plugins', 0755 ) ) { // phpcs:ignore -- only a reminder.
			$this->write( 'wp-content/mu-plugins/kooch-cleanup.php', $code );
		}
	}

	/**
	 * Write a file of the site.
	 *
	 * @param string $name Path from the site root.
	 * @param string $data Content.
	 * @throws RuntimeException When it fails.
	 */
	private function write( $name, $data ) {
		if ( strlen( $data ) !== @file_put_contents( $this->dir . '/' . $name, $data ) ) { // phpcs:ignore -- reported.
			throw new RuntimeException( 'فایل «' . $name . '» نوشته نشد. فضای خالی و اجازهٔ نوشتن هاست را بررسی کنید و «ادامه» را بزنید.' );
		}
	}

	/**
	 * Path of the progress file.
	 *
	 * @return string
	 */
	private function state_file() {
		return $this->dir . '/kooch-' . $this->config['token'] . '.php';
	}

	/**
	 * Save the progress.
	 */
	private function save() {
		Kooch_Util::write_json( $this->state_file(), $this->state );
	}

	/**
	 * Print the screen. Its style and script follow the code of this file.
	 */
	private function page() {
		$raw                  = (string) file_get_contents( $this->self, false, null, (int) constant( '__COMPILER_HALT_OFFSET__' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this file.
		list( $css, $script ) = explode( "\n/*kooch:script*/\n", $raw, 2 );
		$nonce                = base64_encode( random_bytes( 16 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- CSP nonce.
		header( 'Content-Type: text/html; charset=utf-8' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; font-src data:; img-src data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" );
		echo '<!DOCTYPE html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>کوچ: نصب سایت</title><style>', $css, '</style></head><body><div id="kooch"><noscript>برای نصب، جاوااسکریپت مرورگر باید روشن باشد.</noscript></div><script nonce="', $nonce, '">window.KOOCH=', json_encode(
			array(
				'host'   => preg_replace( '#^https?://#', '', $this->here() ),
				'locked' => '' !== $this->config['code'],
				'about'  => array( // For the error report: versions only, nothing that names this host.
					'kooch'  => $this->config['version'],
					'php'    => PHP_VERSION,
					'server' => (string) strtok( isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '', ' ' ),
				),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
		), ';', $script, '</script></body></html>';
	}
}
