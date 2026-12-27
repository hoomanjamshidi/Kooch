<?php
/**
 * Small helpers used by the plugin and by the installer file.
 *
 * Everything in shared/ and installer/ is copied into installer.php, so it runs without WordPress and
 * keeps to PHP 7.1 syntax: an old host must reach the «PHP is too old» message, not a parse error.
 *
 * @package Kooch
 */

/**
 * Number formatting, guarded JSON files and locks.
 */
class Kooch_Util {

	/**
	 * First line of a stored JSON file: opened in a browser it runs as PHP and prints nothing.
	 */
	const GUARD = "<?php exit; ?>\n";

	/**
	 * Digits (and thousands separators) in Persian.
	 *
	 * @param int|string $number Number, or a text with digits.
	 * @return string
	 */
	public static function fa( $number ) {
		$text = is_int( $number ) ? number_format( $number, 0, '', '٬' ) : (string) $number;
		return strtr( $text, array_combine( range( 0, 9 ), array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ) ) );
	}

	/**
	 * Size in Persian: «۱۲٫۴ مگابایت».
	 *
	 * @param int|float $bytes Bytes.
	 * @return string
	 */
	public static function size( $bytes ) {
		$units = array( 'بایت', 'کیلوبایت', 'مگابایت', 'گیگابایت' );
		$unit  = 0;
		while ( $bytes >= 1024 && $unit < 3 ) {
			$bytes /= 1024;
			++$unit;
		}
		$text = $unit > 1 && $bytes < 100 ? rtrim( rtrim( number_format( $bytes, 1, '٫', '' ), '0' ), '٫' ) : (string) round( $bytes );
		return self::fa( $text ) . ' ' . $units[ $unit ];
	}

	/**
	 * Write JSON behind the guard line. Written aside and renamed, so a killed request never leaves half a file.
	 *
	 * @param string               $path File (.php).
	 * @param array<string, mixed> $data Data.
	 * @throws RuntimeException When the disk refuses.
	 */
	public static function write_json( $path, array $data ) {
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- also runs without WordPress.
		$tmp  = $path . '.tmp';
		if ( strlen( self::GUARD . $json ) !== file_put_contents( $tmp, self::GUARD . $json ) || ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- same.
			throw new RuntimeException( 'فایل وضعیت نوشته نشد. فضای هاست یا اجازهٔ نوشتن در پوشه را بررسی کنید.', 507 );
		}
		self::chmod( $path, 0600 );
	}

	/**
	 * Tighten a file's permissions where the host allows it; the guard line protects the file anyway.
	 *
	 * @param string $path File.
	 * @param int    $mode Permissions.
	 */
	public static function chmod( $path, $mode ) {
		if ( function_exists( 'chmod' ) ) { // Some hosts switch it off, and PHP 8 stops at a missing function.
			@chmod( $path, $mode ); // phpcs:ignore -- refused for files of another user.
		}
	}

	/**
	 * Read a file written by write_json().
	 *
	 * @param string $path File.
	 * @return array<string, mixed>|null Null when missing or damaged.
	 */
	public static function read_json( $path ) {
		// Another request may delete it this moment, and the warning would put its secret folder into the log of the host.
		$raw = is_file( $path ) ? @file_get_contents( $path ) : false; // phpcs:ignore -- see above.
		if ( ! is_string( $raw ) || 0 !== strpos( $raw, self::GUARD ) ) {
			return null;
		}
		$data = json_decode( substr( $raw, strlen( self::GUARD ) ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Take the lock of a job. The browser repeats a request that timed out; the first one may still be running.
	 *
	 * @param string $path Lock file.
	 * @param bool   $wait Wait for the other request instead of giving up.
	 * @return resource|null Null when another request holds it.
	 */
	public static function lock( $path, $wait = false ) {
		$handle = @fopen( $path, 'c' ); // phpcs:ignore -- flock needs a handle; no warning for the reason in read_json().
		return $handle && flock( $handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB ) ? $handle : null;
	}
}
