<?php
/**
 * Rewrites the old site's addresses and folder path to the new ones, in any form a WordPress database
 * keeps them: plain, http/https, with or without www, protocol-relative, JSON-escaped (page builders),
 * URL-encoded, and inside serialized PHP values, whose string lengths are corrected.
 *
 * Every value is rewritten in one pass, so the result of one rule is never changed again by another:
 * moving «a.com/new» to «a.com», or the other way, is safe.
 *
 * @package Kooch
 */

/**
 * Address rewriter.
 */
class Kooch_Replacer {

	/**
	 * A slash as written in plain text, JSON (any depth of escaping) and encoded addresses.
	 */
	const SLASH = '(?:\\\\*/|\\\\+u002F|%2F|%252F)';

	/**
	 * A colon in the same forms.
	 */
	const COLON = '(?::|\\\\+u003A|%3A|%253A|&#0*58;)';

	/**
	 * What may not follow a match: more of the same name («site.ir» in «site.ir.example», «/new» in
	 * «/newsletter»), a port, or an encoded letter.
	 */
	const END = '(?![A-Za-z0-9_\-])(?!\.[A-Za-z0-9])(?!:\d)(?!%(?!(?:25)?(?:2F|3F|23|22|26|27|20|5C|3C|3E|0A|0D|7C|2C|29|5D|7D)))';

	/**
	 * What may not come before a bare host or a path. An «n» after a backslash is a JSON line break, and
	 * the digits of «%3D» are an encoded sign.
	 */
	const BEGIN = '(?:(?<![A-Za-z0-9_.\-])|(?<=\\\\[nrt])|(?<=%[0-9A-F][0-9A-F]))';

	/**
	 * The combined rule, or an empty string when nothing has to change.
	 *
	 * @var string
	 */
	private $rule = '';

	/**
	 * Short texts one of which is in every value worth looking at.
	 *
	 * @var string[]
	 */
	private $hints = array();

	/**
	 * Finds what is left of the old host, or an empty string when old and new hosts are the same.
	 *
	 * @var string
	 */
	private $rest = '';

	/**
	 * New address: scheme, host (with port) and path («/shop» or empty).
	 *
	 * @var string[]
	 */
	private $to;

	/**
	 * New folder, without a slash at the end.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Addresses changed so far.
	 *
	 * @var int
	 */
	public $count = 0;

	/**
	 * Build the rules.
	 *
	 * @param string[] $urls   Addresses of the old site (home and site address).
	 * @param string   $url    Address of the new site.
	 * @param string[] $dirs   Folder of the old site (as configured and as resolved).
	 * @param string   $dir    Folder of the new site.
	 * @param bool     $emails Also change e-mail addresses on the old host.
	 */
	public function __construct( array $urls, $url, array $dirs, $dir, $emails = false ) {
		$this->to  = self::parts( $url );
		$this->dir = rtrim( str_replace( '\\', '/', $dir ), '/' );

		$from = array();
		foreach ( $urls as $old ) {
			$old = self::parts( $old );
			if ( $old['host'] ) {
				$from[ $old['bare'] . $old['path'] ] = $old;
			}
		}
		krsort( $from ); // The longer address first: «a.ir/wp» before «a.ir».

		$full  = array();
		$plain = array();
		$mail  = array();
		$rest  = array();
		foreach ( $from as $old ) {
			$host          = str_replace( '\:', self::COLON, self::quote( $old['bare'] ) );
			$name          = $host . self::path_rule( $old['path'] );
			$full[]        = $name;
			$this->hints[] = strtok( $old['bare'], ':' );
			// «localhost» or an IP address without a port is also the address of a mail or database server.
			if ( strpos( $old['bare'], ':' ) || ( strpos( $old['bare'], '.' ) && ! preg_match( '/^[\d.]+$/', $old['bare'] ) ) ) {
				$plain[] = $name;
				$mail[]  = self::quote( strtok( $old['bare'], ':' ) );
			}
			if ( $old['bare'] !== $this->to['bare'] ) {
				$rest[] = $host;
			}
		}

		$rules = array();
		if ( $full ) {
			$rules[] = '(?<url>(?:(?<scheme>https?)(?<colon>' . self::COLON . '))?(?<s>' . self::SLASH . ')\k<s>(?:www\.)?(?:' . implode( '|', $full ) . ')' . self::END . ')';
		}
		$folders = array();
		foreach ( array_unique( $dirs ) as $old ) {
			$parts = preg_split( '~[\\\\/]+~', trim( $old, '\\/' ), -1, PREG_SPLIT_NO_EMPTY );
			if ( count( $parts ) < 2 || implode( '/', $parts ) === trim( $this->dir, '/' ) ) {
				continue; // «/www» alone is too short to be sure of.
			}
			$between       = '(?:' . self::SLASH . '|\\\\+)';
			$lead          = preg_match( '~^[A-Za-z]:~', $old ) ? '' : self::SLASH;
			$folders[]     = $lead . implode( $between, array_map( array( __CLASS__, 'quote' ), $parts ) );
			$this->hints[] = end( $parts );
		}
		if ( $folders ) {
			$rules[] = '(?<dir>' . self::BEGIN . '(?:' . implode( '|', $folders ) . ')' . self::END . ')';
		}
		if ( $emails && $mail ) {
			$rules[] = '(?<mail>(?:(?<=@)|(?<=%40))(?:www\.)?(?:' . implode( '|', $mail ) . ')' . self::END . ')';
		}
		if ( $plain ) {
			$rules[] = '(?<host>' . self::BEGIN . '(?<!@)(?<!%40)(?:www\.)?(?:' . implode( '|', $plain ) . ')' . self::END . ')';
		}
		if ( $rules ) {
			$this->rule = '~' . implode( '|', $rules ) . '~i';
		}
		if ( $rest ) {
			$this->rest = '~(?<![A-Za-z0-9.\-])(?:www\.)?(?:' . implode( '|', $rest ) . ')' . self::END . '~i';
		}
		$this->hints = array_values( array_unique( $this->hints ) );
	}

	/**
	 * Rewrite a database value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function value( $value ) {
		if ( ! $this->hinted( $value ) ) {
			return $value;
		}
		if ( preg_match( '/^\s*(?:[aOC]:\d+:|s:\d+:")/', $value ) ) {
			$done = $this->serialized( $value );
			if ( null !== $done ) {
				return $done;
			}
		}
		return $this->text( $value );
	}

	/**
	 * Whether the old host is still mentioned (an e-mail address, for example).
	 *
	 * @param string $value Value after the rewrite.
	 * @return bool
	 */
	public function remains( $value ) {
		return '' !== $this->rest && $this->hinted( $value ) && 1 === preg_match( $this->rest, $value );
	}

	/**
	 * Rewrite plain text (also CSS, JSON and HTML files).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function text( $text ) {
		if ( '' === $this->rule ) {
			return $text;
		}
		$done = preg_replace_callback( $this->rule, array( $this, 'swap' ), $text );
		return null === $done ? $text : $done; // Null only when PCRE gives up; the leftover report shows it.
	}

	/**
	 * Whether a value can hold an old address at all.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private function hinted( $value ) {
		foreach ( $this->hints as $hint ) {
			if ( false !== stripos( $value, $hint ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replacement of one match, written the way the match was (escaped, encoded, with or without scheme).
	 *
	 * @param string[] $m Match.
	 * @return string
	 */
	private function swap( array $m ) {
		++$this->count;
		$slash = preg_match( '~' . self::SLASH . '~i', $m[0], $s ) ? $s[0] : '/';
		if ( isset( $m['dir'] ) && '' !== $m['dir'] ) {
			return str_replace( '/', $slash, $this->dir );
		}
		if ( isset( $m['mail'] ) && '' !== $m['mail'] ) {
			return strtok( $this->to['bare'], ':' ); // A mailbox has no «www», no port and no folder.
		}
		$colon = isset( $m['colon'] ) && '' !== $m['colon'] ? $m['colon'] : ':';
		$name  = str_replace( ':', $colon, $this->to['host'] ) . str_replace( '/', $slash, $this->to['path'] );
		if ( '' === $m['url'] ) {
			return $name;
		}
		return ( isset( $m['scheme'] ) && '' !== $m['scheme'] ? $this->to['scheme'] . $colon : '' ) . $slash . $slash . $name;
	}

	/**
	 * Rewrite the strings inside a serialized value and correct their lengths. The value is read as text, not
	 * unserialized: objects of any class, references and floats stay byte for byte as they were.
	 *
	 * @param string $value Serialized value.
	 * @return string|null Null when it is not valid serialized data.
	 */
	private function serialized( $value ) {
		$count = $this->count;
		$out   = '';
		$depth = 0;
		$end   = strlen( $value );
		$at    = strspn( $value, " \t\r\n" );
		$lead  = substr( $value, 0, $at );
		while ( $at < $end ) {
			if ( '}' === $value[ $at ] ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
				$out .= '}';
				++$at;
			} elseif ( preg_match( '/\Gs:(\d+):"/', $value, $m, 0, $at ) ) {
				$length = (int) $m[1];
				$at    += strlen( $m[0] );
				if ( '";' !== substr( $value, $at + $length, 2 ) ) {
					break;
				}
				$text = $this->value( substr( $value, $at, $length ) );
				$out .= 's:' . strlen( $text ) . ':"' . $text . '";';
				$at  += $length + 2;
			} elseif ( preg_match( '/\G(?:a:\d+|O:\d+:"[^"]*":\d+):\{/', $value, $m, 0, $at ) ) {
				++$depth;
				$out .= $m[0];
				$at  += strlen( $m[0] );
				continue; // An open list or object is never the end of the value.
			} elseif ( preg_match( '/\G(?:N;|[ibdrR]:[^;"{}]*;|E:\d+:"[^"]*";)/', $value, $m, 0, $at ) ) {
				$out .= $m[0];
				$at  += strlen( $m[0] );
			} elseif ( preg_match( '/\G(C:\d+:"[^"]*"):(\d+):\{/', $value, $m, 0, $at ) ) {
				$length = (int) $m[2];
				$at    += strlen( $m[0] );
				if ( '}' !== substr( $value, $at + $length, 1 ) ) {
					break;
				}
				$text = $this->value( substr( $value, $at, $length ) );
				$out .= $m[1] . ':' . strlen( $text ) . ':{' . $text . '}';
				$at  += $length + 1;
			} else {
				break;
			}
			if ( 0 === $depth ) {
				$tail = substr( $value, $at );
				if ( '' === trim( $tail ) ) {
					return $lead . $out . $tail;
				}
				break;
			}
		}
		$this->count = $count;
		return null;
	}

	/**
	 * Rule of an address path.
	 *
	 * @param string $path «/blog/new» or empty.
	 * @return string
	 */
	private static function path_rule( $path ) {
		$rule = '';
		foreach ( array_filter( explode( '/', $path ), 'strlen' ) as $part ) {
			$forms = array_unique( array( self::quote( $part ), self::quote( rawurlencode( rawurldecode( $part ) ) ), self::quote( rawurldecode( $part ) ) ) );
			$rule .= self::SLASH . '(?:' . implode( '|', $forms ) . ')';
		}
		return $rule;
	}

	/**
	 * Text as a literal part of a rule.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function quote( $text ) {
		return preg_quote( $text, '~' );
	}

	/**
	 * Parts of an address.
	 *
	 * @param string $url Address.
	 * @return array{scheme: string, host: string, bare: string, path: string} «bare» is the host without www.
	 */
	private static function parts( $url ) {
		$url  = parse_url( trim( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- also runs without WordPress.
		$host = strtolower( isset( $url['host'] ) ? $url['host'] : '' ) . ( isset( $url['port'] ) ? ':' . $url['port'] : '' );
		return array(
			'scheme' => isset( $url['scheme'] ) ? strtolower( $url['scheme'] ) : 'http',
			'host'   => $host,
			'bare'   => preg_replace( '/^www\./', '', $host ),
			'path'   => isset( $url['path'] ) ? rtrim( $url['path'], '/' ) : '',
		);
	}
}
