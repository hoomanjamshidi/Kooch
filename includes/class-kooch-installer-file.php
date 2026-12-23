<?php
/**
 * Puts installer.php together: one file with the code, the screen and the font, made for one package.
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maker of the installer file.
 */
class Kooch_Installer_File {

	/**
	 * Classes copied into the file, in this order.
	 */
	private const CODE = array(
		'shared/class-kooch-util.php',
		'shared/class-kooch-pace.php',
		'shared/class-kooch-page.php',
		'shared/class-kooch-cipher.php',
		'shared/class-kooch-zip.php',
		'shared/class-kooch-replacer.php',
		'installer/class-kooch-import.php',
		'installer/class-kooch-setup.php',
	);

	/**
	 * Installer for a finished package.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return string PHP file.
	 */
	public static function make( array $job ): string {
		$config = array(
			'token'   => $job['token'],
			'file'    => $job['file'],
			'code'    => '' === $job['code'] ? '' : password_hash( $job['code'], PASSWORD_BCRYPT ),
			'version' => KOOCH_VERSION,
		);
		$code   = "<?php\n/**\n * کوچ: اینستالر سایت. این فایل را کنار فایل زیپ آپلود کنید و در مرورگر باز کنید.\n * بعد از نصب، هر دو فایل را پاک کنید (دکمهٔ آن در پایان نصب هست).\n */\n\n";
		foreach ( self::CODE as $file ) {
			$code .= preg_replace( '/^<\?php\s*(?:\/\*\*.*?\*\/)?/s', '', self::read( $file ), 1 );
		}
		$code .= "\n( new Kooch_Setup( __DIR__, __FILE__, " . var_export( $config, true ) . " ) )->run();\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- code for the file.

		// The screen follows the code as plain text; PHP stops reading at this call.
		$font = 'data:font/woff2;base64,' . base64_encode( self::read( 'assets/fonts/Estedad-Variable.woff2' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a font inside CSS.
		$css  = '@font-face{font-family:Estedad;src:url(' . $font . ') format("woff2");font-weight:100 900;font-display:swap}' . self::read( 'assets/installer.css' );
		return $code . "__halt_compiler();\n" . $css . "\n/*kooch:script*/\n" . str_replace( '</script', '<\/script', self::read( 'assets/installer.js' ) );
	}

	/**
	 * Read a file of the plugin.
	 *
	 * @param string $file Path from the plugin folder.
	 * @return string
	 */
	private static function read( string $file ): string {
		return (string) file_get_contents( KOOCH_DIR . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file.
	}
}
