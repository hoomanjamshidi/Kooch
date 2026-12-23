<?php
/**
 * A page that stands alone: no theme, no plugin, no file of WordPress. Shown to visitors while a site is being
 * moved (installer) or is under repair (plugin).
 *
 * @package Kooch
 */

/**
 * Standing page.
 */
class Kooch_Page {

	/**
	 * The page.
	 *
	 * @param string $name  Site name.
	 * @param string $title Title.
	 * @param string $text  Text; line breaks are kept.
	 * @param string $font  Address of the Estedad font file; empty for the fonts of the device.
	 * @return string
	 */
	public static function html( $name, $title, $text, $font = '' ) {
		$name  = htmlspecialchars( $name, ENT_QUOTES, 'UTF-8' );
		$title = htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' );
		$text  = nl2br( htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ) );
		$face  = '' === $font ? '' : '@font-face{font-family:Estedad;src:url("' . htmlspecialchars( $font, ENT_QUOTES, 'UTF-8' ) . '") format("woff2");font-weight:100 900;font-display:swap}';
		$birds = '';
		// Text, birds and land each have a band of their own, so that nothing covers the text on any screen. The land
		// is at least 19% of the width high: less would cut the peaks off.
		// Places of the birds inside their band, in percent.
		foreach ( array( array( 22, 44, 30 ), array( 34, 24, 21 ), array( 37, 64, 21 ), array( 49, 10, 20 ), array( 53, 78, 20 ), array( 66, 2, 18 ), array( 70, 88, 18 ) ) as $i => $b ) {
			$birds .= '<i style="left:' . $b[0] . '%;top:' . $b[1] . '%;width:' . $b[2] . 'px;animation-delay:-' . ( $i * 0.4 ) . 's"><svg viewBox="0 0 40 24"><path style="animation-delay:-' . ( $i * 0.3 ) . 's" fill="' . ( $i ? '#14204a' : '#f0603a' ) . '" d="M20 20C16.5 11.5 10.5 6.5 1 5c8-3.5 16-.5 19 9 3-9.5 11-12.5 19-9-9.5 1.5-15.5 6.5-19 15Z"/></svg></i>';
		}
		return '<!DOCTYPE html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex"><meta name="theme-color" content="#a9c3f8"><title>' . $name . '</title><style>' . $face . '
*{box-sizing:border-box;margin:0}
html{background:#22349c;-webkit-text-size-adjust:100%}
body{display:flex;flex-direction:column;min-height:100vh;min-height:100dvh;overflow-x:hidden;background:linear-gradient(#a9c3f8,#dfe8fe 55%,#ffe6d2 86%);color:#14204a;font:400 clamp(16px,1.1vw + 12px,20px)/1.9 Estedad,Tahoma,sans-serif;text-align:center}
main{flex:1 0 auto;display:grid;justify-items:center;align-content:center;padding:max(32px,env(safe-area-inset-top)) max(20px,env(safe-area-inset-right)) 12px max(20px,env(safe-area-inset-left))}
b{max-width:100%;padding:4px 18px;border-radius:24px;background:rgba(255,255,255,.62);font-weight:700;overflow-wrap:anywhere}
h1{max-width:18em;margin:clamp(10px,2vh,18px) 0 6px;font-size:clamp(28px,3.4vw + 16px,60px);font-weight:900;line-height:1.4;overflow-wrap:anywhere;text-wrap:balance}
p{max-width:34em;color:#2c3a6b;overflow-wrap:anywhere;text-wrap:pretty}
.sky{flex:none;position:relative;width:min(100%,420px);height:clamp(84px,15vh,140px);margin:clamp(6px,2vh,22px) auto}
i{position:absolute;animation:bob 3.4s ease-in-out infinite}i svg{display:block;width:100%;overflow:visible}
i path{transform-origin:20px 15px;animation:flap 1.1s ease-in-out infinite}
.land{flex:none;position:relative;height:max(clamp(170px,36vh,420px),19vw)}
.land svg{position:absolute;inset:0;display:block;width:100%;height:100%}
.land span{position:absolute;left:clamp(20px,9%,170px);top:-4%;width:clamp(56px,11vh,112px);aspect-ratio:1;border-radius:50%;background:#ff9d73}
@media(max-height:520px){main{padding-top:max(16px,env(safe-area-inset-top));padding-bottom:4px}h1{margin:6px 0 2px;font-size:clamp(24px,5.5vw,34px)}body{line-height:1.7}.sky{height:52px;margin:4px auto}.sky svg{scale:.8}.land{height:max(92px,19vw)}}
@keyframes flap{50%{transform:scaleY(.3)}}@keyframes bob{50%{translate:0 7px}}
@media(prefers-reduced-motion:reduce){i,i path{animation:none}}
</style></head><body><main><b>' . $name . '</b><h1>' . $title . '</h1><p>' . $text . '</p></main><div class="sky" aria-hidden="true">' . $birds . '</div>
<div class="land" aria-hidden="true"><span></span><svg viewBox="0 0 1200 250" preserveAspectRatio="xMidYMax slice"><path fill="#b7c7f3" d="M0 160 96 86l70 44L284 44l92 74 104-58 116 72 124-94 88 66 110-78 122 88 88-52 72 46v142H0Z"/><path fill="#7f97e2" d="M0 192 124 112l92 58 132-92 108 86 96-48 128 70 116-88 112 74 98-60 120 72 74-44v160H0Z"/><path fill="#b3c3f4" d="m124 112-64 41 27-8 12 17 17-26Zm224-34-79 55 32-10 12 19 21-31Zm448 20-70 53 28-10 14 19 18-32Zm210 14-56 34 24-6 12 16 12-22Z"/><path fill="#3a55c4" d="M0 154c140-18 260-2 430 38s330 26 480-4 200-36 290-32v94H0Z"/><path fill="#22349c" d="M0 228c190-22 372-14 560-2s400 8 640-12v36H0Z"/><g transform="translate(560 150)"><path fill="#14204a" d="M2 50 21 14q14 8 28-9 14 17 28 9l19 36Z"/><path fill="#f0603a" d="M12 32h74l3 5H9Z"/><path fill="#ffc54a" d="m41 50 8-22 8 22Z"/></g></svg></div></body></html>';
	}
}
