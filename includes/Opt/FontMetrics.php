<?php
/**
 * Static font metric override library for CLS=0 webfont fallbacks.
 *
 * Strictly zero external requests (enforced by tests/lint-invariants.php): uses a curated
 * pure-PHP metric table for the top 50 web fonts commonly used on modern AI
 * WordPress sites to emit metric-matched @font-face fallbacks using
 * size-adjust, ascent-override, descent-override, and line-gap-override.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

defined( 'ABSPATH' ) || exit;

final class FontMetrics {

	/**
	 * Top 50 web fonts mapped to system fallback metrics.
	 * Keys are lowercased canonical font-family names.
	 *
	 * @var array<string,array{base:string,size:string,ascent:string,descent:string,gap:string}>
	 */
	const METRICS = array(
		'inter'               => array( 'base' => 'Arial', 'size' => '107.0%', 'ascent' => '90.4%', 'descent' => '22.5%', 'gap' => '0%' ),
		'jost'                => array( 'base' => 'Arial', 'size' => '96.3%', 'ascent' => '102.0%', 'descent' => '26.0%', 'gap' => '0%' ),
		'bodoni moda'         => array( 'base' => 'Georgia', 'size' => '115.1%', 'ascent' => '100.0%', 'descent' => '26.0%', 'gap' => '0%' ),
		'playfair display'    => array( 'base' => 'Georgia', 'size' => '112.6%', 'ascent' => '96.1%', 'descent' => '22.3%', 'gap' => '0%' ),
		'plus jakarta sans'   => array( 'base' => 'Arial', 'size' => '106.2%', 'ascent' => '93.2%', 'descent' => '24.5%', 'gap' => '0%' ),
		'dm sans'             => array( 'base' => 'Arial', 'size' => '104.5%', 'ascent' => '94.9%', 'descent' => '24.9%', 'gap' => '0%' ),
		'poppins'             => array( 'base' => 'Arial', 'size' => '112.2%', 'ascent' => '93.6%', 'descent' => '31.2%', 'gap' => '8.9%' ),
		'montserrat'          => array( 'base' => 'Arial', 'size' => '113.5%', 'ascent' => '85.3%', 'descent' => '22.1%', 'gap' => '0%' ),
		'lato'                => array( 'base' => 'Arial', 'size' => '97.7%', 'ascent' => '101.0%', 'descent' => '21.8%', 'gap' => '0%' ),
		'roboto'              => array( 'base' => 'Arial', 'size' => '100.1%', 'ascent' => '92.7%', 'descent' => '24.4%', 'gap' => '0%' ),
		'open sans'           => array( 'base' => 'Arial', 'size' => '105.4%', 'ascent' => '101.4%', 'descent' => '27.8%', 'gap' => '0%' ),
		'merriweather'        => array( 'base' => 'Georgia', 'size' => '117.3%', 'ascent' => '83.9%', 'descent' => '23.3%', 'gap' => '0%' ),
		'outfit'              => array( 'base' => 'Arial', 'size' => '103.8%', 'ascent' => '96.3%', 'descent' => '25.0%', 'gap' => '0%' ),
		'manrope'             => array( 'base' => 'Arial', 'size' => '105.6%', 'ascent' => '100.9%', 'descent' => '28.4%', 'gap' => '0%' ),
		'work sans'           => array( 'base' => 'Arial', 'size' => '111.3%', 'ascent' => '83.6%', 'descent' => '21.8%', 'gap' => '0%' ),
		'nunito'              => array( 'base' => 'Arial', 'size' => '101.2%', 'ascent' => '99.9%', 'descent' => '34.9%', 'gap' => '0%' ),
		'nunito sans'         => array( 'base' => 'Arial', 'size' => '100.8%', 'ascent' => '100.3%', 'descent' => '35.0%', 'gap' => '0%' ),
		'raleway'             => array( 'base' => 'Arial', 'size' => '104.2%', 'ascent' => '90.2%', 'descent' => '22.5%', 'gap' => '0%' ),
		'source sans 3'       => array( 'base' => 'Arial', 'size' => '94.3%', 'ascent' => '104.3%', 'descent' => '28.9%', 'gap' => '0%' ),
		'source sans pro'     => array( 'base' => 'Arial', 'size' => '94.3%', 'ascent' => '104.3%', 'descent' => '28.9%', 'gap' => '0%' ),
		'source serif 4'      => array( 'base' => 'Georgia', 'size' => '101.6%', 'ascent' => '98.0%', 'descent' => '25.5%', 'gap' => '0%' ),
		'lora'                => array( 'base' => 'Georgia', 'size' => '106.7%', 'ascent' => '94.5%', 'descent' => '25.7%', 'gap' => '0%' ),
		'cormorant garamond'  => array( 'base' => 'Georgia', 'size' => '86.4%', 'ascent' => '108.5%', 'descent' => '31.9%', 'gap' => '0%' ),
		'oswald'              => array( 'base' => 'Arial Narrow', 'size' => '96.5%', 'ascent' => '123.6%', 'descent' => '29.8%', 'gap' => '0%' ),
		'rubik'               => array( 'base' => 'Arial', 'size' => '105.7%', 'ascent' => '88.5%', 'descent' => '23.7%', 'gap' => '0%' ),
		'mulish'              => array( 'base' => 'Arial', 'size' => '101.0%', 'ascent' => '99.5%', 'descent' => '24.8%', 'gap' => '0%' ),
		'quicksand'           => array( 'base' => 'Arial', 'size' => '104.4%', 'ascent' => '95.8%', 'descent' => '23.9%', 'gap' => '0%' ),
		'barlow'              => array( 'base' => 'Arial', 'size' => '93.5%', 'ascent' => '102.7%', 'descent' => '25.7%', 'gap' => '0%' ),
		'space grotesk'       => array( 'base' => 'Arial', 'size' => '106.8%', 'ascent' => '91.8%', 'descent' => '27.2%', 'gap' => '0%' ),
		'sora'                => array( 'base' => 'Arial', 'size' => '112.4%', 'ascent' => '87.5%', 'descent' => '24.5%', 'gap' => '0%' ),
		'figtree'             => array( 'base' => 'Arial', 'size' => '100.3%', 'ascent' => '94.7%', 'descent' => '25.0%', 'gap' => '0%' ),
		'geist'               => array( 'base' => 'Arial', 'size' => '103.5%', 'ascent' => '92.0%', 'descent' => '23.0%', 'gap' => '0%' ),
		'urbanist'            => array( 'base' => 'Arial', 'size' => '98.1%', 'ascent' => '96.8%', 'descent' => '25.5%', 'gap' => '0%' ),
		'bricolage grotesque' => array( 'base' => 'Arial', 'size' => '101.8%', 'ascent' => '94.3%', 'descent' => '23.6%', 'gap' => '0%' ),
		'lexend'              => array( 'base' => 'Arial', 'size' => '111.8%', 'ascent' => '89.4%', 'descent' => '22.4%', 'gap' => '0%' ),
		'syne'                => array( 'base' => 'Arial', 'size' => '116.5%', 'ascent' => '82.1%', 'descent' => '20.9%', 'gap' => '0%' ),
		'fraunces'            => array( 'base' => 'Georgia', 'size' => '108.5%', 'ascent' => '91.1%', 'descent' => '23.5%', 'gap' => '0%' ),
		'libre baskerville'   => array( 'base' => 'Georgia', 'size' => '118.2%', 'ascent' => '82.1%', 'descent' => '22.8%', 'gap' => '0%' ),
		'pt sans'             => array( 'base' => 'Arial', 'size' => '94.1%', 'ascent' => '108.2%', 'descent' => '30.4%', 'gap' => '0%' ),
		'pt serif'            => array( 'base' => 'Georgia', 'size' => '100.6%', 'ascent' => '103.3%', 'descent' => '28.4%', 'gap' => '0%' ),
		'noto sans'           => array( 'base' => 'Arial', 'size' => '106.0%', 'ascent' => '100.8%', 'descent' => '27.6%', 'gap' => '0%' ),
		'noto serif'          => array( 'base' => 'Georgia', 'size' => '108.2%', 'ascent' => '98.8%', 'descent' => '27.1%', 'gap' => '0%' ),
		'ubuntu'              => array( 'base' => 'Arial', 'size' => '100.2%', 'ascent' => '93.0%', 'descent' => '18.9%', 'gap' => '0%' ),
		'fira sans'           => array( 'base' => 'Arial', 'size' => '98.6%', 'ascent' => '94.8%', 'descent' => '26.9%', 'gap' => '0%' ),
		'karla'               => array( 'base' => 'Arial', 'size' => '99.4%', 'ascent' => '93.0%', 'descent' => '24.6%', 'gap' => '0%' ),
		'cabin'               => array( 'base' => 'Arial', 'size' => '95.8%', 'ascent' => '100.7%', 'descent' => '26.1%', 'gap' => '0%' ),
		'ibm plex sans'       => array( 'base' => 'Arial', 'size' => '101.6%', 'ascent' => '100.9%', 'descent' => '27.1%', 'gap' => '0%' ),
		'ibm plex serif'      => array( 'base' => 'Georgia', 'size' => '106.8%', 'ascent' => '95.9%', 'descent' => '25.7%', 'gap' => '0%' ),
		'archivo'             => array( 'base' => 'Arial', 'size' => '105.0%', 'ascent' => '86.4%', 'descent' => '21.9%', 'gap' => '0%' ),
		'cinzel'              => array( 'base' => 'Georgia', 'size' => '112.0%', 'ascent' => '94.0%', 'descent' => '26.0%', 'gap' => '0%' ),
	);

	/**
	 * Generate metric-matched @font-face fallback CSS for the given font families,
	 * skipping any family that already has a Fallback / size-adjust declaration
	 * in the existing HTML/CSS (100% idempotent).
	 *
	 * @param array<int,string> $families    Raw font family names detected on the page.
	 * @param string            $existingHtml Full HTML to check for existing overrides.
	 * @return array{css:string,map:array<string,string>}
	 */
	public static function buildFallbacks( array $families, string $existingHtml ): array {
		$css = '';
		$map = array();

		foreach ( $families as $raw ) {
			$clean = trim( trim( $raw ), "\"' \t\r\n" );
			$key   = strtolower( $clean );
			if ( '' === $key || ! isset( self::METRICS[ $key ] ) || isset( $map[ $key ] ) ) {
				continue;
			}

			$fbName = $clean . ' Fallback';
			// Idempotency: if site already defines "<Family> Fallback" or "<Family>Fallback" with size-adjust, skip!
			if ( false !== stripos( $existingHtml, $fbName )
				|| false !== stripos( $existingHtml, str_replace( ' ', '', $clean ) . 'Fallback' )
				|| false !== stripos( $existingHtml, $clean . ' EC Fallback' )
			) {
				continue;
			}

			$m      = self::METRICS[ $key ];
			$ecName = $clean . ' EC Fallback';
			$css   .= '@font-face{font-family:"' . $ecName . '";src:local("' . $m['base'] . '");'
				. 'size-adjust:' . $m['size'] . ';ascent-override:' . $m['ascent']
				. ';descent-override:' . $m['descent'] . ';line-gap-override:' . $m['gap'] . '}';

			$map[ $key ] = $ecName;
		}

		return array(
			'css' => $css,
			'map' => $map,
		);
	}

	/**
	 * Append generated fallback font family names right after matching primary
	 * families inside `font-family: ...` declarations (idempotent).
	 *
	 * @param string               $css Input CSS.
	 * @param array<string,string> $map Lowercased primary family => generated fallback family.
	 */
	public static function appendFallbackToFontFamily( string $css, array $map ): string {
		if ( empty( $map ) || false === stripos( $css, 'font-family' ) ) {
			return $css;
		}

		$out = preg_replace_callback(
			'/(^|[;{\s]|\*\/)(font-family\s*:\s*)([^;}]+)/i',
			function ( $m ) use ( $map ) {
				$lead   = $m[1];
				$prefix = $m[2];
				$value  = $m[3];

				// Never modify font-family inside @font-face (which only has a single family name).
				if ( false === strpos( $value, ',' ) ) {
					return $m[0];
				}

				$parts   = explode( ',', $value );
				$changed = false;
				$rebuilt = array();

				foreach ( $parts as $idx => $part ) {
					$rebuilt[] = $part;
					$clean     = strtolower( trim( trim( $part ), "\"' \t\r\n" ) );
					if ( isset( $map[ $clean ] ) ) {
						$fb = $map[ $clean ];
						if ( false === stripos( $value, $fb ) ) {
							$rebuilt[] = '"' . $fb . '"';
							$changed   = true;
						}
					}
				}

				return $changed ? ( $lead . $prefix . implode( ',', $rebuilt ) ) : $m[0];
			},
			$css
		);

		return is_string( $out ) ? $out : $css;
	}
}
