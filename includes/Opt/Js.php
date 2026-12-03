<?php
/**
 * Interaction-driven JS optimization engine (zero TBT target).
 *
 * Modes:
 *   off   - untouched
 *   defer - add `defer` to blocking external classic scripts (including
 *           explicit type="text/javascript" / application/javascript)
 *   delay - rewrite scripts IN-PLACE to <script type="text/ec-delay"> (no
 *           <template> or <div> wrappers!) and execute them strictly in DOM
 *           order on first real user interaction or after an optional safe
 *           fallback timeout (default 12000ms; 0 = pure interaction, NO timer).
 *
 * v2.0 Red-Team & /boost fixes:
 *  - Fixed timeout=0 emitting setTimeout(e,0) -> timer emitted ONLY if timeout > 0.
 *  - Excluded external scripts in delay mode degrade to `defer` (unless tagged
 *    data-ec-blocking) instead of reverting to parser-blocking sync scripts.
 *  - Automatic WP inline-data pairing: excluding id="foo-js" automatically keeps
 *    paired inline id="foo-js-extra" / "foo-js-before" / "foo-js-after" un-delayed.
 *  - Exclusion matching covers src, id, AND inline script body, plus explicit
 *    data-ec-keep / data-feathercache-keep / gtag('consent','default').
 *  - Shielded via SafeScanner so scripts inside HTML comments / <noscript> /
 *    <template> / <textarea> are NEVER resurrected or corrupted.
 *  - Runtime (~1.8KB): real-interaction triggers (incl. >15px mousemove guard,
 *    form focusin, and post-scroll 300px IntersectionObserver for captchas),
 *    parallel <link rel="preload" as="script">, strict sequential async=false
 *    in-place execution, full DOMContentLoaded/readystatechange/load/pageshow
 *    replay, and first-click capture/replay for interactive UI controls (never
 *    blocking normal <a href="/page"> navigation).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\Html\SafeScanner;
use FeatherCache\Options;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}

final class Js {

	/** Executable JavaScript MIME types (plus omitted/empty type). */
	const JS_TYPES = array(
		'',
		'text/javascript',
		'application/javascript',
		'text/ecmascript',
		'application/ecmascript',
		'module',
	);

	/** Classic (non-module) JavaScript MIME types eligible for `defer`. */
	const CLASSIC_JS_TYPES = array(
		'',
		'text/javascript',
		'application/javascript',
		'text/ecmascript',
		'application/ecmascript',
	);

	public static function process( string $html, array $sett ): string {
		$mode = (string) ( $sett['js_mode'] ?? 'delay' );
		if ( 'off' === $mode || false === stripos( $html, '<script' ) ) {
			return $html;
		}

		$delayExcludes = array_map( 'strtolower', Options::parseLines( (string) ( $sett['js_delay_exclude'] ?? '' ) ) );
		$timeout       = isset( $sett['js_delay_timeout'] ) ? (int) $sett['js_delay_timeout'] : 12000;

		// Pass 1 (delay mode): ALWAYS discover WP handles of excluded / data-ec-keep external scripts
		// (even when js_delay_exclude is empty!) so paired inline blocks stay un-delayed, AND detect
		// any synchronous *-js-after inline dependents so their owner external script isn't degraded to defer.
		$pairedInlineIds = array();
		$hasAfterOwners  = array();
		if ( 'delay' === $mode ) {
			$pairInfo        = self::findExcludedPairedInlineIds( $html, $delayExcludes );
			$pairedInlineIds = $pairInfo['paired'];
			$hasAfterOwners  = $pairInfo['has_after'];
		}

		$delayed = 0;

		// Pass 2: Safe deterministic <script> rewriting (shields comments, <noscript>, <template>, <textarea>, <pre>, <svg>).
		$html = SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use ( $mode, $delayExcludes, $pairedInlineIds, $hasAfterOwners, &$delayed ) {
				return self::rewriteScript( $openTag, $body, $full, $mode, $delayExcludes, $pairedInlineIds, $hasAfterOwners, $delayed );
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		// Pass 3: Inject compact high-compatibility delay runtime before final </body>.
		if ( 'delay' === $mode && $delayed > 0 ) {
			$runtime = self::buildRuntime( $timeout );
			$pos     = strripos( $html, '</body' );
			if ( false !== $pos ) {
				$html = substr( $html, 0, $pos ) . $runtime . substr( $html, $pos );
			}
		}

		return $html;
	}

	/**
	 * Pre-scan external <script id="HANDLE-js"> tags matching $delayExcludes so
	 * WordPress inline localization blocks stay paired with their owner script,
	 * and record which excluded owners have synchronous *-after inline blocks.
	 *
	 * @param array<int,string> $delayExcludes
	 * @return array{paired:array<string,bool>,has_after:array<string,bool>}
	 */
	private static function findExcludedPairedInlineIds( string $html, array $delayExcludes ): array {
		$paired          = array();
		$afterToOwner    = array();
		$inlineIdsInDoc  = array();
		SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use ( $delayExcludes, &$paired, &$afterToOwner, &$inlineIdsInDoc ) {
				$parsed = SafeScanner::parseOpenTag( $openTag );
				if ( isset( $parsed['attrs']['nomodule'] ) ) {
					return $full;
				}
				$src = isset( $parsed['attrs']['src']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['src']['value'] ) ) : '';
				$id  = isset( $parsed['attrs']['id']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['id']['value'] ) ) : '';
				if ( '' === $id ) {
					return $full;
				}
				if ( '' === $src ) {
					$inlineIdsInDoc[ $id ] = true;
					return $full;
				}
				$isExcluded = isset( $parsed['attrs']['data-ec-keep'] ) || isset( $parsed['attrs']['data-feathercache-keep'] );
				if ( ! $isExcluded ) {
					foreach ( $delayExcludes as $needle ) {
						if ( '' !== $needle && ( false !== strpos( $src, $needle ) || false !== strpos( $id, $needle ) ) ) {
							$isExcluded = true;
							break;
						}
					}
				}
				if ( $isExcluded ) {
					$base = preg_replace( '/-js$/', '', $id );
					if ( is_string( $base ) && '' !== $base ) {
						$paired[ $base . '-js-extra' ]       = true;
						$paired[ $base . '-js-before' ]      = true;
						$paired[ $base . '-js-after' ]       = true;
						$paired[ $id . '-extra' ]            = true;
						$paired[ $id . '-before' ]           = true;
						$paired[ $id . '-after' ]            = true;
						$afterToOwner[ $base . '-js-after' ] = $id;
						$afterToOwner[ $id . '-after' ]      = $id;
					}
				}
				return $full;
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		$hasAfter = array();
		foreach ( $afterToOwner as $afterId => $ownerId ) {
			if ( isset( $inlineIdsInDoc[ $afterId ] ) ) {
				$hasAfter[ $ownerId ] = true;
			}
		}

		return array(
			'paired'    => $paired,
			'has_after' => $hasAfter,
		);
	}

	private static function rewriteScript(
		string $openTag,
		string $body,
		string $full,
		string $mode,
		array $delayExcludes,
		array $pairedInlineIds,
		array $hasAfterOwners,
		int &$delayed
	): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( 'script' !== $parsed['tag'] ) {
			return $full;
		}

		// Skip <script nomodule> completely: modern browsers never execute it or fire onload/onerror
		// (delaying it would permanently deadlock step() in every modern browser).
		if ( isset( $parsed['attrs']['nomodule'] ) ) {
			return $full;
		}

		// Extract normalized MIME type (strip charset/parameters if present).
		$rawType = isset( $parsed['attrs']['type']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['type']['value'] ) ) : '';
		$type    = ( false !== strpos( $rawType, ';' ) ) ? trim( (string) strtok( $rawType, ';' ) ) : $rawType;

		// Never touch non-JS blocks (application/ld+json, speculationrules, importmap, text/template, already text/ec-delay).
		if ( ! in_array( $type, self::JS_TYPES, true ) ) {
			return $full;
		}

		$src = isset( $parsed['attrs']['src']['value'] ) ? trim( (string) $parsed['attrs']['src']['value'] ) : null;
		$id  = isset( $parsed['attrs']['id']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['id']['value'] ) ) : '';

		// Never touch EvolutionCache's own runtime, explicitly kept scripts,
		// or tiny first-paint anti-FOUC / no-transition boot scripts (<=600B).
		$isTinyNoTransBoot = ( null === $src && strlen( $body ) <= 600
			&& ( false !== strpos( $id, 'no-trans' )
				|| ( false !== stripos( $body, 'classList.add' ) && false !== stripos( $body, 'no-trans' ) ) ) );

		$explicitKeep = isset( $parsed['attrs']['data-ec-keep'] )
			|| isset( $parsed['attrs']['data-feathercache-keep'] )
			|| 0 === strpos( $id, 'ec-' )
			|| 'feathercache-delay' === $id
			|| $isTinyNoTransBoot;

		// Defer mode: add `defer` to blocking external classic scripts (respecting data-ec-keep!).
		if ( 'defer' === $mode ) {
			if ( null !== $src && '' !== $src
				&& ! $explicitKeep
				&& in_array( $type, self::CLASSIC_JS_TYPES, true )
				&& ! isset( $parsed['attrs']['async'] )
				&& ! isset( $parsed['attrs']['defer'] )
				&& ! isset( $parsed['attrs']['data-ec-blocking'] )
			) {
				$parsed['attrs']['defer'] = array( 'name' => 'defer', 'value' => null );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			}
			return $full;
		}

		// Delay mode.
		if ( null === $src && '' === trim( $body ) ) {
			return $full; // Empty inline tag.
		}

		$isExcluded = $explicitKeep;

		// Always keep synchronous Google Consent Mode default initialization (prevents GDPR race).
		if ( ! $isExcluded && null === $src && self::isConsentDefaultInline( $body ) ) {
			$isExcluded = true;
		}

		// Keep WP inline localization data blocks paired with excluded external scripts.
		if ( ! $isExcluded && null === $src && '' !== $id && isset( $pairedInlineIds[ $id ] ) ) {
			$isExcluded = true;
		}

		// Match exclusion keywords against src, id, AND inline script body.
		if ( ! $isExcluded && ! empty( $delayExcludes ) ) {
			$haystack = '';
			if ( null !== $src ) {
				$haystack .= strtolower( $src ) . ' ';
			}
			if ( '' !== $id ) {
				$haystack .= $id . ' ';
			}
			$bodyLower = ( null === $src ) ? strtolower( $body ) : '';

			foreach ( $delayExcludes as $needle ) {
				if ( '' === $needle ) {
					continue;
				}
				if ( '' !== $haystack && false !== strpos( $haystack, $needle ) ) {
					$isExcluded = true;
					break;
				}
				if ( '' !== $bodyLower && false !== strpos( $bodyLower, $needle ) ) {
					$isExcluded = true;
					break;
				}
			}
		}

		// Excluded scripts: external classic scripts degrade cleanly to `defer`
		// UNLESS explicitly kept, marked data-ec-blocking, or followed by a synchronous *-js-after inline block.
		if ( $isExcluded ) {
			if ( null !== $src && '' !== $src
				&& ! $explicitKeep
				&& ! isset( $hasAfterOwners[ $id ] )
				&& in_array( $type, self::CLASSIC_JS_TYPES, true )
				&& ! isset( $parsed['attrs']['async'] )
				&& ! isset( $parsed['attrs']['defer'] )
				&& ! isset( $parsed['attrs']['data-ec-blocking'] )
			) {
				$parsed['attrs']['defer'] = array( 'name' => 'defer', 'value' => null );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			}
			return $full;
		}

		// Rewrite IN-PLACE to <script type="text/ec-delay" ...> (ZERO <template>, ZERO <div>!).
		if ( 'module' === $type ) {
			$parsed['attrs']['data-ec-type'] = array( 'name' => 'data-ec-type', 'value' => 'module' );
		}
		$parsed['attrs']['type'] = array( 'name' => 'type', 'value' => 'text/ec-delay' );

		if ( null !== $src && '' !== $src ) {
			$parsed['attrs']['data-ec-src'] = array( 'name' => 'data-ec-src', 'value' => $src );
			unset( $parsed['attrs']['src'] );
		}

		$delayed++;
		return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
	}

	private static function isConsentDefaultInline( string $body ): bool {
		return (bool) preg_match( '/gtag\s*\(\s*["\']consent["\']\s*,\s*["\']default["\']/i', $body );
	}

	/**
	 * Build the compact (~1.8KB) zero-eval delay scheduler runtime.
	 * Emits setTimeout ONLY when $timeout > 0 (fixes v1.3.3 setTimeout(e,0) bug!).
	 */
	private static function buildRuntime( int $timeout ): string {
		// Only schedule fallback timeout when strictly > 0 (default 12000ms; 0 = pure interaction).
		$timerJs = ( $timeout > 0 ) ? ( 'var tm=setTimeout(go,' . $timeout . ');' ) : 'var tm=0;';

		return '<script id="ec-delay-rt" data-ec-keep>!function(){'
			. '"use strict";'
			. 'var d=document,w=window,run=0,done=0,rep=0,pc=null,mx=null,my=null,dcl=[],ld=[];'
			// Real-interaction click capture & replay (interactive UI only; never blocks normal <a href="/page">, native <summary>, <button type="submit">, or .ec-facade).
			. 'function ic(t){if(!t||!t.closest)return null;'
			. 'if(t.closest(".ec-facade"))return null;'
			. 'var e=t.closest("button,[role=button],.menu-toggle,.faq-trigger,.trp-ls-shortcode-current-language,.trp-ls-shortcode-disabled-language,a[href=\'#\'],a[href=\'\'],a[href^=\'javascript:\']");'
			. 'if(!e)return null;'
			. 'if(e.tagName==="BUTTON"){var bt=(e.getAttribute("type")||"").toLowerCase();if(bt==="submit"||(!bt&&e.form))return null}'
			. 'if(e.tagName==="A"){var h=(e.getAttribute("href")||"").trim();if(h&&h!=="#"&&h.indexOf("javascript:")!==0)return null}'
			. 'return e}'
			. 'function onC(ev){if(done||rep)return;var e=ic(ev.target);if(!e)return;ev.preventDefault();ev.stopImmediatePropagation();pc={e:e,t:Date.now()};go()}'
			. 'd.addEventListener("click",onC,!0);'
			// Trigger loader: parallel preload (modulepreload + crossorigin aware) + sequential async=false execution + non-blocking async + per-script timeout guard.
			. 'function go(){if(run)return;run=1;if(tm)clearTimeout(tm);'
			. 'd.removeEventListener("focusin",onF,!0);w.removeEventListener("mousemove",onM);'
			. 'for(var i=0;i<ev.length;i++)w.removeEventListener(ev[i],go);'
			. 'if(io)io.disconnect();'
			. 'var q=[].slice.call(d.querySelectorAll(\'script[type="text/ec-delay"]\'));'
			. 'if(!q.length){fin();return}'
			// Parallel network preload for all delayed external scripts (modulepreload for ES modules, preserving crossorigin).
			. 'for(var p=0;p<q.length;p++){var qn=q[p],u=qn.getAttribute("data-ec-src");if(u){var l=d.createElement("link");if(qn.getAttribute("data-ec-type")==="module"){l.rel="modulepreload"}else{l.rel="preload";l.as="script"}var co=qn.getAttribute("crossorigin");if(co!==null)l.setAttribute("crossorigin",co);l.href=u;d.head.appendChild(l)}}'
			// Temporarily intercept DOMContentLoaded / load registrations while delayed scripts execute.
			. 'var dAdd=d.addEventListener,wAdd=w.addEventListener;'
			. 'd.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"&&typeof fn==="function"){dcl.push(fn);return}return dAdd.call(d,t,fn,o)};'
			. 'w.addEventListener=function(t,fn,o){if(t==="load"&&typeof fn==="function"){ld.push(fn);return}return wAdd.call(w,t,fn,o)};'
			. 'var idx=0;'
			. 'function step(){if(idx>=q.length){d.addEventListener=dAdd;w.addEventListener=wAdd;fin();return}'
			. 'var o=q[idx++],s=d.createElement("script"),as=o.attributes,isA=o.hasAttribute("async");'
			. 'for(var k=0;k<as.length;k++){var n=as[k].name;if(n!=="type"&&n!=="data-ec-src"&&n!=="data-ec-type")s.setAttribute(n,as[k].value)}'
			. 'var ot=o.getAttribute("data-ec-type");if(ot)s.type=ot;'
			. 'var src=o.getAttribute("data-ec-src");'
			. 'if(src&&isA){s.async=!0;s.src=src;o.replaceWith(s);step()}'
			. 'else if(src){s.async=!1;var adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);step()};st=setTimeout(nx,8000);s.onload=s.onerror=nx;s.src=src;o.replaceWith(s)}'
			. 'else{s.async=!1;s.text=o.textContent||"";o.replaceWith(s);step()}}'
			. 'step()}'
			// Replay captured lifecycle events + pending first click (10s Slow-4G-safe window).
			. 'function fin(){done=1;d.removeEventListener("click",onC,!0);'
			. 'var i,e1=new Event("DOMContentLoaded",{bubbles:!0});'
			. 'for(i=0;i<dcl.length;i++)try{dcl[i].call(d,e1)}catch(_){}'
			. 'try{d.dispatchEvent(e1);d.dispatchEvent(new Event("readystatechange"))}catch(_){}'
			. 'var e2=new Event("load");'
			. 'for(i=0;i<ld.length;i++)try{ld[i].call(w,e2)}catch(_){}'
			. 'try{w.dispatchEvent(e2);w.dispatchEvent(new Event("pageshow"))}catch(_){}'
			. 'if(pc){var el=pc.e,age=Date.now()-pc.t;pc=null;if(age<10000&&el.isConnected){rep=1;try{el.click()}catch(_){}rep=0}}}'
			// Real-interaction triggers + >15px mousemove guard + form focusin + post-scroll 300px IO for captchas.
			. 'var ev=["pointerdown","keydown","touchstart","wheel"];'
			. 'for(var j=0;j<ev.length;j++)w.addEventListener(ev[j],go,{once:!0,passive:!0});'
			. 'function onM(e){if(mx===null){mx=e.clientX;my=e.clientY;return}if(Math.abs(e.clientX-mx)+Math.abs(e.clientY-my)>15)go()}'
			. 'w.addEventListener("mousemove",onM,{passive:!0});'
			. 'function onF(e){if(e.target&&e.target.closest&&e.target.closest("form,input,textarea,select"))go()}'
			. 'd.addEventListener("focusin",onF,!0);'
			. 'var io=null;'
			. 'if("IntersectionObserver" in w){var fs=d.querySelectorAll("form,.cf-turnstile,.g-recaptcha");'
			. 'if(fs.length){io=new IntersectionObserver(function(es){if(w.scrollY<=40)return;for(var k=0;k<es.length;k++)if(es[k].isIntersecting){go();break}},{rootMargin:"300px"});'
			. 'for(var m=0;m<fs.length;m++)io.observe(fs[m])}}'
			. $timerJs
			. '}();</script>';
	}
}
