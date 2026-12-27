<?php
/**
 * Address rewriter check: php tests/replacer-test.php (no WordPress needed).
 *
 * @package Kooch
 */

// phpcs:disable -- command-line test.
require __DIR__ . '/../shared/class-kooch-replacer.php';

$failed = 0;
function same( $want, $got, $what ) {
	$ok = $want === $got;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $what . "\n" . ( $ok ? '' : '     want ' . var_export( $want, true ) . "\n     got  " . var_export( $got, true ) . "\n" );
	$GLOBALS['failed'] += $ok ? 0 : 1;
}

$r = new Kooch_Replacer( array( 'http://temp.ir', 'https://www.temp.ir/' ), 'https://kooch-new.com', array( '/home/tmp/public_html/' ), '/home/newsite/public_html' );
$n = 'https://kooch-new.com';
$cases = array(
	'plain'                      => array( 'http://temp.ir/a.jpg', "$n/a.jpg" ),
	'https + www'                => array( 'https://www.temp.ir', $n ),
	'upper case'                 => array( 'HTTP://Temp.IR/x', "$n/x" ),
	'protocol-relative'          => array( '<img src="//temp.ir/a.jpg">', '<img src="//kooch-new.com/a.jpg">' ),
	'srcset'                     => array( 'https://temp.ir/a.jpg 1x, https://temp.ir/b.jpg 2x', "$n/a.jpg 1x, $n/b.jpg 2x" ),
	'json'                       => array( '{"u":"http:\/\/temp.ir\/a.jpg"}', '{"u":"https:\/\/kooch-new.com\/a.jpg"}' ),
	'json in json'               => array( 'http:\\\\\/\\\\\/temp.ir\\\\\/a', 'https:\\\\\/\\\\\/kooch-new.com\\\\\/a' ),
	'unicode slashes'            => array( '"http:\u002F\u002Ftemp.ir\u002Fa"', '"https:\u002F\u002Fkooch-new.com\u002Fa"' ),
	'encoded'                    => array( 'u=http%3A%2F%2Ftemp.ir%2Fa&x=1', 'u=https%3A%2F%2Fkooch-new.com%2Fa&x=1' ),
	'encoded twice'              => array( 'http%253A%252F%252Ftemp.ir%252Fa', 'https%253A%252F%252Fkooch-new.com%252Fa' ),
	'css url()'                  => array( 'a{background:url(http://temp.ir/a.png)}', "a{background:url($n/a.png)}" ),
	'end of a sentence'          => array( 'سایت http://temp.ir. تمام', "سایت $n. تمام" ),
	'persian text right after'   => array( 'http://temp.irسلام', "{$n}سلام" ),
	'line break in json'         => array( '"a\nhttp://temp.ir"', '"a\n' . $n . '"' ),
	'bare host'                  => array( 'دامنه temp.ir است', 'دامنه kooch-new.com است' ),
	'other domain ending same'   => array( 'http://mytemp.ir http://temp.ir.com http://temp.irx', 'http://mytemp.ir http://temp.ir.com http://temp.irx' ),
	'subdomain is another site'  => array( 'https://cdn.temp.ir/a.jpg', 'https://cdn.temp.ir/a.jpg' ),
	'other port is another site' => array( 'http://temp.ir:8080/', 'http://temp.ir:8080/' ),
	'e-mail kept'                => array( 'info@temp.ir', 'info@temp.ir' ),
	'folder'                     => array( '/home/tmp/public_html/wp-content/a.php', '/home/newsite/public_html/wp-content/a.php' ),
	'folder in json'             => array( '"\/home\/tmp\/public_html\/x"', '"\/home\/newsite\/public_html\/x"' ),
	'file://'                    => array( 'file:///home/tmp/public_html/x/', 'file:///home/newsite/public_html/x/' ),
	'longer folder name'         => array( '/home/tmp/public_html2/a', '/home/tmp/public_html2/a' ),
	'nothing to do'              => array( 'public_html و temp', 'public_html و temp' ),
	'already right'              => array( "$n/a.jpg", "$n/a.jpg" ),
);
foreach ( $cases as $what => $case ) {
	same( $case[1], $r->value( $case[0] ), $what );
}
same( true, $r->remains( 'info@temp.ir' ), 'leftover e-mail is noticed' );
same( false, $r->remains( "$n/a" ), 'no false leftover' );

$e = new Kooch_Replacer( array( 'http://temp.ir' ), $n, array(), '/x/y', true );
same( 'info@kooch-new.com', $e->value( 'info@temp.ir' ), 'e-mail changed when asked' );
same( 'mail%40kooch-new.com', $e->value( 'mail%40temp.ir' ), 'encoded e-mail changed when asked' );
same( 'https://kooch-new.com/a temp.irx info@temp.ir.com', $e->value( 'http://temp.ir/a temp.irx info@temp.ir.com' ), 'addresses and other names beside e-mails' );
foreach ( array( 'https://www.kooch-new.com', 'https://kooch-new.com/shop', 'http://kooch-new.com:8080' ) as $to ) {
	$e = new Kooch_Replacer( array( 'http://temp.ir' ), $to, array(), '/x/y', true );
	same( "info@kooch-new.com $to/a", $e->value( 'info@temp.ir http://temp.ir/a' ), "e-mail gets the bare domain of $to" );
}
$e = new Kooch_Replacer( array( 'http://temp.ir/wp' ), $n, array(), '/x/y', true );
same( 's:18:"info@kooch-new.com";', $e->value( 's:12:"info@temp.ir";' ), 'e-mail of a site in a folder, serialized' );

// Serialized values.
class Kooch_Thing {
	public $a = 'http://temp.ir/a';
	protected $b = array( 'x' => 'http://temp.ir' );
	private $c = 1.1;
	public $self;
}
$thing       = new Kooch_Thing();
$thing->self = $thing;
$data        = array(
	'url'                 => 'http://temp.ir/کتاب',
	'http://temp.ir/key'  => true,
	'nested'              => serialize( array( 'u' => 'http://temp.ir', 'deep' => serialize( array( 'http://temp.ir/z' ) ) ) ),
	'json'                => '{"u":"http:\/\/temp.ir"}',
	'thing'               => $thing,
	'float'               => 0.1,
	'null'                => null,
	'int'                 => -5,
	'quote'               => 'a";s:1:"b http://temp.ir";}',
);
$got = unserialize( $r->value( serialize( $data ) ) );
same( "$n/کتاب", $got['url'], 'serialized: string' );
same( true, $got[ "$n/key" ] ?? null, 'serialized: key' );
$nested = unserialize( $got['nested'] );
same( array( "$n/z" ), unserialize( $nested['deep'] ), 'serialized three levels deep' );
same( '{"u":"https:\/\/kooch-new.com"}', $got['json'], 'serialized: json inside' );
same( 'a";s:1:"b ' . $n . '";}', $got['quote'], 'serialized: text that looks like serialized data' );
same( true, $got['thing'] instanceof Kooch_Thing && $got['thing']->self === $got['thing'] && "$n/a" === $got['thing']->a, 'serialized: object and its reference' );
same( true, false !== strpos( print_r( $got['thing'], true ), "[x] => $n\n" ), 'serialized: protected property' );
same( array( 0.1, null, -5 ), array( $got['float'], $got['null'], $got['int'] ), 'serialized: other types' );
$object = 'O:7:"Missing":1:{s:1:"u";s:14:"http://temp.ir";}';
same( 'O:7:"Missing":1:{s:1:"u";s:21:"https://kooch-new.com";}', $r->value( $object ), 'serialized: class that does not exist' );
same( 's:99:"https://kooch-new.com";', $r->value( 's:99:"http://temp.ir";' ), 'broken serialized data is treated as text' );
same( serialize( "$n/a" ), $r->value( serialize( 'http://temp.ir/a' ) ), 'serialized: lone string' );

// Folders on the same domain, both directions, and an address inside the new address.
$down = new Kooch_Replacer( array( 'https://kooch-new.com/new' ), 'https://kooch-new.com', array(), '/x/y' );
same( 'https://kooch-new.com/a https://kooch-new.com/newsletter https://kooch-new.com/news/ https://kooch-new.com', $down->value( 'https://kooch-new.com/new/a https://kooch-new.com/newsletter https://kooch-new.com/news/ https://kooch-new.com/new' ), 'from a folder to the root' );
same( 'https:\/\/kooch-new.com\/a', $down->value( 'https:\/\/kooch-new.com\/new\/a' ), 'from a folder to the root, json' );
same( 'https%3A%2F%2Fkooch-new.com%2Fa', $down->value( 'https%3A%2F%2Fkooch-new.com%2Fnew%2Fa' ), 'from a folder to the root, encoded' );
$up = new Kooch_Replacer( array( 'https://kooch-new.com' ), 'https://kooch-new.com/new', array(), '/x/y' );
same( 'https://kooch-new.com/new/a', $up->value( 'https://kooch-new.com/a' ), 'from the root to a folder, once' );
$sub = new Kooch_Replacer( array( 'https://new.kooch-new.com' ), 'https://kooch-new.com', array(), '/x/y' );
same( 'https://kooch-new.com/a https://kooch-new.com/b', $sub->value( 'https://new.kooch-new.com/a https://kooch-new.com/b' ), 'from a subdomain to the main domain' );
$two = new Kooch_Replacer( array( 'https://a.ir', 'https://a.ir/wp' ), 'https://b.ir', array(), '/x/y' );
same( 'https://b.ir/x https://b.ir/wp-content/y', $two->value( 'https://a.ir/x https://a.ir/wp/wp-content/y' ), 'WordPress in its own folder' );

// Local sites.
$local = new Kooch_Replacer( array( 'http://localhost:8080' ), 'https://kooch-new.com', array( 'C:\\xampp\\htdocs\\site' ), '/home/u/public_html' );
same( 'https://kooch-new.com/a localhost http://localhost/b', $local->value( 'http://localhost:8080/a localhost http://localhost/b' ), 'localhost with a port only' );
same( 'https%3A%2F%2Fkooch-new.com%2Fa', $local->value( 'http%3A%2F%2Flocalhost%3A8080%2Fa' ), 'encoded port' );
same( '/home/u/public_html/wp-content', $local->value( 'C:\\xampp\\htdocs\\site/wp-content' ), 'windows folder' );
$port = new Kooch_Replacer( array( 'http://temp.ir' ), 'http://localhost:8090', array(), '/x/y' );
same( 'http%3A%2F%2Flocalhost%3A8090%2Fa http://localhost:8090/a', $port->value( 'http%3A%2F%2Ftemp.ir%2Fa http://temp.ir/a' ), 'port in the new address' );

// Speed: a 4 MB page-builder value.
$big   = str_repeat( '{"image":{"url":"http:\/\/temp.ir\/wp-content\/uploads\/a.jpg","id":12},"text":"متن"},', 45000 );
$start = microtime( true );
$out   = $r->value( $big );
same( 0, preg_match( '/temp\.ir/', $out ), sprintf( '%.1f MB in %.2f s', strlen( $big ) / 1048576, microtime( true ) - $start ) );

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
