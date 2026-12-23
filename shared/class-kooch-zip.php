<?php
/**
 * ZIP writer and reader made for slow hosts.
 *
 * PHP's ZipArchive copies the whole archive every time it is closed, so building a big one over many
 * short requests gets slower with each step. Here entries are only ever appended and every step can stop
 * in the middle of a file and continue in the next request. The result is a plain ZIP file (ZIP64 when
 * there are more than 65,535 entries or 4 GB), and neither side needs the «zip» extension.
 *
 * @package Kooch
 */

/**
 * CRC-32 of data read in pieces, over several requests.
 */
class Kooch_Crc {

	/**
	 * CRC of A followed by B, from the two CRCs and the length of B (the method of zlib's crc32_combine).
	 *
	 * @param int $a      CRC of the first part.
	 * @param int $b      CRC of the second part.
	 * @param int $length Bytes in the second part.
	 * @return int
	 */
	public static function join( $a, $b, $length ) {
		if ( $length <= 0 ) {
			return $a;
		}
		$odd = array( 0xEDB88320 );
		for ( $n = 1, $row = 1; $n < 32; $n++, $row <<= 1 ) {
			$odd[ $n ] = $row;
		}
		$even = self::square( $odd );
		$odd  = self::square( $even );
		do {
			$even = self::square( $odd );
			if ( $length & 1 ) {
				$a = self::times( $even, $a );
			}
			$length >>= 1;
			if ( 0 === $length ) {
				break;
			}
			$odd = self::square( $even );
			if ( $length & 1 ) {
				$a = self::times( $odd, $a );
			}
			$length >>= 1;
		} while ( 0 !== $length );
		return $a ^ $b;
	}

	/**
	 * Matrix times vector over GF(2).
	 *
	 * @param int[] $matrix 32 rows.
	 * @param int   $vector Vector.
	 * @return int
	 */
	private static function times( array $matrix, $vector ) {
		$sum = 0;
		for ( $i = 0; $vector; $i++, $vector >>= 1 ) {
			if ( $vector & 1 ) {
				$sum ^= $matrix[ $i ];
			}
		}
		return $sum;
	}

	/**
	 * Matrix squared over GF(2).
	 *
	 * @param int[] $matrix 32 rows.
	 * @return int[]
	 */
	private static function square( array $matrix ) {
		$out = array();
		foreach ( $matrix as $row ) {
			$out[] = self::times( $matrix, $row );
		}
		return $out;
	}
}

/**
 * Appends entries to a ZIP file across requests.
 */
class Kooch_Zip_Writer {

	/**
	 * Bytes copied between two looks at the clock.
	 */
	const CHUNK = 4194304;

	/**
	 * Files up to this size are compressed in memory (less where PHP has little of it); bigger ones are stored
	 * as they are.
	 */
	const WHOLE = 8388608;

	/**
	 * Largest file a plain (not ZIP64) entry can hold.
	 */
	const MAX_FILE = 4294967294;

	/**
	 * Types that are compressed already.
	 */
	const PACKED = '/\.(?:jpe?g|png|gif|webp|avif|mp[34]|m4[av]|webm|og[gv]|zip|gz|rar|7z|woff2?|pdf|docx|xlsx|pptx|epub)$/i';

	/**
	 * Archive and its growing central directory.
	 *
	 * @var resource
	 */
	private $zip;

	/**
	 * Central directory, kept beside the archive until finish().
	 *
	 * @var resource
	 */
	private $dir;

	/**
	 * Position: size (archive bytes), dir (directory bytes), count, and open (a file in progress) or null.
	 *
	 * @var array<string, mixed>
	 */
	private $state;

	/**
	 * Compression, 1 to 9.
	 *
	 * @var int
	 */
	public $squeeze = 6;

	/**
	 * Password of the entries added from now on; empty for none.
	 *
	 * @var string
	 */
	public $password = '';

	/**
	 * Open the archive where the last saved step left it; anything written after that is cut off.
	 *
	 * @param string               $path  Archive.
	 * @param array<string, mixed> $state Result of state(), or an empty array for a new archive.
	 * @throws RuntimeException When the file cannot be opened.
	 */
	public function __construct( $path, array $state ) {
		$this->state = $state + array(
			'size'  => 0,
			'dir'   => 0,
			'count' => 0,
			'open'  => null,
		);
		$this->zip   = fopen( $path, 'c+b' );
		$this->dir   = fopen( $path . '.dir', 'c+b' );
		if ( ! $this->zip || ! $this->dir ) {
			throw new RuntimeException( 'فایل بسته ساخته نشد. اجازهٔ نوشتن در پوشهٔ uploads را بررسی کنید.' );
		}
		ftruncate( $this->zip, $this->state['size'] );
		ftruncate( $this->dir, $this->state['dir'] );
		fseek( $this->zip, 0, SEEK_END );
		fseek( $this->dir, 0, SEEK_END );
	}

	/**
	 * Position to save after a step.
	 *
	 * @return array<string, mixed>
	 */
	public function state() {
		fflush( $this->zip );
		fflush( $this->dir );
		return $this->state;
	}

	/**
	 * Add an entry from memory.
	 *
	 * @param string $name  Path inside the archive.
	 * @param string $data  Content.
	 * @param int    $mtime Modification time.
	 */
	public function add_data( $name, $data, $mtime ) {
		$length = strlen( $data );
		$entry  = array(
			'name'   => $name,
			'mtime'  => $mtime,
			'method' => 0,
			'crc'    => crc32( $data ),
			'length' => $length,
			'aes'    => '' !== $this->password && $length > 0,
			'at'     => $this->state['size'],
		);
		if ( $length > 64 && ! preg_match( self::PACKED, $name ) ) {
			$packed = gzdeflate( $data, $this->squeeze );
			if ( is_string( $packed ) && strlen( $packed ) < $length ) {
				$entry['method'] = 8;
				$data            = $packed;
			}
		}
		if ( $entry['aes'] ) {
			$cipher = new Kooch_Cipher( $this->password );
			$data   = $cipher->crypt( $data, 0 );
			$sign   = $cipher->signature();
			hash_update( $sign, $data );
			$data = $cipher->before . $data . substr( hash_final( $sign, true ), 0, Kooch_Cipher::AFTER );
		}
		$entry['packed'] = strlen( $data );
		$this->put( self::head( $entry ) );
		$this->put( $data );
		$this->index( $entry );
	}

	/**
	 * Add a file. A big one may need several requests: call again with the same file until it returns true.
	 *
	 * @param string     $name Path inside the archive.
	 * @param string     $file File on disk.
	 * @param Kooch_Pace $pace Pace.
	 * @return bool|null True when done, false to continue later, null when the file cannot be read.
	 */
	public function add_file( $name, $file, Kooch_Pace $pace ) {
		$open = $this->state['open'];
		$in   = @fopen( $file, 'rb' ); // phpcs:ignore -- unreadable files are reported, not fatal.
		if ( ! $in && ! $open ) {
			return null;
		}
		$stat = $in ? fstat( $in ) : array(
			'size'  => 0,
			'mtime' => time(),
		);
		if ( ! $open ) {
			if ( $stat['size'] > self::MAX_FILE ) {
				fclose( $in );
				return null;
			}
			if ( $stat['size'] <= Kooch_Pace::room( self::WHOLE ) ) {
				$data = stream_get_contents( $in );
				fclose( $in );
				if ( false === $data ) {
					return null;
				}
				$this->add_data( $name, $data, $stat['mtime'] );
				return true;
			}
			$open = array(
				'at'    => $this->state['size'],
				'mtime' => $stat['mtime'],
				'done'  => 0,
				'crc'   => 0,
				'salt'  => '' === $this->password ? '' : bin2hex( random_bytes( 16 ) ),
			);
			$this->put( self::head( self::big( $name, $open ) ) ); // Sizes are filled in at the end.
			if ( $open['salt'] ) {
				$this->put( ( new Kooch_Cipher( $this->password, hex2bin( $open['salt'] ) ) )->before );
			}
		}
		$cipher = $open['salt'] ? new Kooch_Cipher( $this->password, hex2bin( $open['salt'] ) ) : null;
		if ( $in ) {
			fseek( $in, $open['done'] );
		}
		while ( $in && ! feof( $in ) && $open['done'] < self::MAX_FILE - self::CHUNK && 0 === $open['done'] % 16 ) { // A length that is no multiple of 16 was the end of the file.
			$data = (string) stream_get_contents( $in, self::CHUNK );
			if ( '' === $data ) {
				break;
			}
			$this->put( $cipher ? $cipher->crypt( $data, $open['done'] ) : $data );
			$open['crc']   = Kooch_Crc::join( $open['crc'], crc32( $data ), strlen( $data ) );
			$open['done'] += strlen( $data );
			if ( $pace->is_over() ) {
				$this->state['open'] = $open;
				fclose( $in );
				return false;
			}
		}
		if ( $in ) {
			fclose( $in );
		}
		$entry = self::big( $name, $open );
		if ( $cipher ) {
			// A signature cannot be continued in another request, so it is made at the end, from the archive itself.
			$sign = $cipher->signature();
			fseek( $this->zip, $open['at'] + strlen( self::head( $entry ) ) + Kooch_Cipher::BEFORE );
			hash_update_stream( $sign, $this->zip, $open['done'] );
			fseek( $this->zip, 0, SEEK_END );
			$this->put( substr( hash_final( $sign, true ), 0, Kooch_Cipher::AFTER ) );
		}
		fseek( $this->zip, $open['at'] );
		fwrite( $this->zip, self::head( $entry ) );
		fseek( $this->zip, 0, SEEK_END );
		$this->index( $entry );
		$this->state['open'] = null;
		return true;
	}

	/**
	 * Entry of a big file: stored, with the sizes known so far.
	 *
	 * @param string               $name Entry name.
	 * @param array<string, mixed> $open Progress.
	 * @return array<string, mixed>
	 */
	private static function big( $name, array $open ) {
		return array(
			'name'   => $name,
			'mtime'  => $open['mtime'],
			'method' => 0,
			'crc'    => $open['crc'],
			'packed' => $open['done'] + ( $open['salt'] ? Kooch_Cipher::BEFORE + Kooch_Cipher::AFTER : 0 ),
			'length' => $open['done'],
			'aes'    => '' !== $open['salt'],
			'at'     => $open['at'],
		);
	}

	/**
	 * Write the central directory and close the archive. The «.dir» file beside it stays until the caller has
	 * saved that the archive is finished; a request killed in between can then finish it again.
	 *
	 * @param string $comment Archive comment; the installer finds its package by it.
	 */
	public function finish( $comment ) {
		$start = $this->state['size'];
		$count = $this->state['count'];
		rewind( $this->dir );
		while ( ! feof( $this->dir ) ) {
			$data = (string) fread( $this->dir, self::CHUNK );
			if ( '' !== $data ) {
				$this->put( $data );
			}
		}
		$length = $this->state['size'] - $start;
		if ( $count > 0xFFFE || $start > 0xFFFFFFFE ) {
			$end = $this->state['size'];
			$this->put( pack( 'VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $length, $start ) );
			$this->put( pack( 'VVPV', 0x07064b50, 0, $end, 1 ) );
		}
		$this->put( pack( 'VvvvvVVv', 0x06054b50, 0, 0, min( $count, 0xFFFF ), min( $count, 0xFFFF ), min( $length, 0xFFFFFFFF ), min( $start, 0xFFFFFFFF ), strlen( $comment ) ) . $comment );
		fclose( $this->zip );
		fclose( $this->dir );
	}

	/**
	 * Append bytes.
	 *
	 * @param string $data Bytes.
	 * @throws RuntimeException When the disk is full.
	 */
	private function put( $data ) {
		if ( strlen( $data ) !== fwrite( $this->zip, $data ) ) {
			throw new RuntimeException( 'فضای هاست پر شد و بسته کامل نشد. کمی فضا خالی کنید و دوباره بسازید.', 507 );
		}
		$this->state['size'] += strlen( $data );
	}

	/**
	 * Local header.
	 *
	 * @param array<string, mixed> $entry Entry: name, mtime, method (0 stored, 8 deflated), crc, packed, length, aes, at.
	 * @return string
	 */
	private static function head( array $entry ) {
		$extra = self::extra( $entry );
		return pack( 'VvvvVVVVvv', 0x04034b50, $entry['aes'] ? 51 : 20, $entry['aes'] ? 0x0801 : 0x0800, $entry['aes'] ? 99 : $entry['method'], self::dos_time( $entry['mtime'] ), $entry['crc'], $entry['packed'], $entry['length'], strlen( $entry['name'] ), strlen( $extra ) ) . $entry['name'] . $extra;
	}

	/**
	 * Add an entry to the central directory.
	 *
	 * @param array<string, mixed> $entry Entry, see head().
	 * @throws RuntimeException When the disk is full.
	 */
	private function index( array $entry ) {
		$extra  = self::extra( $entry ) . ( $entry['at'] > 0xFFFFFFFE ? pack( 'vvP', 1, 8, $entry['at'] ) : '' );
		$record = pack( 'VvvvvVVVVvvvvvVV', 0x02014b50, 0x0314, $entry['aes'] ? 51 : ( '' === $extra ? 20 : 45 ), $entry['aes'] ? 0x0801 : 0x0800, $entry['aes'] ? 99 : $entry['method'], self::dos_time( $entry['mtime'] ), $entry['crc'], $entry['packed'], $entry['length'], strlen( $entry['name'] ), strlen( $extra ), 0, 0, 0, 0100644 << 16, min( $entry['at'], 0xFFFFFFFF ) ) . $entry['name'] . $extra;
		if ( strlen( $record ) !== fwrite( $this->dir, $record ) ) {
			throw new RuntimeException( 'فضای هاست پر شد و بسته کامل نشد. کمی فضا خالی کنید و دوباره بسازید.', 507 );
		}
		$this->state['dir'] += strlen( $record );
		++$this->state['count'];
	}

	/**
	 * Extra field of an encrypted entry: AES-256 and the real method.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string
	 */
	private static function extra( array $entry ) {
		return $entry['aes'] ? pack( 'vvva2Cv', 0x9901, 7, 1, 'AE', 3, $entry['method'] ) : '';
	}

	/**
	 * Time and date in the packed form ZIP uses.
	 *
	 * @param int $time Unix time.
	 * @return int
	 */
	private static function dos_time( $time ) {
		$d = getdate( max( $time, 315619200 ) ); // ZIP dates start in 1980.
		return ( ( $d['year'] - 1980 ) << 25 ) | ( $d['mon'] << 21 ) | ( $d['mday'] << 16 ) | ( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | ( $d['seconds'] >> 1 );
	}
}

/**
 * Reads a ZIP file one entry at a time, so a step can continue at the entry the last one stopped at.
 */
class Kooch_Zip_Reader {

	/**
	 * Archive.
	 *
	 * @var resource
	 */
	private $zip;

	/**
	 * Password of the archive.
	 *
	 * @var string
	 */
	private $password;

	/**
	 * Archive comment.
	 *
	 * @var string
	 */
	public $comment = '';

	/**
	 * Number of entries.
	 *
	 * @var int
	 */
	public $count = 0;

	/**
	 * Offset of the first and of the byte after the last directory record.
	 *
	 * @var int
	 */
	public $start = 0;

	/**
	 * End of the directory.
	 *
	 * @var int
	 */
	public $end = 0;

	/**
	 * Open an archive.
	 *
	 * @param string $path     Archive.
	 * @param string $password Password; empty for none.
	 * @throws RuntimeException When it is not a complete ZIP file.
	 */
	public function __construct( $path, $password = '' ) {
		$this->password = $password;
		$this->zip = @fopen( $path, 'rb' ); // phpcs:ignore -- reported below.
		if ( ! $this->zip ) {
			throw new RuntimeException( 'فایل زیپ خوانده نشد.' );
		}
		$size = fstat( $this->zip )['size'];
		$tail = $this->read( max( 0, $size - 65557 ), min( $size, 65557 ) );
		$at   = strrpos( $tail, "PK\x05\x06" );
		if ( false === $at || strlen( $tail ) < $at + 22 ) {
			throw new RuntimeException( 'فایل زیپ ناقص است؛ آپلود آن کامل نشده. دوباره آپلودش کنید.' );
		}
		$eocd          = unpack( 'vcount/Vlength/Vstart/vcomment', substr( $tail, $at + 10, 12 ) );
		$this->comment = substr( $tail, $at + 22, $eocd['comment'] );
		if ( $at >= 20 && "PK\x06\x07" === substr( $tail, $at - 20, 4 ) ) {
			$far  = unpack( 'Pat', substr( $tail, $at - 12, 8 ) );
			$eocd = unpack( 'Pcount/Plength/Pstart', $this->read( $far['at'] + 32, 24 ) );
		}
		$this->count = $eocd['count'];
		$this->start = $eocd['start'];
		$this->end   = $eocd['start'] + $eocd['length'];
	}

	/**
	 * Directory record at an offset.
	 *
	 * @param int $at Offset: start, then the «next» of the entry before.
	 * @return array{name: string, method: int, aes: bool, crc: int, packed: int, length: int, offset: int, next: int}|null Null after the last one.
	 * @throws RuntimeException When the directory is damaged.
	 */
	public function entry( $at ) {
		if ( $at >= $this->end ) {
			return null;
		}
		$raw = $this->read( $at, 46 );
		if ( 46 !== strlen( $raw ) || "PK\x01\x02" !== substr( $raw, 0, 4 ) ) {
			throw new RuntimeException( 'فهرست فایل زیپ خراب است. زیپ را دوباره آپلود کنید.' );
		}
		$h      = unpack( 'vmethod/Vtime/Vcrc/Vpacked/Vlength/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr( $raw, 10 ) );
		$text   = $this->read( $at + 46, $h['name'] + $h['extra'] );
		$offset = $h['offset'];
		$aes    = 99 === $h['method'];
		for ( $i = $h['name'], $end = strlen( $text ); $i + 4 <= $end; $i += 4 + $x['size'] ) {
			$x = unpack( 'vid/vsize', substr( $text, $i, 4 ) );
			if ( 1 === $x['id'] && 0xFFFFFFFF === $offset ) {
				$offset = unpack( 'P', substr( $text, $i + 4, 8 ) )[1];
			} elseif ( 0x9901 === $x['id'] ) {
				$h['method'] = unpack( 'v', substr( $text, $i + 9, 2 ) )[1];
			}
		}
		return array(
			'name'   => substr( $text, 0, $h['name'] ),
			'method' => $h['method'],
			'aes'    => $aes,
			'crc'    => $h['crc'],
			'packed' => $h['packed'],
			'length' => $h['length'],
			'offset' => $offset,
			'next'   => $at + 46 + $h['name'] + $h['extra'] + $h['comment'],
		);
	}

	/**
	 * Whole content of an entry.
	 *
	 * @param array<string, mixed> $entry Result of entry().
	 * @return string
	 * @throws RuntimeException When it is damaged.
	 */
	public function content( array $entry ) {
		$body = $this->body( $entry );
		if ( $entry['aes'] ) {
			$cipher = $this->cipher( $entry, $body );
			$raw    = $this->read( $body + Kooch_Cipher::BEFORE, $entry['packed'] - Kooch_Cipher::BEFORE - Kooch_Cipher::AFTER );
			$sign   = $cipher->signature();
			hash_update( $sign, $raw );
			if ( ! hash_equals( substr( hash_final( $sign, true ), 0, Kooch_Cipher::AFTER ), $this->read( $body + $entry['packed'] - Kooch_Cipher::AFTER, Kooch_Cipher::AFTER ) ) ) {
				$raw = ''; // Reported below.
			}
			$raw = $cipher->crypt( $raw, 0 );
		} else {
			$raw = $this->read( $body, $entry['packed'] );
		}
		$data = 8 === $entry['method'] ? @gzinflate( $raw ) : $raw; // phpcs:ignore -- checked by the CRC below.
		if ( ! is_string( $data ) || crc32( $data ) !== $entry['crc'] ) {
			throw new RuntimeException( 'فایل «' . basename( $entry['name'] ) . '» در زیپ خراب است. زیپ را دوباره آپلود کنید.' );
		}
		return $data;
	}

	/**
	 * Copy a stored entry to a file, over several requests when it is big.
	 *
	 * @param array<string, mixed>            $entry    Result of entry().
	 * @param string                          $file     Target file.
	 * @param array{done: int, crc: int}|null $open     Progress; null at the start and when finished.
	 * @param Kooch_Pace                      $pace  Pace.
	 * @return bool False to continue later.
	 * @throws RuntimeException When the entry is damaged or the disk is full.
	 */
	public function copy( array $entry, $file, &$open, Kooch_Pace $pace ) {
		$open   = $open ? $open : array(
			'done' => 0,
			'crc'  => 0,
		);
		$body   = $this->body( $entry );
		$cipher = $entry['aes'] ? $this->cipher( $entry, $body ) : null;
		$body  += $cipher ? Kooch_Cipher::BEFORE : 0;
		$out    = fopen( $file, 'c+b' );
		if ( ! $out ) {
			throw new RuntimeException( 'فایل «' . $entry['name'] . '» نوشته نشد. اجازهٔ نوشتن در پوشه را بررسی کنید.' );
		}
		ftruncate( $out, $open['done'] );
		fseek( $out, $open['done'] );
		while ( $open['done'] < $entry['length'] ) {
			$data = $this->read( $body + $open['done'], min( Kooch_Zip_Writer::CHUNK, $entry['length'] - $open['done'] ) );
			$data = $cipher ? $cipher->crypt( $data, $open['done'] ) : $data;
			if ( '' === $data || strlen( $data ) !== fwrite( $out, $data ) ) {
				throw new RuntimeException( 'فایل «' . $entry['name'] . '» کامل نوشته نشد. فضای خالی هاست را بررسی کنید.' );
			}
			$open['crc']   = Kooch_Crc::join( $open['crc'], crc32( $data ), strlen( $data ) );
			$open['done'] += strlen( $data );
			if ( $pace->is_over() && $open['done'] < $entry['length'] ) {
				fclose( $out );
				return false;
			}
		}
		fclose( $out );
		if ( $open['crc'] !== $entry['crc'] ) {
			throw new RuntimeException( 'فایل «' . basename( $entry['name'] ) . '» در زیپ خراب است. زیپ را دوباره آپلود کنید.' );
		}
		$open = null;
		return true;
	}

	/**
	 * Whether an entry name stays inside the target folder.
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	public static function is_safe( $name ) {
		return '' !== $name && ! preg_match( '#^/|\\\\|\0|^[A-Za-z]:|(?:^|/)\.\.(?:/|$)#', $name );
	}

	/**
	 * Offset of an entry's data; the local header has its own extra length.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return int
	 */
	private function body( array $entry ) {
		$h = unpack( 'vname/vextra', $this->read( $entry['offset'] + 26, 4 ) );
		return $entry['offset'] + 30 + $h['name'] + $h['extra'];
	}

	/**
	 * Cipher of an entry.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @param int                  $body  Offset of its data.
	 * @return Kooch_Cipher
	 * @throws RuntimeException When the password is wrong.
	 */
	private function cipher( array $entry, $body ) {
		$before = $this->read( $body, Kooch_Cipher::BEFORE );
		$cipher = new Kooch_Cipher( $this->password, substr( $before, 0, 16 ) );
		if ( $cipher->before !== $before ) {
			throw new RuntimeException( 'رمز این فایل زیپ درست نیست (' . basename( $entry['name'] ) . ').', 401 );
		}
		return $cipher;
	}

	/**
	 * Bytes at an offset.
	 *
	 * @param int $at     Offset.
	 * @param int $length Bytes.
	 * @return string
	 */
	private function read( $at, $length ) {
		if ( $length <= 0 ) {
			return '';
		}
		fseek( $this->zip, $at );
		return (string) stream_get_contents( $this->zip, $length );
	}
}
