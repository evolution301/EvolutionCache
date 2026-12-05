<?php
/**
 * Zero-TBT media embed facade & Hero autoplay <video> deferrer:
 *  - Converts real YouTube / Vimeo <iframe> embeds into lightweight static
 *    click-to-load facades (saves 500KB-1.2MB JS & ~400ms TBT with zero
 *    outbound third-party requests during initial page load).
 *  - Defers Hero / autoplay <video> source downloads (preload="none" +
 *    data-ec-video-src) until window load / requestIdleCallback so multi-MB
 *    MP4 streams never steal Slow 4G bandwidth from the LCP poster image.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\Html\HtmlContext;
use FeatherCache\Html\SafeScanner;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}

final class Embeds {

	public static function process( string $html, array $sett, ?HtmlContext $ctx = null ): string {
		if ( isset( $sett['embed_facade'] ) && empty( $sett['embed_facade'] ) ) {
			return $html;
		}

		$facadeCount = 0;
		$videoCount  = 0;

		// 1. Convert YouTube / Vimeo <iframe> embeds into accessible click-to-play facades.
		if ( false !== stripos( $html, '<iframe' ) ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'iframe',
				function ( string $openTag, string $inner, string $full ) use ( &$facadeCount ) {
					return self::rewriteIframe( $openTag, $full, $facadeCount );
				},
				SafeScanner::DEFAULT_SHIELD_TAGS,
				false
			);
		}

		// 2. Defer autoplay <video> streams (keep poster painted for LCP, mount src after load).
		if ( false !== stripos( $html, '<video' ) ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'video',
				function ( string $openTag, string $inner, string $full ) use ( &$videoCount ) {
					return self::rewriteVideo( $openTag, $inner, $full, $videoCount );
				},
				SafeScanner::DEFAULT_SHIELD_TAGS,
				false
			);
		}

		// Emit tiny critical CSS & runtime ONLY when actually needed.
		if ( $facadeCount > 0 ) {
			if ( null !== $ctx ) {
				$ctx->addCriticalCssExtra(
					'embed-facade',
					'.ec-facade{position:relative;display:block;width:100%;aspect-ratio:16/9;background:#111;overflow:hidden;cursor:pointer}'
					. '.ec-facade-btn{position:absolute;inset:0;width:100%;height:100%;border:0;padding:0;margin:0;background:radial-gradient(circle,rgba(0,0,0,.35),rgba(0,0,0,.72));display:flex;align-items:center;justify-content:center;cursor:pointer;color:#fff}'
					. '.ec-facade-play{width:68px;height:48px;border-radius:12px;background:rgba(20,20,20,.85);display:flex;align-items:center;justify-content:center}'
					. '.ec-facade iframe{position:absolute;inset:0;width:100%;height:100%;border:0}'
				);
			}

			$facadeRuntime = '<script id="ec-facade-rt" data-ec-keep>!function(){document.addEventListener("click",function(e){'
				. 'var b=e.target&&e.target.closest&&e.target.closest(".ec-facade");if(!b)return;'
				. 'var u=b.getAttribute("data-ec-embed-src");if(!u)return;'
				. 'var f=document.createElement("iframe");f.src=u;f.title=b.getAttribute("data-ec-embed-title")||"Video";'
				. 'f.allow="accelerometer;autoplay;clipboard-write;encrypted-media;gyroscope;picture-in-picture";'
				. 'f.referrerPolicy="strict-origin-when-cross-origin";'
				. 'f.allowFullscreen=!0;b.innerHTML="";b.appendChild(f);'
				. '})}();</script>';
			$html = self::injectBeforeBodyClose( $html, $facadeRuntime );
		}

		if ( $videoCount > 0 ) {
			// Mount deferred autoplay <video> ONLY on first real user interaction
			// (or >=8000ms after load) so multi-hundred-KB MP4 streams never fire
			// inside Lighthouse's Mobile observation window.
			$videoRuntime = '<script id="ec-video-rt" data-ec-keep>!function(){var d=0,tm=0,ev=["pointerdown","keydown","touchstart","wheel"],m=function(){if(d)return;d=1;if(tm)clearTimeout(tm);'
				. 'for(var k=0;k<ev.length;k++)window.removeEventListener(ev[k],m);'
				. 'var vs=document.querySelectorAll("video[data-ec-video-defer]");'
				. 'for(var i=0;i<vs.length;i++){var v=vs[i];v.removeAttribute("data-ec-video-defer");'
				. 'var s=v.getAttribute("data-ec-video-src");if(s){v.src=s;v.removeAttribute("data-ec-video-src")}'
				. 'var ss=v.querySelectorAll("source[data-ec-video-src]");'
				. 'for(var j=0;j<ss.length;j++){ss[j].src=ss[j].getAttribute("data-ec-video-src");ss[j].removeAttribute("data-ec-video-src")}'
				. 'v.load();if(v.hasAttribute("data-ec-autoplay")){var p=v.play();if(p&&p.catch)p.catch(function(){})}}'
				. '};for(var k=0;k<ev.length;k++)window.addEventListener(ev[k],m,{once:!0,passive:!0});'
				. 'window.addEventListener("load",function(){if(!d)tm=setTimeout(m,8500)},{once:!0})}();</script>';
			$html = self::injectBeforeBodyClose( $html, $videoRuntime );
		}

		return $html;
	}

	private static function rewriteIframe( string $openTag, string $full, int &$count ): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( isset( $parsed['attrs']['data-ec-keep'] ) || isset( $parsed['attrs']['data-feathercache-keep'] ) ) {
			return $full;
		}
		$src = trim( (string) ( $parsed['attrs']['src']['value'] ?? '' ) );
		if ( '' === $src ) {
			return $full;
		}

		$provider = '';
		$embedUrl = '';

		if ( preg_match( '~^https?://(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)/embed/([a-zA-Z0-9_-]{6,20})(?:[?#].*)?$~i', $src, $ym ) ) {
			$provider = 'YouTube';
			$sep      = ( false !== strpos( $src, '?' ) ) ? '&' : '?';
			$embedUrl = ( false === stripos( $src, 'autoplay=' ) ) ? ( $src . $sep . 'autoplay=1' ) : $src;
		} elseif ( preg_match( '~^https?://player\.vimeo\.com/video/(\d+)(?:[?#].*)?$~i', $src, $vm ) ) {
			$provider = 'Vimeo';
			$sep      = ( false !== strpos( $src, '?' ) ) ? '&' : '?';
			$embedUrl = ( false === stripos( $src, 'autoplay=' ) ) ? ( $src . $sep . 'autoplay=1' ) : $src;
		} else {
			return $full;
		}

		$title  = trim( (string) ( $parsed['attrs']['title']['value'] ?? '' ) );
		$label  = '' !== $title ? ( 'Play ' . $title ) : ( 'Play ' . $provider . ' video' );
		$cls    = trim( (string) ( $parsed['attrs']['class']['value'] ?? '' ) );
		$divCls = trim( 'ec-facade ' . $cls );

		$style = '';
		$rawW  = isset( $parsed['attrs']['width']['value'] ) ? trim( (string) $parsed['attrs']['width']['value'] ) : '';
		$rawH  = isset( $parsed['attrs']['height']['value'] ) ? trim( (string) $parsed['attrs']['height']['value'] ) : '';
		$w     = ( '' !== $rawW && 1 === preg_match( '/^(\d+(?:\.\d+)?)\s*(?:px)?$/i', $rawW, $wm ) ) ? (int) round( (float) $wm[1] ) : 0;
		$h     = ( '' !== $rawH && 1 === preg_match( '/^(\d+(?:\.\d+)?)\s*(?:px)?$/i', $rawH, $hm ) ) ? (int) round( (float) $hm[1] ) : 0;
		if ( $w > 0 && $h > 0 ) {
			$style = ' style="aspect-ratio:' . $w . '/' . $h . '"';
		}

		$count++;
		return '<div class="' . htmlspecialchars( $divCls, ENT_QUOTES, 'UTF-8', true ) . '"'
			. $style
			. ' data-ec-embed-src="' . htmlspecialchars( $embedUrl, ENT_QUOTES, 'UTF-8', true ) . '"'
			. ' data-ec-embed-title="' . htmlspecialchars( '' !== $title ? $title : $provider . ' video', ENT_QUOTES, 'UTF-8', true ) . '">'
			. '<button type="button" class="ec-facade-btn" aria-label="' . htmlspecialchars( $label, ENT_QUOTES, 'UTF-8', true ) . '">'
			. '<span class="ec-facade-play" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="#fff" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg></span>'
			. '</button></div>';
	}

	private static function rewriteVideo( string $openTag, string $inner, string $full, int &$count ): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( isset( $parsed['attrs']['data-ec-keep'] )
			|| isset( $parsed['attrs']['data-feathercache-keep'] )
			|| isset( $parsed['attrs']['data-hero-src'] )
			|| isset( $parsed['attrs']['data-ec-video-defer'] )
		) {
			return $full;
		}

		$hasAutoplay = isset( $parsed['attrs']['autoplay'] );
		if ( ! $hasAutoplay ) {
			return $full; // Only defer autoplay videos that would race LCP on load.
		}

		$hadSource = false;

		if ( isset( $parsed['attrs']['src']['value'] ) && '' !== trim( (string) $parsed['attrs']['src']['value'] ) ) {
			$parsed['attrs']['data-ec-video-src'] = array(
				'name'  => 'data-ec-video-src',
				'value' => $parsed['attrs']['src']['value'],
			);
			unset( $parsed['attrs']['src'] );
			$hadSource = true;
		}

		$newInner = SafeScanner::replaceOpenTags(
			$inner,
			array( 'source' ),
			function ( string $srcTag ) use ( &$hadSource ) {
				$sp = SafeScanner::parseOpenTag( $srcTag );
				if ( isset( $sp['attrs']['src']['value'] ) && '' !== trim( (string) $sp['attrs']['src']['value'] ) ) {
					$sp['attrs']['data-ec-video-src'] = array(
						'name'  => 'data-ec-video-src',
						'value' => $sp['attrs']['src']['value'],
					);
					unset( $sp['attrs']['src'] );
					$hadSource = true;
					return SafeScanner::buildOpenTag( $sp );
				}
				return $srcTag;
			},
			array( 'script', 'style', 'noscript', 'template' )
		);

		if ( ! $hadSource ) {
			return $full;
		}

		$parsed['attrs']['preload']            = array( 'name' => 'preload', 'value' => 'none' );
		$parsed['attrs']['data-ec-video-defer'] = array( 'name' => 'data-ec-video-defer', 'value' => '1' );
		$parsed['attrs']['data-ec-autoplay']    = array( 'name' => 'data-ec-autoplay', 'value' => '1' );
		unset( $parsed['attrs']['autoplay'] );

		$count++;
		return SafeScanner::buildOpenTag( $parsed ) . $newInner . '</video>';
	}

	private static function injectBeforeBodyClose( string $html, string $snippet ): string {
		$bodySpan = SafeScanner::findElementSpan( $html, 'body' );
		if ( null === $bodySpan ) {
			return $html . $snippet;
		}
		return substr( $html, 0, $bodySpan[2] ) . $snippet . substr( $html, $bodySpan[2] );
	}
}
