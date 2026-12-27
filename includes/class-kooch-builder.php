<?php
/**
 * Builds a package in many short steps: look at the files, wait for the owner's choice, write the database
 * and the files into one ZIP. The browser asks for one step after another, or the site itself while nobody looks
 * (Kooch_Background); a step that dies is simply asked for again and continues from the last saved position.
 *
 * Each package has its own folder with an unguessable name under uploads/kooch-…/. The archive is served as
 * a plain file, so the web server handles slow and resumed downloads; its name is the secret.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Package builder.
 */
class Kooch_Builder {

	/**
	 * Days a package is kept. It holds customer data, so it must not lie around.
	 */
	public const KEEP_DAYS = 7;

	/**
	 * Hook of the daily clean-up.
	 */
	public const CRON = 'kooch_expire';

	/**
	 * Option with the time at which the database of the last finished package began to be read. It outlives the package:
	 * the owner may delete that, or be late with closing the site.
	 */
	private const PACKED = 'kooch_packed';

	/**
	 * Phases in which there is something to do. In «ready» the owner has to choose first.
	 */
	private const WORK = array( 'scan', 'database', 'files', 'finish' );

	/**
	 * Steps in a row that may fail while nobody looks. Then only the owner can go on.
	 */
	private const TRIES = 10;

	/**
	 * Files and folders of the site root that belong to the host, are backups, or are left over from an installer
	 * («kooch-….php» is its progress file and holds the database login of this host).
	 */
	private const ROOT = '#^(?:wp-config\.php|\.htaccess|\.user\.ini|php\.ini|installer[^/]*\.php|kooch-[0-9a-f]{16}\.php(?:\.lock|\.tmp)?|\.well-known|cgi-bin|\.maintenance|[^/]+\.(?:zip|gz|tar|tgz|rar|7z|sql|wpress|jpa|daf))$#i';

	/**
	 * Caches, logs, backups and files other plugins make again by themselves. «uploads/enteghalino» is what Enteghalino
	 * has imported or exported: raw customer data and a second copy of the media.
	 */
	private const CONTENT = '#^wp-content/(?:cache|upgrade|upgrade-temp-backup|litespeed|wflogs|wp-rocket-config|ai1wm-backups|updraft|backups-dup-(?:lite|pro)|wpvividbackups|backup[^/]*|debug\.log|(?:object|advanced)-cache\.php|plugins/kooch|uploads/(?:wc-logs|cache|enteghalino|kooch-[0-9a-f]+))$#i';

	/**
	 * Left out wherever they are.
	 */
	private const ANYWHERE = array( '.git', '.svn', '.DS_Store', 'Thumbs.db', 'error_log' );

	/**
	 * Start a new package. An unfinished one is dropped.
	 *
	 * @return string Package id.
	 */
	public static function create(): string {
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$old = Kooch_Util::read_json( $dir . '/job.php' );
			if ( ! $old || 'done' !== $old['phase'] ) {
				self::delete( basename( $dir ) );
			}
		}
		$id = bin2hex( random_bytes( 12 ) );
		wp_mkdir_p( self::root() . '/' . $id );
		self::save(
			array(
				'id'      => $id,
				'token'   => bin2hex( random_bytes( 8 ) ),
				'key'     => bin2hex( random_bytes( 16 ) ), // Opens Kooch_Background::work().
				'turn'    => 0, // Steps done.
				'tries'   => 0, // Steps begun in the background since the last one that was finished.
				'phase'   => 'scan',
				'created' => time(),
				'dirs'    => array( '' ),
				'list'    => 0,
				'files'   => 0,
				'bytes'   => 0,
				'sizes'   => array(),
				'notes'   => array(),
				'left'    => array(),
			)
		);
		return $id;
	}

	/**
	 * Continue after the owner has seen the scan.
	 *
	 * @param string   $id     Package id.
	 * @param string[] $skip   Folders to leave behind.
	 * @param bool     $locked Encrypt the package with a new password.
	 */
	public static function confirm( string $id, array $skip, bool $locked ): void {
		$job = self::job( $id );
		if ( 'ready' !== $job['phase'] ) {
			return;
		}
		$allowed     = array_column( $job['optional'], 'bytes', 'path' );
		$job['skip'] = array_values( array_intersect( $skip, array_keys( $allowed ) ) );
		foreach ( $job['skip'] as $path ) {
			$job['bytes'] -= $allowed[ $path ];
		}
		$slug        = sanitize_file_name( strtok( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.' ) );
		$job['file'] = $slug . '-' . wp_date( 'Ymd', $job['created'], new DateTimeZone( 'UTC' ) ) . '-' . bin2hex( random_bytes( 12 ) ) . '.zip';
		// Without a password the installer opens for whoever knows its address, so that is made unguessable.
		$job['locked'] = $locked;
		$job['code']   = $locked ? Kooch_Cipher::password() : '';
		$job['name']   = $locked ? 'installer.php' : 'installer-' . bin2hex( random_bytes( 5 ) ) . '.php';
		$job['zip']    = array();
		$job['at']     = 0; // Byte in the file list.
		$job['did']    = 0; // Bytes packed.
		$job['part']   = 0;
		$job['rows']   = array();
		$job['next']   = null;
		$job['since']  = time(); // What is ordered from now on may be missing in the package.

		$job['phase'] = 'database';
		self::save( $job );
	}

	/**
	 * Do one step.
	 *
	 * @param string $id      Package id.
	 * @param int    $seconds Seconds the browser wants to wait.
	 * @param int    $level   Pace the browser asks for, see Kooch_Pace.
	 * @param int    $turn    In the background: steps done when this one was asked for. It waits for a request that is
	 *                        still at work, and does nothing when that one has done the step.
	 * @return array<string, mixed>|null What the screen shows, or null when another request is at it.
	 * @throws RuntimeException When the step fails; code 507 when the disk is (nearly) full.
	 */
	public static function step( string $id, int $seconds, int $level, ?int $turn = null ): ?array {
		self::job( $id ); // Refuses an unknown id.
		$lock = Kooch_Util::lock( self::dir( $id ) . '/lock', null !== $turn );
		if ( ! $lock ) {
			return null;
		}
		$job = self::job( $id ); // Read under the lock: the step before may have saved a moment ago.
		if ( null !== $turn && ( $turn !== $job['turn'] || ! in_array( $job['phase'], self::WORK, true ) ) ) {
			return null;
		}
		if ( null !== $turn ) { // Counted before anything else: a step that gets killed cannot count itself.
			++$job['tries'];
			self::save( $job );
		}
		wp_raise_memory_limit( 'admin' );
		$pace = Kooch_Pace::step( $seconds, $level );
		try {
			if ( 'scan' === $job['phase'] ) {
				$job = self::scan( $job, $pace );
			} elseif ( in_array( $job['phase'], array( 'database', 'files', 'finish' ), true ) ) {
				$job = self::pack( $job, $pace );
			}
			$job['turn']  = ( $job['turn'] ?? 0 ) + 1;
			$job['tries'] = 0;
			unset( $job['trouble'] );
			self::save( $job );
		} catch ( RuntimeException $e ) {
			if ( 507 !== $e->getCode() ) {
				throw $e;
			}
			self::remove( $id ); // Give the space back at once: the running site needs it.
			throw new RuntimeException( esc_html__( 'فضای هاست داشت تمام می‌شد. بستهٔ نیمه‌کاره پاک شد تا سایت از کار نیفتد. فضا خالی کنید یا پوشه‌های بیشتری را کنار بگذارید و دوباره بسازید.', 'kooch' ), 507 );
		}
		if ( 'done' === $job['phase'] ) { // Only now: until this is saved, a killed step needs them to try again.
			wp_delete_file( self::dir( $id ) . '/files.txt' );
			wp_delete_file( self::dir( $id ) . '/' . $job['file'] . '.dir' );
			wp_delete_file( self::dir( $id ) . '/away' );
		}
		return self::view( $job ) + array(
			'level' => $pace->level,
			'spent' => $pace->spent(),
		);
	}

	/**
	 * Pack until the time is up.
	 *
	 * @param array<string, mixed> $job  Job.
	 * @param Kooch_Pace           $pace Pace.
	 * @return array<string, mixed>
	 */
	private static function pack( array $job, Kooch_Pace $pace ): array {
		Kooch_Pace::check_disk( self::root() );
		$zip           = new Kooch_Zip_Writer( self::dir( $job['id'] ) . '/' . $job['file'], $job['zip'] );
		$zip->squeeze  = Kooch_Pace::SQUEEZE[ $pace->level ];
		$zip->password = empty( $job['locked'] ) ? '' : $job['code'];
		while ( 'done' !== $job['phase'] && ! $pace->is_over() ) {
			if ( 'database' === $job['phase'] ) {
				$job = self::pack_table( $job, $zip );
			} else {
				$job = 'files' === $job['phase'] ? self::pack_files( $job, $zip, $pace ) : self::finish( $job, $zip );
			}
		}
		if ( 'done' !== $job['phase'] ) {
			$job['zip'] = $zip->state();
		}
		return $job;
	}

	/**
	 * What the screen shows of a job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	public static function view( array $job ): array {
		$out = array(
			'id'         => $job['id'],
			'phase'      => $job['phase'],
			'created'    => $job['created'],
			'background' => ! empty( $job['background'] ),
			'files'      => $job['files'],
			'bytes'      => $job['bytes'],
			'notes'      => $job['notes'],
		);
		if ( ( $job['tries'] ?? 0 ) >= self::TRIES ) {
			$out['stalled'] = $job['trouble'] ?? __( 'هاست چند بار پشت سر هم ساخت را وسط کار قطع کرد. «ادامه» را بزنید تا از همان‌جا دنبال شود.', 'kooch' );
		}
		if ( 'ready' === $job['phase'] ) {
			$out += array(
				'groups'   => $job['groups'],
				'optional' => $job['optional'],
				'left'     => $job['left'],
				'late'     => $job['late'],
				'off'      => $job['off'],
				'free'     => $job['free'],
			);
		} elseif ( 'done' === $job['phase'] ) {
			$out += array(
				'expires'   => $job['created'] + self::KEEP_DAYS * DAY_IN_SECONDS,
				'code'      => $job['code'],
				'file'      => $job['file'],
				'name'      => $job['name'] ?? 'installer.php',
				'size'      => $job['size'],
				'archive'   => self::url() . '/' . $job['id'] . '/' . $job['file'],
				'installer' => add_query_arg(
					array(
						'action' => 'kooch_installer',
						'id'     => $job['id'],
						'nonce'  => wp_create_nonce( 'kooch' ),
					),
					admin_url( 'admin-post.php' )
				),
			);
		} elseif ( 'scan' !== $job['phase'] ) {
			$rows          = max( 1, array_sum( array_column( $job['tables'], 'bytes' ) ) );
			$ahead         = array_sum( array_column( array_slice( $job['tables'], $job['table'] ), 'bytes' ) );
			$out['tables'] = array( $job['table'], count( $job['tables'] ) );
			$out['did']    = $job['did'];
			$out['name']   = $job['name'] ?? 'installer.php';
			// The database is small but slow per byte, so it gets a fixed share of the bar.
			$out['progress'] = 'database' === $job['phase'] ? 0.15 * ( 1 - $ahead / $rows ) : 0.15 + 0.85 * min( 1, $job['did'] / max( 1, $job['bytes'] ) );
		}
		return $out;
	}

	/**
	 * Finished packages, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function packages(): array {
		$out = array();
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$job = Kooch_Util::read_json( $dir . '/job.php' );
			if ( $job && 'done' === $job['phase'] ) {
				$out[] = self::view( $job );
			}
		}
		usort( $out, static fn( array $a, array $b ): int => $b['created'] <=> $a['created'] );
		return $out;
	}

	/**
	 * When the database of the last finished package began to be read.
	 *
	 * @return int Unix time; 0 when no package was ever made.
	 */
	public static function packed(): int {
		$since = (int) get_option( self::PACKED );
		return $since ? $since : (int) ( self::packages()[0]['created'] ?? 0 ); // A package of an older version left no note.
	}

	/**
	 * The package that is being built, or waits for the owner's choice. A choice left open for an hour does not count:
	 * the list of files is old by then, and what was uploaded since would be missing.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function unfinished(): ?array {
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$job = Kooch_Util::read_json( $dir . '/job.php' );
			if ( $job && 'done' !== $job['phase'] && ( 'ready' !== $job['phase'] || (int) @filemtime( $dir . '/job.php' ) > time() - HOUR_IN_SECONDS ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- may be deleted this moment.
				return self::view( $job );
			}
		}
		return null;
	}

	/**
	 * What the background has to know about the package that is being built.
	 *
	 * @return array{id: string, turn: int, tries: int, quiet: bool}|null Quiet: nobody has saved a step for a minute, longer
	 *                                                                    than a screen ever rests. Null when there is
	 *                                                                    nothing to do, or it has failed too often.
	 */
	public static function working(): ?array {
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$job = Kooch_Util::read_json( $dir . '/job.php' );
			if ( $job && isset( $job['turn'] ) && in_array( $job['phase'], self::WORK, true ) && $job['tries'] < self::TRIES ) {
				clearstatcache( true, $dir . '/job.php' );
				return array(
					'id'    => $job['id'],
					'turn'  => $job['turn'],
					'tries' => $job['tries'],
					'quiet' => (int) @filemtime( $dir . '/job.php' ) < time() - MINUTE_IN_SECONDS, // phpcs:ignore WordPress.PHP.NoSilencedErrors -- may be deleted this moment.
				);
			}
		}
		return null;
	}

	/**
	 * Remember that the screen was closed or put away.
	 *
	 * @param string $id    Package id.
	 * @param string $visit Name of the stay on the screen that has ended; empty when nobody knows.
	 */
	public static function leave( string $id, string $visit ): void {
		self::job( $id ); // Refuses an unknown id.
		@file_put_contents( self::dir( $id ) . '/away', $visit ); // phpcs:ignore -- a mark beside the job, written without its lock; the package may be deleted this moment.
	}

	/**
	 * A screen asks for a step, so it is there. A late request of the stay that has just ended does not count.
	 *
	 * @param string $id    Package id.
	 * @param string $visit Name of the stay on the screen.
	 */
	public static function back( string $id, string $visit ): void {
		if ( self::is_alone( $id ) && ( '' === $visit || @file_get_contents( self::dir( $id ) . '/away' ) !== $visit ) ) { // phpcs:ignore -- another screen may take it away this moment.
			wp_delete_file( self::dir( $id ) . '/away' );
		}
	}

	/**
	 * Whether no screen is looking after a package.
	 *
	 * @param string $id Package id.
	 * @return bool
	 */
	public static function is_alone( string $id ): bool {
		return preg_match( '/^[0-9a-f]{24}$/', $id ) && file_exists( self::dir( $id ) . '/away' );
	}

	/**
	 * Key for requests of this site to itself.
	 *
	 * @param string $id Package id.
	 * @return string Empty when there is no such package, or it was begun by an older version.
	 */
	public static function key( string $id ): string {
		try {
			return self::job( $id )['key'] ?? '';
		} catch ( RuntimeException $e ) {
			return '';
		}
	}

	/**
	 * Whether a key belongs to a package.
	 *
	 * @param string $id  Package id.
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_key( string $id, string $key ): bool {
		$right = self::key( $id );
		return '' !== $right && hash_equals( $right, $key );
	}

	/**
	 * Remember whether this host lets the site work in the background.
	 *
	 * @param string $id      Package id.
	 * @param bool   $allowed Whether it does.
	 */
	public static function allow_background( string $id, bool $allowed ): void {
		self::change( $id, 'background', $allowed );
	}

	/**
	 * Remember why a step has failed in the background.
	 *
	 * @param string $id   Package id.
	 * @param string $text Reason.
	 * @return bool False when the package is gone.
	 */
	public static function trouble( string $id, string $text ): bool {
		try {
			self::change( $id, 'trouble', $text );
			return true;
		} catch ( RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Change one value of a job, between two steps.
	 *
	 * @param string      $id    Package id.
	 * @param string      $name  Name.
	 * @param string|bool $value Value.
	 */
	private static function change( string $id, string $name, $value ): void {
		self::job( $id ); // Refuses an unknown id.
		$lock         = Kooch_Util::lock( self::dir( $id ) . '/lock', true );
		$job          = self::job( $id );
		$job[ $name ] = $value;
		self::save( $job );
		unset( $lock ); // Held until here.
	}

	/**
	 * A job by id.
	 *
	 * @param string $id Package id.
	 * @return array<string, mixed>
	 * @throws RuntimeException When there is none.
	 */
	public static function job( string $id ): array {
		$job = preg_match( '/^[0-9a-f]{24}$/', $id ) ? Kooch_Util::read_json( self::dir( $id ) . '/job.php' ) : null;
		if ( ! $job ) {
			throw new RuntimeException( esc_html__( 'این بسته پیدا نشد. صفحه را تازه کنید و دوباره بسازید.', 'kooch' ) );
		}
		return $job;
	}

	/**
	 * Delete a package. A step that is running in the background ends first: it would write into a folder that is gone.
	 *
	 * @param string $id Package id.
	 */
	public static function delete( string $id ): void {
		if ( ! preg_match( '/^[0-9a-f]{24}$/', $id ) || ! is_dir( self::dir( $id ) ) ) {
			return;
		}
		$lock = Kooch_Util::lock( self::dir( $id ) . '/lock', true );
		self::remove( $id );
		unset( $lock ); // Held until here.
	}

	/**
	 * Delete the files of a package.
	 *
	 * @param string $id Package id, already checked.
	 */
	private static function remove( string $id ): void {
		foreach ( (array) glob( self::dir( $id ) . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		@rmdir( self::dir( $id ) ); // phpcs:ignore -- an empty folder left behind does no harm.
	}

	/**
	 * Delete packages past their days.
	 */
	public static function expire(): void {
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$job = Kooch_Util::read_json( $dir . '/job.php' );
			if ( ! $job || $job['created'] < time() - self::KEEP_DAYS * DAY_IN_SECONDS ) {
				self::delete( basename( $dir ) );
			}
		}
	}

	/**
	 * Delete everything the plugin has made.
	 */
	public static function purge(): void {
		foreach ( glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			self::delete( basename( $dir ) );
		}
		wp_delete_file( self::root() . '/index.php' );
		@rmdir( self::root() ); // phpcs:ignore -- see delete().
		delete_option( 'kooch_dir' );
		delete_option( self::PACKED );
	}

	/**
	 * Walk the folders and list the files. The list is a text file; only totals stay in the job.
	 *
	 * @param array<string, mixed> $job  Job.
	 * @param Kooch_Pace           $pace Pace.
	 * @return array<string, mixed>
	 * @throws RuntimeException When the disk is full.
	 */
	private static function scan( array $job, Kooch_Pace $pace ): array {
		$list = fopen( self::dir( $job['id'] ) . '/files.txt', 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- resumable writing needs a handle.
		ftruncate( $list, $job['list'] );
		fseek( $list, $job['list'] );
		while ( $job['dirs'] && ! $pace->is_over() ) {
			$dir   = array_pop( $job['dirs'] );
			$names = @scandir( ABSPATH . $dir ); // phpcs:ignore -- an unreadable folder is reported.
			if ( false === $names ) {
				$job = self::note( $job, $dir );
				continue;
			}
			foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
				$path = '' === $dir ? $name : $dir . '/' . $name;
				$full = ABSPATH . $path;
				if ( in_array( $name, self::ANYWHERE, true ) ) {
					continue;
				}
				if ( self::is_left_out( $path ) ) {
					$job['left'][] = $path; // The owner sees every name before the package is made.
					continue;
				}
				if ( is_dir( $full ) ) {
					if ( ! is_link( $full ) ) { // A linked folder may lead in a circle, or out of the site.
						$job['dirs'][] = $path;
					}
				} elseif ( is_readable( $full ) && false === strpos( $path, "\n" ) ) {
					$size = (int) filesize( $full );
					if ( $size > Kooch_Zip_Writer::MAX_FILE ) {
						$job = self::note( $job, $path );
						continue;
					}
					$line = $size . "\t" . $path . "\n";
					if ( strlen( $line ) !== fwrite( $list, $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- same handle.
						throw new RuntimeException( esc_html__( 'فضای هاست پر است. کمی فضا خالی کنید و دوباره شروع کنید.', 'kooch' ), 507 );
					}
					$job['list']            += strlen( $line );
					$job['bytes']           += $size;
					$job['files']           += 1;
					$folder                  = self::folder( $path );
					$job['sizes'][ $folder ] = ( $job['sizes'][ $folder ] ?? 0 ) + $size;
				} else {
					$job = self::note( $job, $path );
				}
			}
		}
		fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- same handle.
		if ( ! $job['dirs'] ) {
			$job = self::scanned( $job );
		}
		return $job;
	}

	/**
	 * Totals of a finished scan.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private static function scanned( array $job ): array {
		$job['tables'] = Kooch_Dump::tables();
		$job['table']  = 0;
		$groups        = array(
			'uploads'  => 0,
			'plugins'  => 0,
			'themes'   => 0,
			'core'     => 0,
			'other'    => 0,
			'database' => array_sum( array_column( $job['tables'], 'bytes' ) ),
		);
		foreach ( $job['sizes'] as $folder => $bytes ) {
			if ( preg_match( '#^wp-content/(uploads|plugins|themes)\b#', $folder, $m ) ) {
				$groups[ $m[1] ] += $bytes;
			} else {
				$core                                = 0 === strpos( $folder, 'wp-' ) && 0 !== strpos( $folder, 'wp-content' );
				$groups[ $core ? 'core' : 'other' ] += $bytes;
			}
		}
		$free            = function_exists( 'disk_free_space' ) ? @disk_free_space( self::root() ) : false; // phpcs:ignore -- forbidden on some hosts.
		$job['free']     = is_float( $free ) ? $free : null;
		$job['groups']   = $groups;
		$job['optional'] = Kooch_Site::optional( $job['sizes'] );
		$job['late']     = Kooch_Site::late_jobs();
		$job['off']      = Kooch_Site::switched_off();
		$job['phase']    = 'ready';
		unset( $job['sizes'], $job['dirs'] );
		return $job;
	}

	/**
	 * Pack the next part of the database.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param Kooch_Zip_Writer     $zip Archive.
	 * @return array<string, mixed>
	 */
	private static function pack_table( array $job, Kooch_Zip_Writer $zip ): array {
		if ( ! isset( $job['tables'][ $job['table'] ] ) ) {
			$job['phase'] = 'files';
			return $job;
		}
		$table                      = $job['tables'][ $job['table'] ]['name'];
		list( $text, $rows, $next ) = Kooch_Dump::part( $table, $job['next'] );
		$job['rows'][ $table ]      = ( $job['rows'][ $table ] ?? 0 ) + $rows;
		$job['part']               += 1;
		$job['next']                = $next;
		$zip->add_data( sprintf( 'kooch-%s/db/%05d.json', $job['token'], $job['part'] ), $text, time() );
		if ( null === $next ) {
			++$job['table'];
		}
		return $job;
	}

	/**
	 * Pack files until the time is up.
	 *
	 * @param array<string, mixed> $job   Job.
	 * @param Kooch_Zip_Writer     $zip   Archive.
	 * @param Kooch_Pace           $pace  Pace.
	 * @return array<string, mixed>
	 */
	private static function pack_files( array $job, Kooch_Zip_Writer $zip, Kooch_Pace $pace ): array {
		$list = fopen( self::dir( $job['id'] ) . '/files.txt', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read line by line from a position.
		fseek( $list, $job['at'] );
		$line = fgets( $list );
		while ( false !== $line ) {
			list( $size, $path ) = explode( "\t", rtrim( $line, "\n" ), 2 );
			if ( ! self::is_under( $path, $job['skip'] ) ) {
				$done = $zip->add_file( $path, ABSPATH . $path, $pace );
				if ( false === $done ) {
					break; // A big file continues in the next step.
				}
				if ( null === $done ) {
					$job = self::note( $job, $path );
				}
				$job['did'] += (int) $size;
			}
			$job['at'] = ftell( $list );
			if ( $pace->is_over() ) {
				break;
			}
			$line = fgets( $list );
		}
		if ( false === $line ) {
			$job['phase'] = 'finish';
		}
		fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- same handle.
		return $job;
	}

	/**
	 * Add the manifest and close the archive. The archive comment says where the manifest is listed.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param Kooch_Zip_Writer     $zip Archive.
	 * @return array<string, mixed>
	 */
	private static function finish( array $job, Kooch_Zip_Writer $zip ): array {
		$manifest = Kooch_Site::manifest() + array(
			'format' => 1,
			'kooch'  => KOOCH_VERSION,
			'date'   => $job['created'],
			'files'  => $zip->state()['count'] - $job['part'],
			'bytes'  => $job['did'],
			'tables' => $job['rows'],
			'notes'  => $job['notes'],
		);
		$at       = $zip->state()['dir'];
		$zip->add_data( 'kooch-' . $job['token'] . '/manifest.json', (string) wp_json_encode( $manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ), time() );
		$zip->finish( 'kooch:' . $job['token'] . ':' . $at );
		$job['size']  = filesize( self::dir( $job['id'] ) . '/' . $job['file'] );
		$job['phase'] = 'done';
		update_option( self::PACKED, $job['since'] ?? $job['created'], false );
		foreach ( array( 'zip', 'tables', 'optional', 'skip', 'rows', 'next', 'groups' ) as $key ) {
			unset( $job[ $key ] );
		}
		return $job;
	}

	/**
	 * Whether a file or folder never goes into a package.
	 *
	 * @param string $path Path from the site root.
	 * @return bool
	 */
	private static function is_left_out( string $path ): bool {
		return preg_match( self::ROOT, $path ) || preg_match( self::CONTENT, $path )
			/**
			 * Leave a file or folder out of packages.
			 *
			 * @param bool   $out  Whether it is left out.
			 * @param string $path Path from the site root, without a slash at the start.
			 */
			|| apply_filters( 'kooch_leave_out', false, $path );
	}

	/**
	 * Folder a file is counted under: the plugin, theme or part of uploads, else the first folder.
	 *
	 * @param string $path Path from the site root.
	 * @return string
	 */
	private static function folder( string $path ): string {
		$parts = explode( '/', $path );
		array_pop( $parts );
		if ( ! $parts ) {
			return 'wp-root';
		}
		return implode( '/', array_slice( $parts, 0, 'wp-content' === $parts[0] ? 3 : 1 ) );
	}

	/**
	 * Whether a path is inside one of the folders.
	 *
	 * @param string   $path    Path.
	 * @param string[] $folders Folders.
	 * @return bool
	 */
	private static function is_under( string $path, array $folders ): bool {
		foreach ( $folders as $folder ) {
			if ( 0 === strpos( $path, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remember a file that could not be read; the owner sees the list at the end.
	 *
	 * @param array<string, mixed> $job  Job.
	 * @param string               $path Path.
	 * @return array<string, mixed>
	 */
	private static function note( array $job, string $path ): array {
		if ( count( $job['notes'] ) < 50 ) {
			$job['notes'][] = $path;
		}
		return $job;
	}

	/**
	 * Save a job.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private static function save( array $job ): void {
		Kooch_Util::write_json( self::dir( $job['id'] ) . '/job.php', $job );
	}

	/**
	 * Folder of a package.
	 *
	 * @param string $id Package id.
	 * @return string
	 */
	private static function dir( string $id ): string {
		return self::root() . '/' . $id;
	}

	/**
	 * Folder of all packages; made on first use.
	 *
	 * @return string
	 */
	private static function root(): string {
		$root = wp_get_upload_dir()['basedir'] . '/' . self::name();
		if ( ! file_exists( $root . '/index.php' ) ) {
			wp_mkdir_p( $root );
			file_put_contents( $root . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- hides the folder listing.
		}
		return $root;
	}

	/**
	 * Web address of the folder of all packages.
	 *
	 * @return string
	 */
	private static function url(): string {
		return set_url_scheme( wp_get_upload_dir()['baseurl'] ) . '/' . self::name();
	}

	/**
	 * Name of the folder, chosen once.
	 *
	 * @return string
	 */
	private static function name(): string {
		$name = (string) get_option( 'kooch_dir' );
		if ( ! preg_match( '/^kooch-[0-9a-f]{32}$/', $name ) ) {
			$name = 'kooch-' . bin2hex( random_bytes( 16 ) );
			update_option( 'kooch_dir', $name, false );
		}
		return $name;
	}
}
