<?php
/**
 * EvolutionCache executable static invariant linter (zero external dependencies).
 *
 * Replaces unstructured prose rules from AGENTS.md / SECURITY.md with AST/token-level
 * checks run locally and in GitHub Actions (CI + Release).
 *
 * Usage:
 *   php tests/lint-invariants.php
 *
 * @package FeatherCache
 */

// phpcs:ignoreFile

$root   = dirname( __DIR__ );
$pass   = 0;
$fail   = 0;
$errors = array();

$assertRule = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail, &$errors ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS  {$label}\n";
	} else {
		++$fail;
		$msg = "FAIL  {$label}" . ( '' !== $detail ? " — {$detail}" : '' );
		echo "{$msg}\n";
		$errors[] = $msg;
	}
};

/**
 * Collect production PHP files (excludes tests/, .git/, vendor/).
 *
 * @return string[] Relative POSIX paths.
 */
$prodPhpFiles = array();
$it           = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
);
foreach ( $it as $f ) {
	if ( ! $f->isFile() ) {
		continue;
	}
	$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $root ) + 1 ) );
	if ( 0 === strpos( $rel, '.git/' ) || 0 === strpos( $rel, 'tests/' ) ) {
		continue;
	}
	if ( '.php' === strtolower( substr( $rel, -4 ) ) ) {
		$prodPhpFiles[] = $rel;
	}
}
sort( $prodPhpFiles );

/**
 * Extract all non-comment, non-string function-call identifiers and variable names via PHP tokenizer.
 *
 * @return array{calls:array<int,array{name:string,line:int}>,vars:array<int,array{name:string,line:int}>,includes:array<int,array{name:string,line:int}>,methods:array<int,array{name:string,line:int}>}
 */
$scanTokens = static function ( string $code ): array {
	$tokens   = token_get_all( $code );
	$count    = count( $tokens );
	$calls    = array();
	$vars     = array();
	$includes = array();
	$methods  = array();

	$prevSig = static function ( int $idx ) use ( $tokens ) {
		for ( $j = $idx - 1; $j >= 0; $j-- ) {
			$t = $tokens[ $j ];
			if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $t;
		}
		return null;
	};

	$nextSig = static function ( int $idx ) use ( $tokens, $count ) {
		for ( $j = $idx + 1; $j < $count; $j++ ) {
			$t = $tokens[ $j ];
			if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $t;
		}
		return null;
	};

	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( ! is_array( $t ) ) {
			continue;
		}
		$id   = $t[0];
		$text = $t[1];
		$line = (int) $t[2];

		if ( T_VARIABLE === $id ) {
			$vars[] = array( 'name' => $text, 'line' => $line );
		} elseif ( T_EVAL === $id ) {
			$calls[] = array( 'name' => 'eval', 'line' => $line );
		} elseif ( in_array( $id, array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
			$includes[] = array( 'name' => strtolower( $text ), 'line' => $line );
		} elseif ( T_STRING === $id ) {
			$next = $nextSig( $i );
			$prev = $prevSig( $i );
			if ( '(' === $next ) {
				$prevId = is_array( $prev ) ? $prev[0] : $prev;
				if ( T_FUNCTION === $prevId || T_NEW === $prevId ) {
					continue;
				}
				if ( T_OBJECT_OPERATOR === $prevId || T_DOUBLE_COLON === $prevId ) {
					$methods[] = array( 'name' => strtolower( $text ), 'line' => $line );
				} else {
					$calls[] = array( 'name' => strtolower( $text ), 'line' => $line );
				}
			}
		}
	}

	return array(
		'calls'    => $calls,
		'vars'     => $vars,
		'includes' => $includes,
		'methods'  => $methods,
	);
};

/* ------------------------------------------------------------------ */
/* 1. Zero UTF-8 BOM across all repo PHP / JS / CSS files             */
/* ------------------------------------------------------------------ */
$bomHits = array();
foreach ( $it as $f ) {
	if ( ! $f->isFile() ) {
		continue;
	}
	$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $root ) + 1 ) );
	if ( 0 === strpos( $rel, '.git/' ) || 0 === strpos( $rel, 'tests/tmp/' ) ) {
		continue;
	}
	$ext = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
	if ( ! in_array( $ext, array( 'php', 'js', 'css' ), true ) ) {
		continue;
	}
	$raw = (string) file_get_contents( $f->getPathname() );
	if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
		$bomHits[] = $rel;
	}
}
$assertRule( 'hygiene: zero UTF-8 BOM in PHP/JS/CSS files', empty( $bomHits ), implode( ', ', $bomHits ) );

/* ------------------------------------------------------------------ */
/* 2. Zero forbidden dangerous primitives (eval / unserialize / exec) */
/* ------------------------------------------------------------------ */
$forbiddenCalls = array_flip(
	array(
		'eval',
		'unserialize',
		'exec',
		'shell_exec',
		'system',
		'passthru',
		'popen',
		'proc_open',
		'pcntl_exec',
		'create_function',
		'assert',
	)
);
$dangerHits = array();
$sqlHits    = array();
$netHits    = array();

$netCalls   = array_flip(
	array(
		'wp_remote_get',
		'wp_remote_post',
		'wp_remote_request',
		'wp_remote_head',
		'curl_init',
		'curl_exec',
		'curl_multi_init',
		'fsockopen',
		'pfsockopen',
		'stream_socket_client',
	)
);
$netAllowed = array_flip(
	array(
		'advanced-cache.php',
		'includes/Warmer.php',
		'includes/Opt/ImageQueue.php',
		'includes/Updater.php',
	)
);
$sqlMethods = array_flip( array( 'get_results', 'get_row', 'get_col', 'get_var', 'prepare' ) );

foreach ( $prodPhpFiles as $rel ) {
	$src  = (string) file_get_contents( $root . '/' . $rel );
	$scan = $scanTokens( $src );

	foreach ( $scan['calls'] as $c ) {
		if ( isset( $forbiddenCalls[ $c['name'] ] ) ) {
			$dangerHits[] = "{$rel}:{$c['line']} {$c['name']}()";
		}
		if ( isset( $netCalls[ $c['name'] ] ) && ! isset( $netAllowed[ $rel ] ) ) {
			$netHits[] = "{$rel}:{$c['line']} {$c['name']}()";
		}
	}
	foreach ( $scan['vars'] as $v ) {
		if ( '$wpdb' === $v['name'] ) {
			$sqlHits[] = "{$rel}:{$v['line']} \$wpdb";
		}
	}
	foreach ( $scan['methods'] as $m ) {
		if ( isset( $sqlMethods[ $m['name'] ] ) ) {
			$sqlHits[] = "{$rel}:{$m['line']} ->{$m['name']}()";
		}
	}
}
$assertRule( 'security: zero eval/unserialize/process-exec in production PHP', empty( $dangerHits ), implode( ', ', $dangerHits ) );
$assertRule( 'architecture: zero SQL / $wpdb calls in production PHP', empty( $sqlHits ), implode( ', ', $sqlHits ) );
$assertRule( 'privacy: outbound HTTP/socket calls strictly restricted to audited allowlist', empty( $netHits ), implode( ', ', $netHits ) );

/* ------------------------------------------------------------------ */
/* 3. Updater.php strictly admin/Cron/CLI + GitHub HTTPS allowlist    */
/* ------------------------------------------------------------------ */
$updaterSrc = (string) file_get_contents( $root . '/includes/Updater.php' );
$assertRule(
	'privacy: Updater::boot() gates out frontend requests and enforces GitHub ALLOWED_HOSTS',
	false !== strpos( $updaterSrc, 'is_admin()' )
	&& false !== strpos( $updaterSrc, 'DOING_CRON' )
	&& false !== strpos( $updaterSrc, 'WP_CLI' )
	&& false !== strpos( $updaterSrc, 'ALLOWED_HOSTS' )
	&& false !== strpos( $updaterSrc, "'github.com'" )
);

/* ------------------------------------------------------------------ */
/* 4. Pure-PHP drop-in boundary (zero WP funcs; single-file drop-in)  */
/* ------------------------------------------------------------------ */
$wpFnRe = '/^(?:wp_|get_option|update_option|delete_option|get_site_option|update_site_option|get_transient|set_transient|delete_transient|add_action|add_filter|remove_action|do_action|apply_filters|home_url|site_url|content_url|admin_url|rest_url|plugins_url|plugin_basename|is_ssl|is_admin|is_admin_bar_showing|absint|esc_html|esc_html__|esc_attr|esc_url|esc_url_raw|esc_textarea|sanitize_key|sanitize_textarea_field|current_user_can|check_admin_referer|checked|disabled|register_rest_route|rest_ensure_response|size_format|date_i18n|number_format_i18n|add_query_arg)$/';
$pureWpHits = array();
foreach ( array( 'advanced-cache.php', 'includes/KeyNormalizer.php' ) as $pureRel ) {
	$scan = $scanTokens( (string) file_get_contents( $root . '/' . $pureRel ) );
	foreach ( $scan['calls'] as $c ) {
		if ( 1 === preg_match( $wpFnRe, $c['name'] ) ) {
			$pureWpHits[] = "{$pureRel}:{$c['line']} {$c['name']}()";
		}
	}
	if ( 'advanced-cache.php' === $pureRel && ! empty( $scan['includes'] ) ) {
		foreach ( $scan['includes'] as $inc ) {
			$pureWpHits[] = "{$pureRel}:{$inc['line']} {$inc['name']}";
		}
	}
}
$assertRule( 'dropin: advanced-cache.php (single-file) & KeyNormalizer.php call zero WP functions', empty( $pureWpHits ), implode( ', ', $pureWpHits ) );

/* ------------------------------------------------------------------ */
/* 5. REST API authz + api_key immutability                           */
/* ------------------------------------------------------------------ */
$restSrc = (string) file_get_contents( $root . '/includes/Rest.php' );
$restAuthBad = array();
if ( preg_match_all( '/register_rest_route\s*\((.*?)\);\s*/s', $restSrc, $rm ) ) {
	foreach ( $rm[1] as $idx => $block ) {
		if ( false !== stripos( $block, '__return_true' ) ) {
			$restAuthBad[] = "route#{$idx} uses __return_true";
		}
		$cbCount   = preg_match_all( "/'callback'\s*=>/", $block );
		$permCount = preg_match_all( "/'permission_callback'\s*=>/", $block );
		if ( $cbCount < 1 || $permCount < $cbCount ) {
			$restAuthBad[] = "route#{$idx} missing permission_callback ({$permCount}/{$cbCount})";
		}
	}
} else {
	$restAuthBad[] = 'no register_rest_route calls found';
}
$assertRule( 'security: every REST route declares non-public permission_callback', empty( $restAuthBad ), implode( ', ', $restAuthBad ) );

$optSrc = (string) file_get_contents( $root . '/includes/Options.php' );
$assertRule(
	'security: Options::patch() and Rest::updateSettings() block api_key mutation',
	false !== strpos( $optSrc, "unset( \$partial['api_key'] )" )
	&& false !== strpos( $restSrc, "unset( \$validDefaults['api_key'] )" )
);

/* ------------------------------------------------------------------ */
/* 6. Every admin_post_* handler verifies manage_options + nonce      */
/* ------------------------------------------------------------------ */
$adminSrc      = (string) file_get_contents( $root . '/includes/Admin.php' );
$adminAuthBad  = array();
if ( preg_match_all( "/add_action\(\s*'admin_post_([^']+)'\s*,\s*array\(\s*__CLASS__\s*,\s*'([^']+)'\s*\)/", $adminSrc, $am, PREG_SET_ORDER ) ) {
	foreach ( $am as $m ) {
		$hook   = $m[1];
		$method = $m[2];
		if ( preg_match( '/public static function ' . preg_quote( $method, '/' ) . '\s*\([^)]*\)[^{]*\{(.*?)(?=\n\t(?:public|private|protected)\s+static\s+function|\Z)/s', $adminSrc, $bm ) ) {
			$body = $bm[1];
			if ( false === strpos( $body, "current_user_can( 'manage_options' )" ) ) {
				$adminAuthBad[] = "{$method} (admin_post_{$hook}) missing manage_options check";
			}
			if ( false === strpos( $body, 'check_admin_referer(' ) ) {
				$adminAuthBad[] = "{$method} (admin_post_{$hook}) missing check_admin_referer()";
			}
		} else {
			$adminAuthBad[] = "{$method} definition not found";
		}
	}
} else {
	$adminAuthBad[] = 'no admin_post_* handlers found';
}
$assertRule( 'security: every admin_post_* handler enforces manage_options + check_admin_referer', empty( $adminAuthBad ), implode( ', ', $adminAuthBad ) );

/* ------------------------------------------------------------------ */
/* 7. Uninstall cleans every *_OPT option declared in Options.php     */
/* ------------------------------------------------------------------ */
$uninstallSrc = (string) file_get_contents( $root . '/uninstall.php' );
$missingUninst = array();
if ( preg_match_all( "/const\s+[A-Z0-9_]*OPT\s*=\s*'([^']+)'/", $optSrc, $om ) ) {
	foreach ( $om[1] as $optName ) {
		if ( false === strpos( $uninstallSrc, "delete_option( '{$optName}' )" ) ) {
			$missingUninst[] = $optName;
		}
	}
}
$assertRule( 'hygiene: uninstall.php deletes every *_OPT option declared in Options.php', empty( $missingUninst ), implode( ', ', $missingUninst ) );

/* ------------------------------------------------------------------ */
/* 8. Fail-open boundary in HtmlPipeline & SHA-256/basename in Store  */
/* ------------------------------------------------------------------ */
$pipeSrc  = (string) file_get_contents( $root . '/includes/HtmlPipeline.php' );
$storeSrc = (string) file_get_contents( $root . '/includes/CacheStore.php' );
$assertRule(
	'reliability: HtmlPipeline::process() catches \\Throwable and fails open',
	1 === preg_match( '/function process\s*\([^)]*\)[^{]*\{\s*try\s*\{.*catch\s*\(\s*\\\\?Throwable/s', $pipeSrc )
);
$assertRule(
	'security: CacheStore uses SHA-256 paths and strict basename validation for assets',
	false !== strpos( $storeSrc, "hash( 'sha256'" )
	&& false !== strpos( $storeSrc, 'basename(' )
);

/* ------------------------------------------------------------------ */
/* 9. Admin UI CSP safety (zero inline on* handlers) & CSS scoping    */
/* ------------------------------------------------------------------ */
$adminInlineJs = array();
if ( preg_match_all( '/\bon(?:click|change|submit|input|load|error|keydown|keyup)\s*=/i', $adminSrc, $im ) ) {
	$adminInlineJs = $im[0];
}
$adminCssSrc = (string) file_get_contents( $root . '/includes/Assets/admin.css' );
$assertRule( 'security: Admin.php has zero inline JS event handlers (CSP-safe)', empty( $adminInlineJs ), implode( ', ', $adminInlineJs ) );
$assertRule( 'ui: admin.css scopes CSS custom properties to .ec-wrap (zero :root leaks)', false === strpos( $adminCssSrc, ':root' ) );
$assertRule(
	'ui: VI 2.0 anti-slop & MWG tabs invariants (zero green flood/purple gradient, focusgroup + hidden=until-found)',
	false === stripos( $adminCssSrc, '#00a32a' )
	&& false === stripos( $adminCssSrc, '#eaf7ef' )
	&& false === stripos( $adminCssSrc, '#6366f1' )
	&& false === stripos( $adminCssSrc, '#a855f7' )
	&& false !== strpos( $adminSrc, 'focusgroup="tablist nomemory"' )
	&& false !== strpos( $adminSrc, 'hidden="until-found"' )
	&& 0 === preg_match( '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $adminSrc )
);

/* ------------------------------------------------------------------ */
/* 10. Version parity across feathercache.php, readme.txt, CHANGELOG  */
/* ------------------------------------------------------------------ */
$mainSrc      = (string) file_get_contents( $root . '/feathercache.php' );
$readmeTxtSrc = (string) file_get_contents( $root . '/readme.txt' );
$changelogSrc = (string) file_get_contents( $root . '/CHANGELOG.md' );

preg_match( "/^\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)/m", $mainSrc, $mHdr );
preg_match( "/define\(\s*'FEATHERCACHE_VERSION',\s*'([^']+)'\s*\)/", $mainSrc, $mConst );
preg_match( "/^Stable tag:\s*([0-9]+\.[0-9]+\.[0-9]+)/m", $readmeTxtSrc, $mStable );
preg_match( "/^=\s*([0-9]+\.[0-9]+\.[0-9]+)\s*=/m", $readmeTxtSrc, $mRdChg );
preg_match( "/^##\s*\[([0-9]+\.[0-9]+\.[0-9]+)\]/m", $changelogSrc, $mClTop );

$vHdr    = $mHdr[1] ?? '';
$vConst  = $mConst[1] ?? '';
$vStable = $mStable[1] ?? '';
$vRdChg  = $mRdChg[1] ?? '';
$vClTop  = $mClTop[1] ?? '';

$assertRule(
	"release: version parity ({$vConst}) across feathercache.php, readme.txt, and CHANGELOG.md",
	'' !== $vConst && $vHdr === $vConst && $vStable === $vConst && $vRdChg === $vConst && $vClTop === $vConst,
	"header={$vHdr}, const={$vConst}, stable={$vStable}, readme_chg={$vRdChg}, changelog={$vClTop}"
);

/* ------------------------------------------------------------------ */
/* 11. CI & Release workflows reference only existing files           */
/* ------------------------------------------------------------------ */
$wfBad = array();
foreach ( array( '.github/workflows/ci.yml', '.github/workflows/release.yml' ) as $wf ) {
	$wfSrc = (string) file_get_contents( $root . '/' . $wf );
	if ( false === strpos( $wfSrc, 'tests/lint-invariants.php' ) ) {
		$wfBad[] = "{$wf} missing tests/lint-invariants.php gate";
	}
	if ( preg_match( '/cp -a\s+([^\n]+)/', $wfSrc, $cm ) ) {
		$parts = preg_split( '/\s+/', trim( $cm[1] ) );
		// Last token is destination dir.
		array_pop( $parts );
		foreach ( $parts as $item ) {
			if ( ! file_exists( $root . '/' . $item ) ) {
				$wfBad[] = "{$wf} copies missing path '{$item}'";
			}
		}
	}
}
$assertRule( 'ci: workflows invoke lint-invariants.php and copy only existing paths', empty( $wfBad ), implode( '; ', $wfBad ) );

/* ------------------------------------------------------------------ */
/* 12. PHP 7.4 compatibility across production PHP (no PHP 8+ funcs)  */
/* ------------------------------------------------------------------ */
$php8Only   = array_flip( array( 'str_starts_with', 'str_ends_with', 'str_contains', 'array_is_list', 'fdiv', 'get_debug_type' ) );
$php8Hits   = array();
foreach ( $prodPhpFiles as $rel ) {
	$scan = $scanTokens( (string) file_get_contents( $root . '/' . $rel ) );
	foreach ( $scan['calls'] as $c ) {
		if ( isset( $php8Only[ $c['name'] ] ) ) {
			$php8Hits[] = "{$rel}:{$c['line']} {$c['name']}()";
		}
	}
}
$assertRule( 'compat: zero PHP 8.0+ only stdlib calls in production PHP (Requires PHP 7.4)', empty( $php8Hits ), implode( ', ', $php8Hits ) );

/* ------------------------------------------------------------------ */
/* 13. Dropin config-healing parity (ensureRuntime & bumpGeneration)  */
/* ------------------------------------------------------------------ */
$dropinSrc = (string) file_get_contents( $root . '/includes/Dropin.php' );
$assertRule(
	'dropin: ensureRuntime() and bumpGeneration() share isConfigFresh() schema validator',
	substr_count( $dropinSrc, 'self::isConfigFresh(' ) >= 2
);

/* ------------------------------------------------------------------ */
/* 14. HtmlPipeline::boot() diagnostic bypass ordering & serve_header */
/* ------------------------------------------------------------------ */
$posNoec   = strpos( $pipeSrc, 'KeyNormalizer::isNoecQuery(' );
$posActive = strpos( $pipeSrc, 'self::anyModuleActive(' );
$assertRule(
	'pipeline: diagnostic ?noec bypass runs before anyModuleActive() and unsets X-FeatherCache when serve_header=0',
	false !== $posNoec && false !== $posActive && $posNoec < $posActive
	&& false !== strpos( $pipeSrc, "unset( \$headers['X-FeatherCache'] )" )
);

/* ------------------------------------------------------------------ */
/* 15. disable_functions safety: sensitive calls must guard with      */
/*     function_exists() (PHP 8+ '@' does not silence undefined Error)*/
/* ------------------------------------------------------------------ */
$dfSensitive = array_flip(
	array(
		'getmypid',
		'getmyuid',
		'getmygid',
		'ignore_user_abort',
		'ini_set',
		'set_time_limit',
		'stream_socket_client',
		'fsockopen',
		'opcache_invalidate',
		'fastcgi_finish_request',
		'litespeed_finish_request',
		'disk_free_space',
		'disk_total_space',
		'php_uname',
	)
);
$dfUnguarded = array();
foreach ( $prodPhpFiles as $rel ) {
	$src   = (string) file_get_contents( $root . '/' . $rel );
	$lines = preg_split( '/\r?\n/', $src );
	$scan  = $scanTokens( $src );
	foreach ( $scan['calls'] as $c ) {
		if ( ! isset( $dfSensitive[ $c['name'] ] ) ) {
			continue;
		}
		$ln    = max( 1, (int) $c['line'] );
		$start = max( 0, $ln - 40 );
		for ( $k = $ln - 2; $k >= $start; $k-- ) {
			if ( 1 === preg_match( '/^\s*(?:public|private|protected)?\s*(?:static\s+)?function\s+/', $lines[ $k ] ) ) {
				$start = $k;
				break;
			}
		}
		$win = implode( "\n", array_slice( $lines, $start, $ln - $start ) );
		if ( 1 !== preg_match( "/function_exists\s*\(\s*['\"]" . preg_quote( $c['name'], '/' ) . "['\"]\s*\)/", $win ) ) {
			$dfUnguarded[] = "{$rel}:{$ln} {$c['name']}()";
		}
	}
}
$assertRule( 'compat: all disable_functions-sensitive calls guarded by function_exists()', empty( $dfUnguarded ), implode( ', ', $dfUnguarded ) );

/* ------------------------------------------------------------------ */
/* 16. v2.4.0 open-source defense-in-depth invariants                 */
/* ------------------------------------------------------------------ */
$assertRule(
	'security: runtime config uses <?php die(); ?> guarded config.php, CacheStore enforces static read allowlist, and Rest throttles API key failures',
	false !== strpos( $dropinSrc, "CONFIG_GUARD   = \"<?php die(); ?>\\n\"" )
	&& false !== strpos( $dropinSrc, "return CacheStore::root() . 'config.php';" )
	&& false !== strpos( $storeSrc, 'ALLOWED_LOCAL_READ_EXTS' )
	&& false !== strpos( $restSrc, 'AUTH_FAIL_LIMIT' )
	&& false !== strpos( $restSrc, 'ec_rate_limited' )
	&& false !== strpos( $restSrc, 'ec_api_key_disabled' )
);

echo "\nLINT SUMMARY: {$pass} passed, {$fail} failed.\n";
exit( $fail ? 1 : 0 );
