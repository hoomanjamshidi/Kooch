<?php
/**
 * Archive engine check: php tests/zip-test.php (no WordPress needed).
 *
 * @package Kooch
 */

// phpcs:disable -- command-line test.
require __DIR__ . '/../shared/class-kooch-util.php';
require __DIR__ . '/../shared/class-kooch-pace.php';
require __DIR__ . '/../shared/class-kooch-cipher.php';
require __DIR__ . '/../shared/class-kooch-zip.php';

// A pace that is over at once: every call does one piece of work.
$now = new Kooch_Pace( 0 );

function check( $ok, $what ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'] = true;
	}
}

$dir = sys_get_temp_dir() . '/kooch-zip-' . getmypid();
mkdir( $dir );
$zip = "$dir/a.zip";

$a = random_bytes( 5000 );
$b = random_bytes( 70001 );
check( Kooch_Crc::join( crc32( $a ), crc32( $b ), strlen( $b ) ) === crc32( $a . $b ), 'joined CRC equals the CRC of the whole' );

// A 21 MB file written in single-chunk steps, with a crash (unsaved bytes) in the middle.
$big = "$dir/big.bin";
file_put_contents( $big, random_bytes( 21 * 1048576 + 7 ) );
$state = array();
$steps = 0;
do {
	$w    = new Kooch_Zip_Writer( $zip, $state );
	$done = $w->add_file( 'کتاب/بزرگ.bin', $big, $now );
	if ( 2 === $steps ) {
		unset( $w ); // The state of this step is lost, as in a killed request.
		$done = false;
	} else {
		$state = $w->state();
	}
	++$steps;
} while ( ! $done );
$w = new Kooch_Zip_Writer( $zip, $state );
$w->add_data( 'readme.txt', str_repeat( 'سلام ', 500 ), time() );
$w->add_data( 'empty.txt', '', time() );
file_put_contents( "$dir/zero", '' );
check( true === $w->add_file( 'zero', "$dir/zero", $now ), 'empty file' );
check( null === $w->add_file( 'gone', "$dir/gone", $now ), 'missing file is reported, not fatal' );
$w->finish( 'kooch:abc' );
check( $steps > 5, "big file took $steps steps" );

if ( class_exists( 'ZipArchive' ) ) {
	$z = new ZipArchive();
	check( true === $z->open( $zip, ZipArchive::CHECKCONS ), 'ZipArchive opens it with consistency checks' );
	check( md5( $z->getFromName( 'کتاب/بزرگ.bin' ) ) === md5_file( $big ), 'big file is intact for ZipArchive' );
	check( 'kooch:abc' === $z->getArchiveComment(), 'comment' );
}

$r = new Kooch_Zip_Reader( $zip );
check( 4 === $r->count && 'kooch:abc' === $r->comment, 'reader: count and comment' );
$e    = $r->entry( $r->start );
$open = null;
$n    = 0;
while ( ! $r->copy( $e, "$dir/out.bin", $open, $now ) ) {
	$open = json_decode( json_encode( $open ), true );
	++$n;
}
check( $n > 3 && md5_file( "$dir/out.bin" ) === md5_file( $big ), "reader: big file intact after $n pauses" );
$e = $r->entry( $e['next'] );
check( str_repeat( 'سلام ', 500 ) === $r->content( $e ), 'reader: deflated entry' );

// With a password: small, empty and big entries, over several steps with a crash.
$pass  = Kooch_Cipher::password();
$state = array();
$steps = 0;
do {
	$w           = new Kooch_Zip_Writer( "$dir/locked.zip", $state );
	$w->password = $pass;
	if ( 0 === $steps ) {
		$w->add_data( 'متن.txt', str_repeat( 'سلام ', 500 ), time() );
		$w->add_data( 'empty.txt', '', time() );
		$w->add_data( 'a.jpg', 'x', time() );
	}
	$done = $w->add_file( 'big.bin', $big, $now );
	if ( 2 === $steps ) {
		unset( $w );
		$done = false;
	} else {
		$state = $w->state();
	}
	++$steps;
} while ( ! $done );
$w           = new Kooch_Zip_Writer( "$dir/locked.zip", $state );
$w->password = $pass;
$w->finish( 'kooch:locked' );
check( false === strpos( file_get_contents( "$dir/locked.zip" ), substr( file_get_contents( $big ), 9000000, 64 ) ), 'locked: nothing readable in the archive' );
$r = new Kooch_Zip_Reader( "$dir/locked.zip", $pass );
$e = $r->entry( $r->start );
check( str_repeat( 'سلام ', 500 ) === $r->content( $e ), 'locked: text' );
$e = $r->entry( $e['next'] );
check( '' === $r->content( $e ), 'locked: empty file' );
$e = $r->entry( $e['next'] );
check( 'x' === $r->content( $e ), 'locked: one byte' );
$e    = $r->entry( $e['next'] );
$open = null;
while ( ! $r->copy( $e, "$dir/out3.bin", $open, $now ) ) {
	$open = json_decode( json_encode( $open ), true );
}
check( md5_file( "$dir/out3.bin" ) === md5_file( $big ), 'locked: big file' );
try {
	$x = new Kooch_Zip_Reader( "$dir/locked.zip", 'aaaa-aaaa-aaaa-aaaa' );
	$x->content( $x->entry( $x->start ) );
	check( false, 'locked: wrong password refused' );
} catch ( RuntimeException $x ) {
	check( 401 === $x->getCode(), 'locked: wrong password refused' );
}
if ( class_exists( 'ZipArchive' ) ) {
	$z = new ZipArchive();
	check( true === $z->open( "$dir/locked.zip" ) && $z->setPassword( $pass ) && str_repeat( 'سلام ', 500 ) === $z->getFromName( 'متن.txt' ) && md5( $z->getFromName( 'big.bin' ) ) === md5_file( $big ), 'locked: ZipArchive opens it with the password' );
	$z->setPassword( 'wrong' );
	check( false === @$z->getFromName( 'متن.txt' ), 'locked: and not without it' );
}
$start = microtime( true );
$w     = new Kooch_Zip_Writer( "$dir/speed.zip", array() );
$w->password = $pass;
for ( $i = 0; $i < 2000; $i++ ) {
	$w->add_data( "s/$i.txt", 'kooch', time() );
}
echo sprintf( "     2,000 small locked files in %.2f s\n", microtime( true ) - $start );
check( 'k7mp-4xqd-9tha-w2nf' === Kooch_Cipher::tidy( ' K7MP 4XQD ۹THA-w2nf ' ) && '02181524' === Kooch_Cipher::tidy( '۰۲۱۸ ۱۵۲۴' ), 'password as people type it' );
if ( getenv( 'KEEP' ) ) {
	copy( "$dir/locked.zip", getenv( 'KEEP' ) . '/locked.zip' );
	file_put_contents( getenv( 'KEEP' ) . '/locked.txt', $pass );
}

// Damage and truncation are caught.
$raw = file_get_contents( $zip );
file_put_contents( "$dir/cut.zip", substr( $raw, 0, -40 ) );
try {
	new Kooch_Zip_Reader( "$dir/cut.zip" );
	check( false, 'truncated upload is refused' );
} catch ( RuntimeException $x ) {
	check( true, 'truncated upload is refused' );
}
$raw[ 5000000 ] = chr( ord( $raw[5000000] ) ^ 1 );
file_put_contents( "$dir/bad.zip", $raw );
$bad  = new Kooch_Zip_Reader( "$dir/bad.zip" );
$open = null;
try {
	$bad->copy( $bad->entry( $bad->start ), "$dir/out2.bin", $open, new Kooch_Pace( 600 ) );
	check( false, 'flipped bit is caught' );
} catch ( RuntimeException $x ) {
	check( true, 'flipped bit is caught' );
}

// More entries than a plain ZIP can count.
// Pace.
ini_set( 'memory_limit', '40M' );
check( Kooch_Pace::room( 8388608 ) < 5200000 && Kooch_Pace::room( 8388608 ) >= 262144, 'little memory, smaller pieces' );
ini_set( 'memory_limit', '-1' );
check( 8388608 === Kooch_Pace::room( 8388608 ), 'no memory limit, full pieces' );
ini_set( 'memory_limit', '512M' );

$w = new Kooch_Zip_Writer( "$dir/many.zip", array() );
for ( $i = 0; $i < 70000; $i++ ) {
	$w->add_data( "f/$i.txt", (string) $i, 1700000000 );
}
$w->finish( 'kooch:many' );
$r = new Kooch_Zip_Reader( "$dir/many.zip" );
for ( $at = $r->start, $n = 0; $e = $r->entry( $at ); $at = $e['next'] ) {
	++$n;
	$last = $e;
}
check( 70000 === $n && 70000 === $r->count && '69999' === $r->content( $last ), 'ZIP64: 70,000 entries' );
if ( class_exists( 'ZipArchive' ) ) {
	$z = new ZipArchive();
	check( true === $z->open( "$dir/many.zip" ) && 70000 === $z->numFiles && '69999' === $z->getFromName( 'f/69999.txt' ), 'ZIP64: ZipArchive agrees' );
}

foreach ( array( '../x', 'a/../../x', '/etc/x', 'C:/x', 'a\\b', "a\0b", '' ) as $name ) {
	check( ! Kooch_Zip_Reader::is_safe( $name ), 'unsafe name refused: ' . json_encode( $name ) );
}
check( Kooch_Zip_Reader::is_safe( 'wp-content/uploads/کتاب..jpg' ), 'safe name accepted' );

array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );
exit( empty( $failed ) ? 0 : 1 );
