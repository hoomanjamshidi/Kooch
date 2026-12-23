<?php
/**
 * Reads the database for a package, in parts of about 2 MB.
 *
 * A part is lines of JSON, not SQL: the first line names the table, each further line is one row. The
 * installer rewrites addresses value by value before a row reaches the new database, so there is no second
 * pass over the tables and no moment in which half of the addresses are old.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database reader.
 */
class Kooch_Dump {

	/**
	 * A part ends at this many bytes (less where PHP has little memory) or rows, whichever comes first.
	 */
	private const PART_BYTES = 2097152;
	private const PART_ROWS  = 2000;

	/**
	 * Tables whose rows are left behind (the empty table is still made): carts of visitors, tied to cookies
	 * of the old address, and lists of cache files that are not in the package.
	 */
	private const EMPTY_TABLES = array( 'woocommerce_sessions', 'litespeed_url', 'litespeed_url_file', 'wpr_rocket_cache', 'wpr_rucss_used_css', 'wpr_above_the_fold', 'wpr_lazy_render_content' );

	/**
	 * Tables of this site.
	 *
	 * @return array<int, array{name: string, rows: int, bytes: int}>
	 */
	public static function tables(): array {
		global $wpdb;
		$found = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live list is wanted.
			if ( null !== $row['Engine'] ) { // Views have none; WordPress and the shop use no views.
				$found[ $row['Name'] ] = array(
					'name'  => $row['Name'],
					'rows'  => (int) $row['Rows'],
					'bytes' => (int) $row['Data_length'],
				);
			}
		}
		// Another WordPress in the same database («wp_old_» next to «wp_») is not part of this site.
		foreach ( array_keys( $found ) as $name ) {
			$other = substr( $name, 0, -strlen( 'options' ) );
			if ( $other !== $wpdb->base_prefix && 'options' === substr( $name, -7 ) && isset( $found[ $other . 'posts' ], $found[ $other . 'usermeta' ] ) ) {
				$found = array_filter( $found, static fn( array $table ): bool => 0 !== strpos( $table['name'], $other ) );
			}
		}
		return array_values( $found );
	}

	/**
	 * Next part of a table.
	 *
	 * @param string                    $table  Table.
	 * @param array<string, mixed>|null $cursor Result of the part before; null for the first part.
	 * @return array{0: string, 1: int, 2: array<string, mixed>|null} Text of the part, its rows, and the cursor (null after the last part).
	 * @throws RuntimeException When the database refuses.
	 */
	public static function part( string $table, ?array $cursor ): array {
		global $wpdb;
		$db = $wpdb->dbh;
		if ( ! $db instanceof mysqli ) {
			throw new RuntimeException( esc_html__( 'اتصال پایگاه دادهٔ این سایت از نوع mysqli نیست و خوانده نمی‌شود.', 'kooch' ) );
		}
		$head = array( 'table' => $table );
		if ( null === $cursor ) {
			$cursor         = self::describe( $table );
			$head['create'] = (string) $wpdb->get_var( 'SHOW CREATE TABLE ' . self::name( $table ), 1 ); // phpcs:ignore WordPress.DB -- quoted name.
		}
		$head['cols'] = array_keys( $cursor['cols'] );
		$text         = wp_json_encode( $head, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";

		// Rows are streamed: a few hundred page-builder rows at once could need more memory than the host gives.
		$result = mysqli_query( $db, self::query( $db, $table, $cursor ), MYSQLI_USE_RESULT ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- $wpdb cannot stream.
		if ( ! $result instanceof mysqli_result ) {
			/* translators: 1: table name, 2: database message */
			throw new RuntimeException( sprintf( __( 'جدول %1$s خوانده نشد: %2$s', 'kooch' ), $table, mysqli_error( $db ) ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- printed as text by the screen.
		}
		$rows = 0;
		$room = Kooch_Pace::room( self::PART_BYTES );
		$more = false;
		$key  = $cursor['key'] ? array_search( $cursor['key'], $head['cols'], true ) : false;
		$row  = $result->fetch_row();
		while ( is_array( $row ) ) {
			$last  = false === $key ? null : $row[ $key ];
			$text .= self::line( $row, array_values( $cursor['cols'] ) );
			++$rows;
			if ( $rows >= self::PART_ROWS || strlen( $text ) >= $room ) {
				$more = true;
				break;
			}
			$row = $result->fetch_row();
		}
		$result->free();
		if ( ! $more ) {
			return array( $text, $rows, null );
		}
		$cursor['skip'] += $rows;
		$cursor['last']  = isset( $last ) && ! self::is_text( $last ) ? array( 'hex' => bin2hex( $last ) ) : ( $last ?? null );
		return array( $text, $rows, $cursor );
	}

	/**
	 * Columns and key of a table, as the first cursor.
	 *
	 * @param string $table Table.
	 * @return array<string, mixed>
	 */
	private static function describe( string $table ): array {
		global $wpdb;
		$cols = array();
		foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . self::name( $table ), ARRAY_A ) as $col ) { // phpcs:ignore WordPress.DB -- quoted name.
			if ( ! preg_match( '/VIRTUAL|STORED|PERSISTENT/i', $col['Extra'] ) ) { // Computed columns fill themselves.
				$cols[ $col['Field'] ] = 0 === stripos( $col['Type'], 'bit' );
			}
		}
		$keys = array_column( (array) $wpdb->get_results( 'SHOW KEYS FROM ' . self::name( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A ), 'Column_name' ); // phpcs:ignore WordPress.DB -- quoted name.
		return array(
			'cols' => $cols,
			'key'  => 1 === count( $keys ) ? $keys[0] : null,
			'sort' => $keys,
			'skip' => 0,
			'last' => null,
		);
	}

	/**
	 * Query of the next part. With a one-column key it continues after the last key (fast at any depth, and
	 * new rows cannot shift it); other tables are read by position.
	 *
	 * @param mysqli               $db     Connection.
	 * @param string               $table  Table.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return string
	 */
	private static function query( mysqli $db, string $table, array $cursor ): string {
		global $wpdb;
		$cols = array();
		foreach ( $cursor['cols'] as $name => $is_bit ) {
			$cols[] = self::name( (string) $name ) . ( $is_bit ? '+0' : '' );
		}
		$where = array();
		$short = substr( $table, strlen( $wpdb->base_prefix ) );
		if ( 'options' === $short ) { // «boom_host» is Boom's measurement of this server; it measures the next one itself.
			$where[] = "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND option_name NOT LIKE 'kooch\\_%' AND option_name <> 'boom_host'";
		} elseif ( in_array( $short, self::EMPTY_TABLES, true ) ) {
			$where[] = '1 = 0';
		}
		$sort  = implode( ', ', array_map( array( self::class, 'name' ), $cursor['sort'] ) );
		$limit = (string) self::PART_ROWS;
		if ( $cursor['key'] && null !== $cursor['last'] ) {
			$last    = is_array( $cursor['last'] ) ? '0x' . $cursor['last']['hex'] : "'" . $db->real_escape_string( $cursor['last'] ) . "'";
			$where[] = self::name( $cursor['key'] ) . ' > ' . $last;
		} elseif ( ! $cursor['key'] ) {
			$limit = $cursor['skip'] . ', ' . $limit;
		}
		return 'SELECT ' . implode( ', ', $cols ) . ' FROM ' . self::name( $table ) . ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' ) . ( $sort ? ' ORDER BY ' . $sort : '' ) . ' LIMIT ' . $limit;
	}

	/**
	 * One row as a line of JSON. Binary values are kept as base64 and bit fields as numbers.
	 *
	 * @param array<int, string|null> $row  Values.
	 * @param array<int, bool>        $bits Whether each column is a bit field.
	 * @return string
	 */
	private static function line( array $row, array $bits ): string {
		foreach ( $row as $i => $value ) {
			if ( null === $value ) {
				continue;
			}
			if ( $bits[ $i ] ) {
				$row[ $i ] = array( 'n' => $value );
			} elseif ( ! self::is_text( $value ) ) {
				$row[ $i ] = array( 'b' => base64_encode( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary in JSON.
			}
		}
		return wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	}

	/**
	 * Whether a value is valid UTF-8.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_text( string $value ): bool {
		return 1 === preg_match( '//u', $value );
	}

	/**
	 * Quoted table or column name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function name( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}
}
