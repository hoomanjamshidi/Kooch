<?php
/**
 * Writes the database parts of a package into the new database.
 *
 * @package Kooch
 */

/**
 * Database writer.
 */
class Kooch_Import {

	/**
	 * Connection.
	 *
	 * @var mysqli
	 */
	private $db;

	/**
	 * Longest INSERT this server takes.
	 *
	 * @var int
	 */
	private $limit = 1000000;

	/**
	 * Rows too long for the server, as «table» => count.
	 *
	 * @var array<string, int>
	 */
	public $dropped = array();

	/**
	 * Connect.
	 *
	 * @param array{host: string, name: string, user: string, pass: string} $login Login. Without a name no database
	 *                                                                             is chosen, to make one.
	 * @throws RuntimeException With a message the owner can act on.
	 */
	public function __construct( array $login ) {
		mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
		$host   = trim( $login['host'] );
		$port   = null;
		$socket = null;
		if ( preg_match( '#^([^:]*):(?:(\d+)|(/.+))$#', $host, $m ) ) {
			$host   = $m[1];
			$port   = '' !== $m[2] ? (int) $m[2] : null;
			$socket = isset( $m[3] ) ? $m[3] : null;
		}
		try {
			$this->db = mysqli_init();
			$this->db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 10 );
			$this->db->real_connect( $host, $login['user'], $login['pass'], $login['name'], $port, $socket );
			$this->db->set_charset( 'utf8mb4' );
			// Old rows may break today's rules («0000-00-00» dates); they must arrive as they are.
			$this->db->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, unique_checks = 0" );
			$this->limit = min( $this->limit, (int) ( $this->value( 'SELECT @@max_allowed_packet' ) * 0.8 ) );
		} catch ( mysqli_sql_exception $e ) {
			throw new RuntimeException( self::explain( $e ), (int) $e->getCode() );
		}
	}

	/**
	 * Make a database.
	 *
	 * @param string $name Name.
	 * @throws RuntimeException When it exists or this user may not make one.
	 */
	public function create( $name ) {
		try {
			$this->db->query( 'CREATE DATABASE ' . self::name( $name ) . ' CHARACTER SET utf8mb4' );
		} catch ( mysqli_sql_exception $e ) {
			$code  = (int) $e->getCode();
			$panel = 'این کاربر اجازهٔ ساخت پایگاه داده با این نام را ندارد؛ بیشتر هاست‌های اشتراکی آن را فقط در پنل می‌سازند. در پنل هاست بسازید و بعد «استفاده از پایگاه دادهٔ موجود» را انتخاب کنید.';
			$known = array(
				1007 => 'پایگاه داده‌ای با این نام از قبل هست. نام دیگری بنویسید، یا «استفاده از پایگاه دادهٔ موجود» را انتخاب کنید.',
				1044 => $panel,
				1227 => $panel,
			);
			throw new RuntimeException( isset( $known[ $code ] ) ? $known[ $code ] : self::explain( $e ), $code );
		}
	}

	/**
	 * Everything in the database, whoever made it.
	 *
	 * @return array<string, string> Name => kind («BASE TABLE», «VIEW» …), sorted by name.
	 */
	public function contents() {
		$out    = array();
		$result = $this->db->query( 'SHOW FULL TABLES' );
		while ( $row = $result->fetch_row() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition -- the usual fetch loop.
			$out[ (string) $row[0] ] = (string) $row[1];
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Addresses of the WordPress sites that live in this database, so nobody empties the wrong one.
	 *
	 * @param array<string, string> $contents What contents() gave.
	 * @return string[]
	 */
	public function sites( array $contents ) {
		$out = array();
		foreach ( array_keys( $contents ) as $table ) {
			$table = (string) $table;
			if ( 'options' !== substr( $table, -7 ) ) {
				continue;
			}
			try {
				$out[] = (string) $this->value( 'SELECT option_value FROM ' . self::name( $table ) . " WHERE option_name = 'siteurl' LIMIT 1" );
			} catch ( mysqli_sql_exception $e ) {
				continue; // Another program's table with that name.
			}
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * Tables that start with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return string[]
	 */
	public function tables( $prefix ) {
		$out    = array();
		$result = $this->db->query( "SHOW TABLES LIKE '" . $this->db->real_escape_string( addcslashes( $prefix, '_%\\' ) ) . "%'" );
		while ( $row = $result->fetch_row() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition -- the usual fetch loop.
			$out[] = $row[0];
		}
		return $out;
	}

	/**
	 * Server name and version for the screen.
	 *
	 * @return string
	 */
	public function server() {
		$version = $this->value( 'SELECT VERSION()' );
		return ( stripos( $version, 'mariadb' ) ? 'MariaDB ' : 'MySQL ' ) . preg_replace( '/^(?:5\.5\.5-)?(\d+(?:\.\d+)*).*$/', '$1', $version );
	}

	/**
	 * Whether this login can do what the installation needs, as rows of the screen: status, title, text.
	 *
	 * @param string $prefix Prefix of the site's tables.
	 * @param int    $count  Tables that are in the database.
	 * @return array<int, string[]>
	 */
	public function checks( $prefix, $count ) {
		$out  = array( array( 'ok', 'اتصال', 'برقرار شد؛ سرور ' . $this->server() . ' است.' ) );
		$name = self::name( $prefix . 'kooch_check' );
		try {
			$this->db->query( 'DROP TABLE IF EXISTS ' . $name );
			$this->db->query( 'CREATE TABLE ' . $name . ' (t VARCHAR(20)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
			$this->db->query( 'INSERT INTO ' . $name . " VALUES ('کوچ 😀')" );
			$same = 'کوچ 😀' === $this->value( 'SELECT t FROM ' . $name );
			$this->db->query( 'DROP TABLE ' . $name );
			$out[] = $same ? array( 'ok', 'ساخت جدول و نوشتن', 'این کاربر همهٔ دسترسی‌های لازم را دارد و متن فارسی درست ذخیره می‌شود.' ) : array( 'bad', 'متن فارسی', 'این سرور متن utf8mb4 را درست ذخیره نمی‌کند. از پشتیبانی هاست بپرسید.' );
		} catch ( mysqli_sql_exception $e ) {
			$out[] = array( 'bad', 'ساخت جدول و نوشتن', self::explain( $e ) );
		}
		$out[] = $count ? array( 'warn', 'خالی بودن', Kooch_Util::fa( $count ) . ' جدول در آن هست. پایین همین صفحه نامشان را ببینید و پاک شدنشان را تأیید کنید.' ) : array( 'ok', 'خالی بودن', 'خالی و آماده است.' );
		$most  = (int) $this->value( 'SELECT @@max_allowed_packet' );
		if ( $most < 8388608 ) {
			$out[] = array( 'warn', 'اندازهٔ هر ردیف', 'سقف این سرور ' . Kooch_Util::size( $most ) . ' است. اگر ردیفی بزرگ‌تر باشد، در پایان نامش را می‌بینید.' );
		}
		return $out;
	}

	/**
	 * Empty the database and make the table that remembers the position. It is changed in the same transaction as
	 * the rows, so a killed step can neither lose nor repeat a part.
	 *
	 * @param string                $prefix   Prefix.
	 * @param int                   $at       First position.
	 * @param array<string, string> $contents What the owner has agreed to lose, as contents() gives it.
	 * @throws RuntimeException When the user may not make tables.
	 */
	public function begin( $prefix, $at, array $contents ) {
		try {
			foreach ( $contents as $name => $kind ) {
				$this->db->query( ( 'VIEW' === $kind ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ' ) . self::name( (string) $name ) );
			}
			$this->db->query( 'CREATE TABLE ' . self::name( $prefix . 'kooch_position' ) . ' (at_byte BIGINT NOT NULL) ENGINE=InnoDB' );
			$this->db->query( 'INSERT INTO ' . self::name( $prefix . 'kooch_position' ) . ' VALUES (' . (int) $at . ')' );
		} catch ( mysqli_sql_exception $e ) {
			throw new RuntimeException( self::explain( $e ), (int) $e->getCode() );
		}
	}

	/**
	 * Drop the tables of a prefix.
	 *
	 * @param string $prefix Prefix.
	 */
	public function drop( $prefix ) {
		foreach ( $this->tables( $prefix ) as $table ) {
			$this->db->query( 'DROP TABLE IF EXISTS ' . self::name( $table ) );
		}
	}

	/**
	 * Position after the last part that was written completely.
	 *
	 * @param string $prefix Prefix.
	 * @return int
	 */
	public function position( $prefix ) {
		return (int) $this->value( 'SELECT at_byte FROM ' . self::name( $prefix . 'kooch_position' ) );
	}

	/**
	 * Forget the position.
	 *
	 * @param string $prefix Prefix.
	 */
	public function end( $prefix ) {
		$this->db->query( 'DROP TABLE IF EXISTS ' . self::name( $prefix . 'kooch_position' ) );
	}

	/**
	 * Write one part.
	 *
	 * @param string         $text     Part.
	 * @param Kooch_Replacer $replacer Address rewriter.
	 * @param string         $prefix   Prefix.
	 * @param int            $next     Position after this part.
	 * @return array{table: string, rows: int, left: int} Table, rows read and rows that still name the old host.
	 * @throws RuntimeException When the server refuses.
	 */
	public function part( $text, Kooch_Replacer $replacer, $prefix, $next ) {
		$at    = strpos( $text, "\n" );
		$head  = json_decode( substr( $text, 0, $at ), true );
		$table = $head['table'];
		$rows  = 0;
		$left  = 0;
		try {
			if ( isset( $head['create'] ) ) {
				$this->db->query( 'DROP TABLE IF EXISTS ' . self::name( $table ) );
				$this->db->query( $this->fit( $head['create'] ) );
			}
			$insert = 'INSERT IGNORE INTO ' . self::name( $table ) . ' (' . implode( ', ', array_map( array( __CLASS__, 'name' ), $head['cols'] ) ) . ') VALUES ';
			$batch  = '';
			$this->db->begin_transaction();
			for ( $end = strlen( $text ); ++$at < $end; $at = $stop ) {
				$stop = strpos( $text, "\n", $at );
				$row  = json_decode( substr( $text, $at, $stop - $at ), true );
				$had  = false;
				foreach ( $row as $i => $value ) {
					if ( null === $value ) {
						$row[ $i ] = 'NULL';
					} elseif ( is_array( $value ) ) {
						$row[ $i ] = isset( $value['n'] ) ? (string) (int) $value['n'] : '0x' . bin2hex( base64_decode( $value['b'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary in JSON.
					} else {
						$value     = $replacer->value( (string) $value );
						$had       = $had || $replacer->remains( $value );
						$row[ $i ] = "'" . $this->db->real_escape_string( $value ) . "'";
					}
				}
				++$rows;
				$left += $had ? 1 : 0;
				$line  = '(' . implode( ',', $row ) . ')';
				if ( '' !== $batch && strlen( $insert ) + strlen( $batch ) + strlen( $line ) > $this->limit ) {
					$this->db->query( $insert . $batch );
					$batch = '';
				}
				if ( strlen( $insert ) + strlen( $line ) > max( $this->limit, (int) ( $this->value( 'SELECT @@max_allowed_packet' ) - 1024 ) ) ) {
					$this->dropped[ $table ] = isset( $this->dropped[ $table ] ) ? $this->dropped[ $table ] + 1 : 1;
					continue;
				}
				$batch .= ( '' === $batch ? '' : ',' ) . $line;
			}
			if ( '' !== $batch ) {
				$this->db->query( $insert . $batch );
			}
			$this->db->query( 'UPDATE ' . self::name( $prefix . 'kooch_position' ) . ' SET at_byte = ' . (int) $next );
			$this->db->commit();
		} catch ( mysqli_sql_exception $e ) {
			throw new RuntimeException( 'جدول ' . $table . ' نوشته نشد: ' . $e->getMessage(), (int) $e->getCode() );
		}
		return array(
			'table' => $table,
			'rows'  => $rows,
			'left'  => $left,
		);
	}

	/**
	 * Number of rows in a table.
	 *
	 * @param string $table Table.
	 * @return int
	 */
	public function count( $table ) {
		return (int) $this->value( 'SELECT COUNT(*) FROM ' . self::name( $table ) );
	}

	/**
	 * Read an option.
	 *
	 * @param string $prefix Prefix.
	 * @param string $name   Option.
	 * @return string|null
	 */
	public function option( $prefix, $name ) {
		return $this->value( 'SELECT option_value FROM ' . self::name( $prefix . 'options' ) . " WHERE option_name = '" . $this->db->real_escape_string( $name ) . "'" );
	}

	/**
	 * Write an option that exists.
	 *
	 * @param string $prefix Prefix.
	 * @param string $name   Option.
	 * @param string $value  Value.
	 */
	public function set_option( $prefix, $name, $value ) {
		$this->db->query( 'UPDATE ' . self::name( $prefix . 'options' ) . " SET option_value = '" . $this->db->real_escape_string( $value ) . "' WHERE option_name = '" . $this->db->real_escape_string( $name ) . "'" );
	}

	/**
	 * First value of a query.
	 *
	 * @param string $sql Query.
	 * @return string|null
	 */
	private function value( $sql ) {
		$row = $this->db->query( $sql )->fetch_row();
		return $row ? $row[0] : null;
	}

	/**
	 * Make a CREATE TABLE of another server version fit this one: collations and engines it does not have.
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	private function fit( $sql ) {
		static $collations = null, $engines = null;
		if ( null === $collations ) {
			$collations = array_column( $this->db->query( 'SHOW COLLATION' )->fetch_all( MYSQLI_ASSOC ), 'Collation' );
			$engines    = array();
			foreach ( $this->db->query( 'SHOW ENGINES' )->fetch_all( MYSQLI_ASSOC ) as $engine ) {
				if ( 'NO' !== $engine['Support'] ) {
					$engines[] = strtolower( $engine['Engine'] );
				}
			}
		}
		$known = function ( $name ) use ( $collations ) {
			if ( in_array( $name, $collations, true ) ) {
				return $name;
			}
			$twin = 0 === strpos( $name, 'utf8mb3_' ) ? 'utf8_' . substr( $name, 8 ) : ( 0 === strpos( $name, 'utf8_' ) ? 'utf8mb3_' . substr( $name, 5 ) : '' );
			if ( in_array( $twin, $collations, true ) ) {
				return $twin;
			}
			$set = strtok( $name, '_' );
			foreach ( array( '_bin' === substr( $name, -4 ) ? $set . '_bin' : '', $set . '_unicode_520_ci', $set . '_unicode_ci', $set . '_general_ci' ) as $other ) {
				if ( in_array( $other, $collations, true ) ) {
					return $other;
				}
			}
			return 'utf8mb4_general_ci';
		};
		// The table options come after the last bracket; a default text or comment before it is left alone.
		$sql = preg_replace_callback(
			'/\bCOLLATE([ =])([a-z0-9_]+)/',
			function ( $m ) use ( $known ) {
				return 'COLLATE' . $m[1] . $known( $m[2] );
			},
			$sql
		);
		if ( ! in_array( 'utf8mb3_general_ci', $collations, true ) ) {
			$sql = preg_replace( '/\b(CHARSET=|CHARACTER SET )utf8mb3\b/', '$1utf8', $sql );
		}
		return preg_replace_callback(
			'/^(\) .*?)\bENGINE=(\w+)(.*)$/m',
			function ( $m ) use ( $engines ) {
				$has = in_array( strtolower( $m[2] ), $engines, true );
				return $m[1] . 'ENGINE=' . ( $has ? $m[2] : 'InnoDB' ) . ( $has ? $m[3] : preg_replace( '/ (?:PAGE_CHECKSUM|TRANSACTIONAL|ROW_FORMAT)=\w+/', '', $m[3] ) );
			},
			$sql
		);
	}

	/**
	 * Quoted name.
	 *
	 * @param string $name Table or column.
	 * @return string
	 */
	private static function name( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Database error in words the owner can act on.
	 *
	 * @param mysqli_sql_exception $e Error.
	 * @return string
	 */
	private static function explain( $e ) {
		$known       = array(
			1045 => 'نام کاربری یا رمز پایگاه داده درست نیست.',
			1044 => 'این کاربر به این پایگاه داده دسترسی ندارد. در پنل هاست، کاربر را با همهٔ دسترسی‌ها (All Privileges) به پایگاه داده اضافه کنید.',
			1049 => 'پایگاه داده‌ای با این نام نیست. نام کامل را از پنل هاست کپی کنید؛ معمولاً با نام کاربری هاست شروع می‌شود.',
			1142 => 'این کاربر اجازهٔ ساخت جدول ندارد. در پنل هاست به او همهٔ دسترسی‌ها (All Privileges) را بدهید.',
			2002 => 'سرور پایگاه داده پیدا نشد. نشانی سرور معمولاً localhost است؛ اگر نبود، از پشتیبانی هاست بپرسید.',
		);
		$known[2005] = $known[2002];
		$known[2006] = $known[2002];
		$known[1698] = $known[1045];
		$code        = (int) $e->getCode();
		return isset( $known[ $code ] ) ? $known[ $code ] : 'پایگاه داده پاسخ نداد: ' . $e->getMessage();
	}
}
