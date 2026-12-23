<?php
/**
 * Fits the work to the host. The site must stay up while a package is built on it, so speed comes last.
 *
 * The browser sees how long the site takes to answer, picks a level from 0 (fast) to 3 (very gentle) and
 * rests between two steps (app/src/lib/request.ts). This class adds what only the server sees: its load,
 * its memory, its disk and its time limit. There is no sleeping in here on purpose: a sleeping request keeps
 * one of the few PHP processes of a weak host from the visitors.
 *
 * @package Kooch
 */

/**
 * Pace of one request.
 */
class Kooch_Pace {

	/**
	 * Compression per level: less of it costs a slightly bigger archive and far less processor time.
	 */
	const SQUEEZE = array( 6, 5, 3, 1 );

	/**
	 * Free disk space that is never touched: a full disk stops the database of the running site.
	 */
	const DISK = 209715200;

	/**
	 * Level in use, 0 to 3.
	 *
	 * @var int
	 */
	public $level;

	/**
	 * Moment to stop.
	 *
	 * @var float
	 */
	private $until;

	/**
	 * When the work began.
	 *
	 * @var float
	 */
	private $start;

	/**
	 * Set the pace of this request.
	 *
	 * @param float $seconds Longest time to work.
	 * @param int   $level   Level the browser asks for.
	 */
	public function __construct( $seconds, $level = 0 ) {
		$this->level = max( 0, min( 3, (int) $level ), self::load_level() );
		$this->start = microtime( true );
		$this->until = $this->start + $seconds;
	}

	/**
	 * Pace of a step, inside the time limit of the host.
	 *
	 * @param int $seconds Seconds the browser asks for.
	 * @param int $level   Level the browser asks for.
	 * @return Kooch_Pace
	 */
	public static function step( $seconds, $level ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore -- refused on some hosts; the length below holds anyway.
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$limit = (int) ini_get( 'max_execution_time' );
		return new self( max( 1, min( 8, $seconds > 0 ? $seconds : 3, $limit > 0 ? $limit / 4 : 8 ) ), $level );
	}

	/**
	 * Whether the time is up.
	 *
	 * @return bool
	 */
	public function is_over() {
		return microtime( true ) >= $this->until;
	}

	/**
	 * Seconds of work so far. What a request took beyond this is WordPress starting up and waiting in line,
	 * which is what a visitor waits for as well.
	 *
	 * @return float
	 */
	public function spent() {
		return round( microtime( true ) - $this->start, 3 );
	}

	/**
	 * Memory limit of the host as it was at the first call, in bytes; 0 or less means none.
	 *
	 * @return int
	 */
	public static function memory() {
		static $bytes = null;
		if ( null === $bytes ) {
			$bytes = self::bytes( (string) ini_get( 'memory_limit' ) );
		}
		return $bytes;
	}

	/**
	 * Bytes one piece of work may hold in memory.
	 *
	 * @param int $most Upper bound; also used when PHP has no limit.
	 * @return int
	 */
	public static function room( $most ) {
		$limit = self::bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return $most;
		}
		// A piece exists up to eight times at once: raw, compressed, encoded, and in the buffers between.
		return (int) max( 262144, min( $most, ( $limit - memory_get_usage( true ) ) / 8 ) );
	}

	/**
	 * Stop before the disk is full.
	 *
	 * @param string $dir Folder on the disk.
	 * @throws RuntimeException When too little is left.
	 */
	public static function check_disk( $dir ) {
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore -- forbidden on some hosts.
		if ( is_float( $free ) && $free < self::DISK ) {
			throw new RuntimeException( 'فضای دیسک هاست رو به تمام شدن است.', 507 );
		}
	}

	/**
	 * Level the load of the server asks for. On a shared host this is the whole machine, busy neighbours included.
	 *
	 * @return int
	 */
	private static function load_level() {
		static $level = null;
		if ( null === $level ) {
			$level = 0;
			$load  = function_exists( 'sys_getloadavg' ) ? @sys_getloadavg() : false; // phpcs:ignore -- not on every system.
			$cpus  = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore -- closed on some hosts.
			$cores = is_string( $cpus ) ? preg_match_all( '/^processor\s*:/m', $cpus ) : 0;
			if ( is_array( $load ) && $cores > 0 ) {
				$share = $load[0] / $cores;
				$level = $share > 1.5 ? 3 : ( $share > 1 ? 2 : ( $share > 0.75 ? 1 : 0 ) );
			}
		}
		return $level;
	}

	/**
	 * Bytes of a PHP size such as «128M».
	 *
	 * @param string $size Size.
	 * @return int
	 */
	private static function bytes( $size ) {
		$unit = strpos( 'kmg', strtolower( substr( trim( $size ), -1 ) ) );
		return (int) $size * ( false === $unit || '' === trim( $size ) ? 1 : 1024 ** ( $unit + 1 ) );
	}
}
