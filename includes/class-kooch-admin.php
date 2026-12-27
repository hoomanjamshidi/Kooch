<?php
/**
 * The screen in wp-admin and its requests.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin side.
 */
class Kooch_Admin {

	private const SLUG = 'kooch';

	/**
	 * A package holds the whole site, so only a full administrator may make one.
	 */
	private const CAP = 'manage_options';

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_kooch', array( self::class, 'request' ) );
		add_action( 'admin_post_kooch_installer', array( self::class, 'installer' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KOOCH_FILE ), array( self::class, 'link' ) );
	}

	/**
	 * Menu item.
	 */
	public static function menu(): void {
		$icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="20" height="20"><path fill="black" fill-rule="evenodd" d="M10.5 20.5h30A7.5 7.5 0 0 1 48 28v3.5H3V28a7.5 7.5 0 0 1 7.5-7.5ZM3 34.5h45V51a7.5 7.5 0 0 1-7.5 7.5h-30A7.5 7.5 0 0 1 3 51ZM23.5 36.5 13.5 46.5l10 10 3.5-3.5-4-4H38v-5H23l4-4ZM22 5h13v5H22ZM42 5h11a8 8 0 0 1 8 8v3h-5v-3a3 3 0 0 0-3-3H42ZM56 23h5v11a8 8 0 0 1-8 8h-1v-5h1a3 3 0 0 0 3-3Z"/></svg>';
		add_menu_page( __( 'کوچ', 'kooch' ), __( 'کوچ', 'kooch' ), self::CAP, self::SLUG, array( self::class, 'screen' ), 'data:image/svg+xml;base64,' . base64_encode( $icon ), 76 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress wants menu icons this way.
	}

	/**
	 * Link in the plugin list.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function link( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'ساخت بسته', 'kooch' ) . '</a>' );
		return $links;
	}

	/**
	 * Files of the screen.
	 *
	 * @param string $hook Current screen.
	 */
	public static function assets( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		remove_all_actions( 'admin_notices' ); // Notices of other plugins do not belong in this screen.
		remove_all_actions( 'all_admin_notices' );
		wp_enqueue_style( 'kooch', KOOCH_URL . 'assets/plugin.css', array(), (string) filemtime( KOOCH_DIR . 'assets/plugin.css' ) );
		wp_add_inline_style( 'kooch', '@font-face{font-family:Estedad;src:url(' . esc_url_raw( KOOCH_URL . 'assets/fonts/Estedad-Variable.woff2' ) . ') format("woff2");font-weight:100 900;font-display:swap}' );
		wp_enqueue_script( 'kooch', KOOCH_URL . 'assets/plugin.js', array(), (string) filemtime( KOOCH_DIR . 'assets/plugin.js' ), true );
		$unfinished = Kooch_Builder::unfinished();
		if ( $unfinished ) {
			Kooch_Background::watch(); // In case the list of scheduled jobs was emptied meanwhile.
		}
		$data = array(
			'ajax'       => admin_url( 'admin-ajax.php' ),
			'asset'      => KOOCH_URL . 'assets/plugin.css',
			'nonce'      => wp_create_nonce( 'kooch' ),
			'site'       => Kooch_Site::facts(),
			'blockers'   => Kooch_Site::blockers(),
			'packages'   => Kooch_Builder::packages(),
			'unfinished' => $unfinished,
			'failed'     => Kooch_Background::failure(),
			'days'       => Kooch_Builder::KEEP_DAYS,
			'can_lock'   => function_exists( 'openssl_pbkdf2' ),
			'moved'      => Kooch_Moved::state(),
			'preview'    => home_url( '/?kooch_preview=1' ),
			'missed'     => Kooch_Site::missed( Kooch_Builder::packed() ),
			'about'      => array( // For the error report: versions only, nothing that names this site.
				'kooch'  => KOOCH_VERSION,
				'php'    => PHP_VERSION,
				'wp'     => get_bloginfo( 'version' ),
				'server' => (string) strtok( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? '' ) ), ' ' ),
			),
		);
		wp_add_inline_script( 'kooch', 'window.KOOCH = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The screen; drawn by assets/plugin.js.
	 */
	public static function screen(): void {
		echo '<div id="kooch" dir="rtl" lang="fa"><noscript>' . esc_html__( 'برای کار با کوچ، جاوااسکریپت مرورگر باید روشن باشد.', 'kooch' ) . '</noscript></div>';
	}

	/**
	 * Requests of the screen.
	 */
	public static function request(): void {
		check_ajax_referer( 'kooch', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( __( 'اجازهٔ این کار را ندارید.', 'kooch' ), 403 );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$id = isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '';
		// Name of one stay on the screen, chosen by the browser; only ever compared.
		$visit = isset( $_POST['visit'] ) ? sanitize_key( $_POST['visit'] ) : '';
		// Only packing needs what the blockers are about. A closed site must open again whatever is wrong with the host.
		$blockers = in_array( $do, array( 'create', 'confirm', 'step' ), true ) ? Kooch_Site::blockers() : array();
		if ( $blockers ) {
			wp_send_json_error( $blockers[0], 409 );
		}
		try {
			switch ( $do ) {
				case 'create':
					$id = Kooch_Builder::create();
					Kooch_Background::begin( $id );
					wp_send_json_success( Kooch_Builder::view( Kooch_Builder::job( $id ) ) );
					break;
				case 'step':
					Kooch_Builder::back( $id, $visit );
					Kooch_Background::stand_by( $id );
					wp_send_json_success( Kooch_Builder::step( $id, isset( $_POST['seconds'] ) ? absint( $_POST['seconds'] ) : 0, isset( $_POST['level'] ) ? absint( $_POST['level'] ) : 0 ) );
					break;
				case 'leave':
					Kooch_Background::leave( $id, $visit );
					exit;
				case 'confirm':
					// Before the database is read, or an order could still slip in between.
					if ( ! empty( $_POST['repair'] ) && 'ready' === Kooch_Builder::job( $id )['phase'] && '' === Kooch_Moved::state()['mode'] ) {
						$repair = array(
							'mode' => 'repair',
							'jobs' => true,
						);
						Kooch_Moved::close( $repair + Kooch_Moved::state(), true );
					}
					$skip = json_decode( isset( $_POST['skip'] ) ? (string) wp_unslash( $_POST['skip'] ) : '[]', true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the known folders in confirm().
					Kooch_Builder::confirm( $id, is_array( $skip ) ? array_filter( $skip, 'is_string' ) : array(), ! empty( $_POST['lock'] ) && function_exists( 'openssl_pbkdf2' ) );
					Kooch_Background::watch();
					wp_send_json_success( array( 'moved' => Kooch_Moved::state() ) );
					break;
				case 'close':
					$wanted = array(
						'mode'  => isset( $_POST['mode'] ) ? sanitize_key( $_POST['mode'] ) : '',
						'url'   => isset( $_POST['url'] ) ? sanitize_text_field( wp_unslash( $_POST['url'] ) ) : '',
						'title' => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
						'text'  => isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '',
						'jobs'  => ! empty( $_POST['jobs'] ),
					);
					$answer = Kooch_Moved::close( $wanted, ! empty( $_POST['force'] ) );
					// Counted after closing: until then somebody could still order.
					wp_send_json_success( $answer + array( 'missed' => Kooch_Site::missed( Kooch_Builder::packed() ) ) );
					break;
				case 'open':
					Kooch_Moved::open();
					wp_send_json_success();
					break;
				case 'delete':
					Kooch_Builder::delete( $id );
					wp_send_json_success( Kooch_Builder::packages() );
					break;
			}
			wp_send_json_error( null, 400 );
		} catch ( Throwable $e ) {
			wp_send_json_error(
				array(
					'text' => $e->getMessage(),
					'code' => $e->getCode(),
				)
			);
		}
	}

	/**
	 * Download installer.php of a package.
	 */
	public static function installer(): void {
		check_admin_referer( 'kooch', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'اجازهٔ این کار را ندارید.', 'kooch' ), '', array( 'response' => 403 ) );
		}
		try {
			$job  = Kooch_Builder::job( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' );
			$file = Kooch_Installer_File::make( $job );
		} catch ( RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 404 ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean(); // Anything another plugin printed would break the file.
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . ( $job['name'] ?? 'installer.php' ) . '"' );
		header( 'Content-Length: ' . strlen( $file ) );
		echo $file; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download.
		exit;
	}
}
