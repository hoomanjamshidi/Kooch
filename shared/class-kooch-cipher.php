<?php
/**
 * Encryption of ZIP entries: WinZip's AES-256 («AE-1»), so a package with a password also opens in WinRAR,
 * 7-Zip and other programs, not only in the installer.
 *
 * @package Kooch
 */

/**
 * Cipher of one entry.
 */
class Kooch_Cipher {

	/**
	 * Bytes around the data: salt and check bytes before it, a signature after it.
	 */
	const BEFORE = 18;
	const AFTER  = 10;

	/**
	 * Key of the data.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Key of the signature.
	 *
	 * @var string
	 */
	private $sign;

	/**
	 * Salt and check bytes, as written before the data.
	 *
	 * @var string
	 */
	public $before;

	/**
	 * Keys of an entry. Each entry has its own salt, so no two are encrypted alike.
	 *
	 * @param string $password Password.
	 * @param string $salt     16 bytes; empty for a new entry.
	 * @throws RuntimeException When PHP has no OpenSSL.
	 */
	public function __construct( $password, $salt = '' ) {
		if ( ! function_exists( 'openssl_pbkdf2' ) ) {
			throw new RuntimeException( 'این بسته رمز دارد و باز کردنش به افزونهٔ openssl در PHP نیاز دارد. آن را از پنل هاست روشن کنید.' );
		}
		$salt         = '' === $salt ? random_bytes( 16 ) : $salt;
		$keys         = openssl_pbkdf2( $password, $salt, 66, 1000, 'sha1' ); // The numbers are the format's own; the strength is in the long random password.
		$this->key    = substr( $keys, 0, 32 );
		$this->sign   = substr( $keys, 32, 32 );
		$this->before = $salt . substr( $keys, 64 );
	}

	/**
	 * New password: 16 letters and digits that cannot be mistaken for one another, in groups of four.
	 *
	 * @return string
	 */
	public static function password() {
		$out = '';
		for ( $i = 0; $i < 16; $i++ ) {
			$out .= ( $i && 0 === $i % 4 ? '-' : '' ) . 'abcdefghjkmnpqrstuvwxyz23456789'[ random_int( 0, 30 ) ];
		}
		return $out;
	}

	/**
	 * A password as typed: any case, with or without the dashes, with Persian digits.
	 *
	 * @param string $typed Typed text.
	 * @return string
	 */
	public static function tidy( $typed ) {
		$typed = strtr( $typed, array_combine( array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ), range( 0, 9 ) ) );
		$typed = preg_replace( '/[^a-z0-9]/', '', strtolower( $typed ) );
		return 16 === strlen( $typed ) ? implode( '-', str_split( $typed, 4 ) ) : $typed;
	}

	/**
	 * Encrypt or decrypt (it is the same) a piece of the data.
	 *
	 * @param string $data   Piece.
	 * @param int    $offset Where it starts in the entry; a multiple of 16.
	 * @return string
	 */
	public function crypt( $data, $offset ) {
		$out = '';
		$end = strlen( $data );
		for ( $at = 0; $at < $end; $at += $take ) {
			// The format counts blocks from 1, lowest byte first; OpenSSL's own counter mode counts the other way.
			$block    = intdiv( $offset + $at, 16 ) + 1;
			$low      = $block & 0xFFFF;
			$take     = min( $end - $at, ( 65536 - $low ) * 16 );
			$count    = intdiv( $take + 15, 16 );
			$counters = substr( self::counters(), $low * 16, $count * 16 );
			if ( $block > 0xFFFF ) {
				$counters ^= str_repeat( "\0\0" . substr( pack( 'P', $block >> 16 ), 0, 6 ) . "\0\0\0\0\0\0\0\0", $count );
			}
			$out .= substr( $data, $at, $take ) ^ openssl_encrypt( $counters, 'aes-256-ecb', $this->key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING );
		}
		return $out;
	}

	/**
	 * Start a signature; feed it the encrypted data with hash_update().
	 *
	 * @return HashContext
	 */
	public function signature() {
		return hash_init( 'sha1', HASH_HMAC, $this->sign );
	}

	/**
	 * The first 65,536 counter blocks, made once.
	 *
	 * @return string
	 */
	private static function counters() {
		static $blocks = '';
		if ( '' === $blocks ) {
			$rest = str_repeat( "\0", 14 );
			for ( $i = 0; $i < 65536; $i++ ) {
				$blocks .= chr( $i & 255 ) . chr( $i >> 8 ) . $rest;
			}
		}
		return $blocks;
	}
}
