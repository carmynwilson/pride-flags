<?php
/*
 * Checks each update of this theme or plugin against its signed release and sends the result with the next update
 * check. Once a day, after each update, and on each load of a screen that shows the seal until one is confirmed, it
 * also checks the installed copy (in WordPress's cron request) and shows the result as a seal on the Plugins and
 * Themes screens, a mark right after the version that links to the release's certificate, with the steps to check
 * that certificate by hand in a plugin's View details and on a theme's docs page. Report mode: it never stops or
 * changes anything.
 */

if ( ! function_exists( 'woa_release_check' ) ) {
	function woa_release_check( $type, $slug, $pins, $dir = null ) {
		static $hooked = false;
		$GLOBALS['woa_release_check_pins'][ $type . '/' . $slug ] = $pins;
		if ( is_string( $dir ) && '' !== $dir ) {
			$GLOBALS['woa_release_check_dirs'][ $type . '/' . $slug ] = $dir;
		}
		if ( ! $hooked ) {
			$hooked = true;
			add_filter( 'upgrader_pre_download', 'woa_release_check_download', 10, 4 );
			add_filter( 'upgrader_source_selection', 'woa_release_check_source', 999, 4 );
			add_filter( 'http_request_args', 'woa_release_check_report', 10, 2 );
			add_action( 'init', 'woa_release_check_schedule' );
			add_action( 'woa_release_check_seal_daily', 'woa_release_check_seal_all' );
			add_action( 'woa_release_check_seal', 'woa_release_check_seal_one' );
			add_action( 'upgrader_process_complete', 'woa_release_check_updated', 10, 2 );
			add_filter( 'plugin_row_meta', 'woa_release_check_row_meta', 10, 3 );
			add_action( 'after_plugin_row', 'woa_release_check_row_notice', 10, 2 );
			add_action( 'admin_head-plugins.php', 'woa_release_check_plugins_head' );
			add_action( 'admin_footer-themes.php', 'woa_release_check_themes_footer' );
			add_filter( 'plugins_api_result', 'woa_release_check_plugins_api', 10, 3 );
		}
	}

	/** First hook: the signature, before the download. Hands back $reply untouched. */
	function woa_release_check_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		try {
			$which = woa_release_check_which( $hook_extra );
			if ( $which && ! is_wp_error( $reply ) ) {
				$run = woa_release_check_first( $which, $package );
				$GLOBALS['woa_release_check_run'][ $which['key'] ] = $run;
				if ( isset( $run['result'] ) ) {
					woa_release_check_save( $which['key'], $run['version'], $run['result'] );
				}
			}
		} catch ( Throwable $e ) {
			woa_release_check_stopped( $hook_extra, $e, true );
		}
		return $reply;
	}

	/** Second hook: the unpacked files, before anything installed is touched. Hands back $source untouched. */
	function woa_release_check_source( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
		try {
			$which = woa_release_check_which( $hook_extra );
			if ( $which && ! is_wp_error( $source ) ) {
				woa_release_check_second( $which, $source );
			}
		} catch ( Throwable $e ) {
			woa_release_check_stopped( $hook_extra, $e, false );
		}
		return $source;
	}

	/** The registered package an upgrade is for, from $hook_extra alone, or null. A hand upload names none. */
	function woa_release_check_which( $hook_extra ) {
		if ( ! is_array( $hook_extra ) || ( isset( $hook_extra['action'] ) && 'update' !== $hook_extra['action'] ) ) {
			return null;
		}
		if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) && preg_match( '#^([A-Za-z0-9._-]{1,100})/[^/]+\.php$#', $hook_extra['plugin'], $m ) ) {
			$which = array( 'type' => 'plugin', 'slug' => $m[1], 'file' => $hook_extra['plugin'] );
		} elseif ( isset( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			$which = array( 'type' => 'theme', 'slug' => $hook_extra['theme'], 'file' => '' );
		} else {
			return null;
		}
		$which['key'] = $which['type'] . '/' . $which['slug'];
		return isset( $GLOBALS['woa_release_check_pins'][ $which['key'] ] ) ? $which : null;
	}

	/** The first hook's check: a result to report, or the accepted manifest for the second hook. */
	function woa_release_check_first( array $which, $package ) {
		$from    = '#^https://update\.wizardofads\.dev/v1/' . $which['type'] . '/' . preg_quote( $which['slug'], '#' ) . '/([0-9A-Za-z][0-9A-Za-z.+-]{0,40})\.zip$#';
		$version = is_string( $package ) && preg_match( $from, $package, $m ) ? $m[1] : null;
		$pins    = woa_release_check_pins( $which['key'] );
		if ( is_string( $pins ) ) {
			return array( 'version' => null === $version ? 'unknown' : $version, 'result' => $pins );
		}
		if ( null === $version ) {
			return array( 'version' => 'unknown', 'result' => "refused: The update doesn't come from this site's update server." );
		}
		$ready = woa_release_check_ready();
		if ( '' !== $ready ) {
			return array( 'version' => $version, 'result' => $ready );
		}
		$bundle = woa_release_check_fetch( $which, $version );
		if ( is_string( $bundle ) ) {
			return array( 'version' => $version, 'result' => 'refused: ' . $bundle );
		}
		$min      = (int) get_option( 'woa_release_keylist', 0 );
		$manifest = sigp_verify_release( $bundle, $pins['roots'], $min, $which['slug'], $version, woa_release_check_installed( $which ), $pins['threshold'] );
		if ( is_string( $manifest ) ) {
			return array( 'version' => $version, 'result' => 'refused: ' . $manifest );
		}
		$list = json_decode( base64_decode( $bundle['keylist'] ), true );
		if ( $list['version'] > $min ) {
			update_option( 'woa_release_keylist', $list['version'], false );
		}
		return array( 'version' => $version, 'manifest' => $manifest );
	}

	/** The second hook's check, against the manifest the first hook accepted in this request. */
	function woa_release_check_second( array $which, $source ) {
		$run = isset( $GLOBALS['woa_release_check_run'][ $which['key'] ] ) ? $GLOBALS['woa_release_check_run'][ $which['key'] ] : null;
		unset( $GLOBALS['woa_release_check_run'][ $which['key'] ] );
		$pins = woa_release_check_pins( $which['key'] );
		if ( is_string( $pins ) ) {
			woa_release_check_save( $which['key'], $run ? $run['version'] : 'unknown', $pins );
		} elseif ( null === $run ) {
			woa_release_check_save( $which['key'], 'unknown', "refused: This update's signature was never checked." );
		} elseif ( isset( $run['manifest'] ) ) {
			$ok = sigp_check_unpacked( (string) $source, $run['manifest'] );
			woa_release_check_save( $which['key'], $run['version'], true === $ok ? 'ok' : 'refused: ' . $ok );
		}
	}

	/**
	 * The pinned roots and how many of them must sign a list of signers, as pinned, or why the check is skipped. The
	 * signature check itself refuses a threshold or a root that is set up wrong.
	 */
	function woa_release_check_pins( $key ) {
		$pins  = isset( $GLOBALS['woa_release_check_pins'][ $key ] ) && is_array( $GLOBALS['woa_release_check_pins'][ $key ] ) ? $GLOBALS['woa_release_check_pins'][ $key ] : array();
		$roots = isset( $pins['roots'] ) && is_array( $pins['roots'] ) ? array_values( $pins['roots'] ) : array();
		if ( ! $roots ) {
			return 'skipped: no pins';
		}
		return array( 'roots' => $roots, 'threshold' => array_key_exists( 'threshold', $pins ) ? $pins['threshold'] : null );
	}

	/** '' once the signature functions are loaded, else why the check is skipped. */
	function woa_release_check_ready() {
		$names = array( 'sigp_b64url_decode', 'sigp_b64url_encode', 'sigp_check_keylist', 'sigp_check_assertion', 'sigp_verify_release', 'sigp_find_release', 'sigp_files_hash', 'sigp_accept_manifest', 'sigp_check_files', 'sigp_check_version_header', 'sigp_check_unpacked' );
		$have  = count( array_filter( $names, 'function_exists' ) );
		if ( 0 === $have && is_file( __DIR__ . '/sigp.php' ) ) {
			require_once __DIR__ . '/sigp.php';
		} elseif ( count( $names ) !== $have ) {
			return 0 === $have ? "skipped: the check's files are incomplete" : "skipped: another plugin uses the check's function names";
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) && is_file( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! defined( 'SODIUM_CRYPTO_SIGN_BYTES' ) || ! defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) ) {
			return 'skipped: PHP has no sodium functions to check signatures with';
		}
		return '';
	}

	/** The release's signature bundle from the update server, or a reason. */
	function woa_release_check_fetch( array $which, $version ) {
		$r = wp_remote_get( 'https://update.wizardofads.dev/v1/' . $which['type'] . '/' . $which['slug'] . '/' . $version . '/signature.json', array( 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 8388608 ) );
		if ( is_wp_error( $r ) ) {
			return "The update server didn't answer when asked for the release's signature.";
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 404 === $code ) {
			return 'The update server has no signature for this release.';
		}
		if ( 200 !== $code ) {
			return sprintf( "The update server didn't send the release's signature (HTTP %d).", $code );
		}
		$b = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		return woa_release_check_shaped( $b ) ? $b : "The release's signature from the update server is damaged.";
	}

	/** Every part of a bundle is the type the check reads, so nothing odd reaches it. */
	function woa_release_check_shaped( $b ) {
		if ( ! is_array( $b ) || ! isset( $b['keylist'], $b['keylist_sigs'], $b['batch'], $b['assertion'], $b['manifest'] ) || ! is_array( $b['keylist_sigs'] ) || ! is_array( $b['assertion'] ) ) {
			return false;
		}
		$parts = array_merge( array( $b['keylist'], $b['batch'], $b['manifest'] ), array_values( $b['keylist_sigs'] ) );
		foreach ( array( 'credential_id', 'authenticator_data', 'client_data_json', 'signature' ) as $k ) {
			$parts[] = isset( $b['assertion'][ $k ] ) ? $b['assertion'][ $k ] : null;
		}
		return count( $parts ) === count( array_filter( $parts, 'is_string' ) );
	}

	function woa_release_check_installed( array $which ) {
		if ( 'plugin' === $which['type'] ) {
			$data = get_file_data( WP_PLUGIN_DIR . '/' . $which['file'], array( 'Version' => 'Version' ) );
			return isset( $data['Version'] ) ? (string) $data['Version'] : '';
		}
		return (string) wp_get_theme( $which['slug'] )->get( 'Version' );
	}

	function woa_release_check_save( $key, $version, $result ) {
		$all         = get_option( 'woa_release_checks', array() );
		$all         = is_array( $all ) ? $all : array();
		$all[ $key ] = array( 'version' => (string) $version, 'result' => (string) $result, 'at' => time() );
		update_option( 'woa_release_checks', $all, false );
	}

	/** A PHP error inside the check is reported as a skip; the update goes on as it would have. */
	function woa_release_check_stopped( $hook_extra, $e, $first ) {
		try {
			$which = woa_release_check_which( $hook_extra );
			if ( $which ) {
				if ( $first ) {
					$GLOBALS['woa_release_check_run'][ $which['key'] ] = array( 'version' => 'unknown' );
				}
				woa_release_check_save( $which['key'], 'unknown', 'skipped: the check stopped on a PHP ' . get_class( $e ) );
			}
		} catch ( Throwable $ignored ) {
			return;
		}
	}

	/**
	 * Sends this package's last result with its next update check, for the update server to show: the installed copy's
	 * seal when it is for the installed version, else the last update's result.
	 */
	function woa_release_check_report( $args, $url ) {
		try {
			if ( ! is_array( $args ) || ! is_string( $url ) || ! preg_match( '#^https://update\.wizardofads\.dev/v1/(plugin|theme)/([A-Za-z0-9._-]{1,100})/info\.json(?:\?|$)#', $url, $m ) ) {
				return $args;
			}
			$key  = $m[1] . '/' . $m[2];
			$line = woa_release_check_seal_report( $key );
			if ( '' === $line ) {
				$all = get_option( 'woa_release_checks', array() );
				$r   = is_array( $all ) && isset( $all[ $key ] ) ? $all[ $key ] : null;
				if ( is_array( $r ) && isset( $r['version'], $r['result'] ) ) {
					$line = substr( preg_replace( '/[^\x20-\x7E]/', '?', $r['version'] . ' ' . $r['result'] ), 0, 300 );
				}
			}
			if ( '' !== $line && is_array( isset( $args['headers'] ) ? $args['headers'] : array() ) ) {
				$args['headers']['X-Update-Release-Check'] = rawurlencode( $line );
			}
		} catch ( Throwable $e ) {
			return $args;
		}
		return $args;
	}

	/**
	 * The installed copy's seal as a report, or '' when there is none for the installed version: "<version> seal ok
	 * <sha256>", "<version> seal changed <sha256>: <reason>" or "<version> seal none: <result>". Printable ASCII, 300
	 * characters at most; a long one loses the end of its reason, never the version or the hash.
	 */
	function woa_release_check_seal_report( $key ) {
		if ( ! isset( $GLOBALS['woa_release_check_pins'][ $key ] ) || false === strpos( $key, '/' ) ) {
			return '';
		}
		$all = get_option( 'woa_release_seals', array() );
		$s   = is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		if ( ! isset( $s['version'], $s['result'] ) || ! is_string( $s['version'] ) || ! preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,40}\z/', $s['version'] ) ) {
			return '';
		}
		list( $type, $slug ) = explode( '/', $key, 2 );
		$which               = array( 'type' => $type, 'slug' => $slug, 'key' => $key, 'file' => '' );
		if ( woa_release_check_dir_version( $which, woa_release_check_dir( $which ) ) !== $s['version'] ) {
			return '';
		}
		$hash   = isset( $s['manifest_sha256'] ) && is_string( $s['manifest_sha256'] ) && preg_match( '/^[0-9a-f]{64}\z/', $s['manifest_sha256'] ) ? $s['manifest_sha256'] : '';
		$result = (string) $s['result'];
		if ( '' !== $hash && 'ok' === $result ) {
			return $s['version'] . ' seal ok ' . $hash;
		}
		$why = 0 === strpos( $result, 'changed: ' ) ? substr( $result, 9 ) : '';
		if ( '' !== $hash && '' !== $why ) {
			$head = $s['version'] . ' seal changed ' . $hash . ': ';
		} else {
			$head = $s['version'] . ' seal none: ';
			$why  = '' === $result ? 'unknown' : $result;
		}
		return $head . substr( preg_replace( '/[^\x20-\x7E]/', '?', $why ), 0, 300 - strlen( $head ) );
	}

	/* ------------------------------------------------------------ the installed copy, and its seal */

	/**
	 * Once a day for every package that loaded this check, and right away for one with no result yet: on a wp-admin
	 * page or in WordPress's cron request (a front-end page never reads the files for it). The checks run in the cron
	 * request, never on the page.
	 */
	function woa_release_check_schedule() {
		try {
			if ( ! function_exists( 'wp_next_scheduled' ) ) {
				return;
			}
			if ( ! wp_next_scheduled( 'woa_release_check_seal_daily' ) ) {
				wp_schedule_event( time() + 86400, 'daily', 'woa_release_check_seal_daily' );
			}
			$cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
			$page = function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
			if ( $cron || $page ) {
				woa_release_check_seal_soon();
			}
			if ( $page ) {
				woa_release_check_seal_retry();
			}
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Queues a check for now of each registered package whose installed version has no stored result yet: first install,
	 * an update from a copy without this check, an update done outside WordPress. A stored result for that version
	 * counts, whatever it says (the daily check retries one that didn't finish), and each version is queued once at most
	 * (woa_release_seal_seen, small and autoloaded), so a check that keeps failing never queues itself again.
	 */
	function woa_release_check_seal_soon() {
		$keys = isset( $GLOBALS['woa_release_check_pins'] ) && is_array( $GLOBALS['woa_release_check_pins'] ) ? array_keys( $GLOBALS['woa_release_check_pins'] ) : array();
		$seen = get_option( 'woa_release_seal_seen', array() );
		$seen = is_array( $seen ) ? $seen : array();
		$was  = $seen;
		$all  = null;
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || false === strpos( $key, '/' ) ) {
				continue;
			}
			list( $type, $slug ) = explode( '/', $key, 2 );
			$which               = array( 'type' => $type, 'slug' => $slug, 'key' => $key, 'file' => '' );
			$version             = woa_release_check_dir_version( $which, woa_release_check_dir( $which ) );
			if ( ! preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,40}\z/', $version ) || ( isset( $seen[ $key ] ) && $seen[ $key ] === $version ) ) {
				continue;
			}
			if ( null === $all ) {
				$all = get_option( 'woa_release_seals', array() );
				$all = is_array( $all ) ? $all : array();
			}
			$stored = isset( $all[ $key ] ) && is_array( $all[ $key ] ) && isset( $all[ $key ]['version'] ) && $version === $all[ $key ]['version'];
			if ( ! $stored && ! wp_next_scheduled( 'woa_release_check_seal', array( $key ) ) ) {
				wp_schedule_single_event( time(), 'woa_release_check_seal', array( $key ) );
			}
			$seen[ $key ] = $version;
		}
		if ( $seen !== $was ) {
			update_option( 'woa_release_seal_seen', $seen, true );
		}
	}

	/**
	 * Until a seal is confirmed (Carmyn, 2026-12-23: "Can we check for certs whenever the plugins page is reloaded until
	 * one is confirmed?"): each load of a screen that shows the seal, by someone who can see it there, queues a check of
	 * each package on that screen whose installed version has no confirmed seal yet, meaning anything but Certified
	 * Release or files differ (no signature yet, refused, skipped, a failed fetch). At most once a minute per package
	 * (woa_release_seal_retry, small and autoloaded). Once it's confirmed this stops and the daily check carries on.
	 * Queued at init like the first check, so the same request's cron spawn runs it; never run on the page.
	 */
	function woa_release_check_seal_retry() {
		$keys = woa_release_check_screen_keys();
		if ( ! $keys ) {
			return;
		}
		$now   = time();
		$retry = get_option( 'woa_release_seal_retry', array() );
		$retry = is_array( $retry ) ? $retry : array();
		$was   = $retry;
		foreach ( $keys as $key ) {
			list( $type, $slug ) = explode( '/', $key, 2 );
			$which               = array( 'type' => $type, 'slug' => $slug, 'key' => $key, 'file' => '' );
			$version             = woa_release_check_dir_version( $which, woa_release_check_dir( $which ) );
			if ( ! preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,40}\z/', $version ) ) {
				continue;
			}
			$state = woa_release_check_seal_state( $key, $version );
			if ( 'none' !== $state['state'] ) {
				unset( $retry[ $key ] );
				continue;
			}
			$last = isset( $retry[ $key ] ) && is_int( $retry[ $key ] ) ? $retry[ $key ] : 0;
			if ( $last <= $now && $now - $last < 60 ) {
				continue;
			}
			if ( ! wp_next_scheduled( 'woa_release_check_seal', array( $key ) ) ) {
				wp_schedule_single_event( $now, 'woa_release_check_seal', array( $key ) );
			}
			$retry[ $key ] = $now;
		}
		if ( $retry !== $was ) {
			update_option( 'woa_release_seal_retry', $retry, true );
		}
	}

	/**
	 * The registered packages whose seal this wp-admin page shows, when the user can see it there: each plugin on the
	 * Plugins screen, each theme on the Themes screen, and a theme on its own docs page (theme-docs.php adds that as
	 * themes.php?page=<the theme's Name, sanitized>-docs). Nothing for any other page.
	 */
	function woa_release_check_screen_keys() {
		$now  = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		$sub  = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? $_GET['page'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only which page this is.
		$keys = isset( $GLOBALS['woa_release_check_pins'] ) && is_array( $GLOBALS['woa_release_check_pins'] ) ? array_keys( $GLOBALS['woa_release_check_pins'] ) : array();
		$out  = array();
		if ( 'plugins.php' !== $now && 'themes.php' !== $now ) {
			return $out;
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '#^(plugin|theme)/(.+)\z#', $key, $m ) ) {
				continue;
			}
			if ( 'plugins.php' === $now ) {
				if ( 'plugin' === $m[1] && null === $sub ) {
					$out[] = $key;
				}
				continue;
			}
			if ( 'theme' !== $m[1] ) {
				continue;
			}
			if ( null === $sub ) {
				$out[] = $key;
				continue;
			}
			$name = function_exists( 'sanitize_title' ) ? sanitize_title( (string) wp_get_theme( $m[2] )->get( 'Name' ) ) : '';
			if ( '' !== $name && $sub === $name . '-docs' ) {
				$out[] = $key;
			}
		}
		if ( ! $out ) {
			return $out;
		}
		if ( 'plugins.php' === $now ) {
			$can = current_user_can( 'activate_plugins' ) && current_user_can( 'update_plugins' );
		} else {
			$can = current_user_can( 'update_themes' ) && ( current_user_can( 'edit_theme_options' ) || ( null === $sub && current_user_can( 'switch_themes' ) ) );
		}
		return $can ? $out : array();
	}

	function woa_release_check_seal_all() {
		$keys = isset( $GLOBALS['woa_release_check_pins'] ) && is_array( $GLOBALS['woa_release_check_pins'] ) ? array_keys( $GLOBALS['woa_release_check_pins'] ) : array();
		foreach ( $keys as $key ) {
			woa_release_check_seal_one( $key );
		}
	}

	/** After an update of a registered package completes, its installed copy is checked on the next cron run. */
	function woa_release_check_updated( $upgrader, $o ) {
		try {
			if ( ! is_array( $o ) || ! isset( $o['action'], $o['type'] ) || 'update' !== $o['action'] || ! function_exists( 'wp_schedule_single_event' ) ) {
				return;
			}
			$keys = array();
			if ( 'plugin' === $o['type'] ) {
				$files = isset( $o['plugins'] ) ? (array) $o['plugins'] : ( isset( $o['plugin'] ) ? array( $o['plugin'] ) : array() );
				foreach ( $files as $f ) {
					if ( is_string( $f ) && preg_match( '#^([A-Za-z0-9._-]{1,100})/[^/]+\.php$#', $f, $m ) ) {
						$keys[] = 'plugin/' . $m[1];
					}
				}
			} elseif ( 'theme' === $o['type'] ) {
				$themes = isset( $o['themes'] ) ? (array) $o['themes'] : ( isset( $o['theme'] ) ? array( $o['theme'] ) : array() );
				foreach ( $themes as $t ) {
					if ( is_string( $t ) ) {
						$keys[] = 'theme/' . $t;
					}
				}
			}
			foreach ( $keys as $key ) {
				if ( isset( $GLOBALS['woa_release_check_pins'][ $key ] ) ) {
					wp_schedule_single_event( time(), 'woa_release_check_seal', array( $key ) );
				}
			}
		} catch ( Throwable $e ) {
			return;
		}
	}

	/** Checks one package's installed copy and keeps the result. Never touches the files. */
	function woa_release_check_seal_one( $key ) {
		$key = (string) $key;
		if ( ! isset( $GLOBALS['woa_release_check_pins'][ $key ] ) || false === strpos( $key, '/' ) ) {
			return;
		}
		try {
			list( $type, $slug ) = explode( '/', $key, 2 );
			$seal                = woa_release_check_seal_run( array( 'type' => $type, 'slug' => $slug, 'key' => $key, 'file' => '' ) );
		} catch ( Throwable $e ) {
			$seal = woa_release_check_seal_none( 'unknown', 'skipped: the check stopped on a PHP ' . get_class( $e ) );
		}
		try {
			$all         = get_option( 'woa_release_seals', array() );
			$all         = is_array( $all ) ? $all : array();
			$all[ $key ] = array_merge( $seal, array( 'checked_at' => time() ) );
			update_option( 'woa_release_seals', $all, false );
		} catch ( Throwable $e ) {
			return;
		}
	}

	function woa_release_check_seal_none( $version, $result ) {
		return array( 'version' => (string) $version, 'result' => (string) $result, 'manifest_sha256' => '' );
	}

	/**
	 * The installed copy against its own release's signature: the same checks as an update, except the release only has
	 * to match the installed version, not be newer. "ok" only when the signature and every file check out.
	 */
	function woa_release_check_seal_run( array $which ) {
		$dir     = woa_release_check_dir( $which );
		$version = woa_release_check_dir_version( $which, $dir );
		$pins    = woa_release_check_pins( $which['key'] );
		if ( is_string( $pins ) ) {
			return woa_release_check_seal_none( '' === $version ? 'unknown' : $version, $pins );
		}
		if ( ! preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,40}$/', $version ) ) {
			return woa_release_check_seal_none( 'unknown', "skipped: the installed version can't be read." );
		}
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return woa_release_check_seal_none( $version, "skipped: the installed folder can't be found." );
		}
		$ready = woa_release_check_ready();
		if ( '' !== $ready ) {
			return woa_release_check_seal_none( $version, $ready );
		}
		$bundle = woa_release_check_fetch( $which, $version );
		if ( is_string( $bundle ) ) {
			return woa_release_check_seal_none( $version, 'skipped: ' . $bundle );
		}
		$min      = (int) get_option( 'woa_release_keylist', 0 );
		$manifest = sigp_verify_release( $bundle, $pins['roots'], $min, $which['slug'], $version, '', $pins['threshold'] );
		if ( is_string( $manifest ) ) {
			return woa_release_check_seal_none( $version, 'refused: ' . $manifest );
		}
		$list = json_decode( base64_decode( $bundle['keylist'] ), true );
		if ( $list['version'] > $min ) {
			update_option( 'woa_release_keylist', $list['version'], false );
		}
		$ok = sigp_check_unpacked( $dir, $manifest );
		return array(
			'version'         => $version,
			'result'          => true === $ok ? 'ok' : 'changed: ' . $ok,
			'manifest_sha256' => hash( 'sha256', (string) base64_decode( $bundle['manifest'], true ) ),
		);
	}

	/** The package's installed folder: where its copy of this check sits, else where WordPress keeps it. */
	function woa_release_check_dir( array $which ) {
		if ( isset( $GLOBALS['woa_release_check_dirs'][ $which['key'] ] ) ) {
			return rtrim( (string) $GLOBALS['woa_release_check_dirs'][ $which['key'] ], '/\\' );
		}
		if ( 'plugin' === $which['type'] ) {
			return defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/' . $which['slug'] : '';
		}
		return function_exists( 'get_theme_root' ) ? get_theme_root( $which['slug'] ) . '/' . $which['slug'] : '';
	}

	/** The installed version: a theme's from WordPress, a plugin's from its one main file (the folder's only top-level PHP file naming a Plugin Name). */
	function woa_release_check_dir_version( array $which, $dir ) {
		if ( 'theme' === $which['type'] ) {
			return (string) wp_get_theme( $which['slug'] )->get( 'Version' );
		}
		$main = array();
		foreach ( '' === $dir ? array() : (array) glob( $dir . '/*.php' ) as $file ) {
			$data = get_file_data( $file, array( 'Name' => 'Plugin Name', 'Version' => 'Version' ) );
			if ( isset( $data['Name'] ) && '' !== trim( (string) $data['Name'] ) ) {
				$main[] = isset( $data['Version'] ) ? trim( (string) $data['Version'] ) : '';
			}
		}
		return 1 === count( $main ) ? $main[0] : '';
	}

	/**
	 * What the seal shows for a package: 'signed', 'changed' or 'none' (not checked yet), from the last check of the
	 * installed copy. Anything but a passing check of this very version shows as not checked.
	 */
	function woa_release_check_seal_state( $key, $installed ) {
		$all  = get_option( 'woa_release_seals', array() );
		$s    = is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		$none = array( 'state' => 'none', 'hash' => '', 'reason' => '' );
		if ( ! isset( $s['version'], $s['result'], $s['manifest_sha256'] ) || (string) $s['version'] !== (string) $installed || '' === (string) $installed ) {
			return $none;
		}
		if ( ! is_string( $s['manifest_sha256'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $s['manifest_sha256'] ) ) {
			return $none;
		}
		if ( 'ok' === $s['result'] ) {
			return array( 'state' => 'signed', 'hash' => $s['manifest_sha256'], 'reason' => '' );
		}
		if ( 0 === strpos( (string) $s['result'], 'changed: ' ) ) {
			return array( 'state' => 'changed', 'hash' => $s['manifest_sha256'], 'reason' => substr( (string) $s['result'], 9 ) );
		}
		return $none;
	}

	/**
	 * Every word the seal, its notice and the steps to verify show, by key. One list: the same keys and words as the copy
	 * the release's certificate pages use, so a rewording changes here by key.
	 */
	function woa_release_check_words() {
		return array(
			'seal_signed'    => 'Certified Release',
			'seal_changed'   => 'Files differ from certified release',
			'seal_none'      => 'Certificate not verified yet',
			'seal_new_tab'   => '(opens certificate in new tab)',
			'notice_file'    => '{file} on this site is different from the certified release.',
			'notice_extra'   => "This site has a file that isn't in the certified release.",
			'notice_missing' => 'Files from the certified release are missing on this site.',
			'notice_link'    => 'This site has a link where a file of the certified release should be.',
			'notice_version' => "The main file's version on this site doesn't match the certified release.",
			'notice_other'   => 'The files on this site are different from the certified release.',
			'notice_after'   => 'Please re-install a certified version of the plugin.',
			'verify_toggle'  => 'How to verify your release',
			'verify_lead'    => "You can manually verify this release's certificate here {url}.",
			'verify_check_1' => 'Confirm it loads from an https://certificate.wizardofads.tech address',
			'verify_check_2' => 'Confirm it shows version {version}, the version installed on this site',
			'verify_check_3' => 'Confirm the fingerprint matches {fingerprint}',
			'verify_tab'     => 'Verify',
		);
	}

	/** A release's public certificate page, by the SHA-256 of its signed file list. */
	function woa_release_check_cert_url( $hash ) {
		return 'https://certificate.wizardofads.tech/c/' . $hash;
	}

	/**
	 * The seal mark, for right after the version. Signed or changed: a link to the release's public certificate, by the
	 * SHA-256 of its signed file list. Not checked yet: the mark only, since there is no signature to show.
	 */
	function woa_release_check_seal_html( array $seal ) {
		$w     = woa_release_check_words();
		$state = isset( $seal['state'] ) && in_array( $seal['state'], array( 'signed', 'changed' ), true ) ? $seal['state'] : 'none';
		$text  = $w[ 'seal_' . $state ];
		$class = 'woa-seal is-' . $state;
		$tip   = '<span class="woa-seal-tip" aria-hidden="true">' . esc_html( $text ) . '</span>';
		if ( 'none' === $state ) {
			return '<span class="' . esc_attr( $class ) . '" tabindex="0" role="img" aria-label="' . esc_attr( $text ) . '">' . woa_release_check_rosette( $state ) . $tip . '</span>';
		}
		$url = woa_release_check_cert_url( $seal['hash'] );
		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . woa_release_check_rosette( $state ) . '<span class="screen-reader-text">' . esc_html( $text . ' ' . $w['seal_new_tab'] ) . '</span>' . $tip . '</a>';
	}

	/** The seal mark: a scalloped disc, filled with a tick (signed), filled with ! (changed), or an outline with a dash. */
	function woa_release_check_rosette( $state ) {
		$pts = array();
		for ( $i = 0; $i < 24; $i++ ) {
			$r     = 0 === $i % 2 ? 11 : 9.4;
			$a     = M_PI * $i / 12 - M_PI / 2;
			$pts[] = sprintf( '%.2f,%.2f', 12 + $r * cos( $a ), 12 + $r * sin( $a ) );
		}
		$poly = implode( ' ', $pts );
		if ( 'signed' === $state ) {
			$body = '<polygon points="' . $poly . '" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M8 12.4l2.7 2.7L16.2 9.6" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
		} elseif ( 'changed' === $state ) {
			$body = '<polygon points="' . $poly . '" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M12 7.6v5.4" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="16.3" r="1.15" fill="#fff"/>';
		} else {
			$body = '<polygon points="' . $poly . '" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M9 12h6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>';
		}
		return '<svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $body . '</svg>';
	}

	/** A changed copy's notice, as HTML: the file the check names (if it names one) and the sentences around it. */
	function woa_release_check_notice_html( $reason ) {
		$w    = woa_release_check_words();
		$path = '';
		$key  = 'notice_other';
		$by   = array(
			"The update contains a file that isn't in the signed release." => 'notice_extra',
			'The update is missing files from the signed release.'          => 'notice_missing',
			'The update contains a link where a file should be.'            => 'notice_link',
		);
		if ( preg_match( "/^The file (.+) doesn't match the signed release\\.$/s", (string) $reason, $m ) ) {
			$path = $m[1];
			$key  = 'notice_file';
		} elseif ( isset( $by[ $reason ] ) ) {
			$key = $by[ $reason ];
		} elseif ( 0 === strpos( (string) $reason, "The main file's version doesn't match" ) ) {
			$key = 'notice_version';
		}
		return str_replace( '{file}', '<code>' . esc_html( $path ) . '</code>', esc_html( $w[ $key ] ) ) . ' ' . esc_html( $w['notice_after'] );
	}

	/** Whether this site registered any package of a type ('plugin' or 'theme'). */
	function woa_release_check_has( $type ) {
		$keys = isset( $GLOBALS['woa_release_check_pins'] ) && is_array( $GLOBALS['woa_release_check_pins'] ) ? array_keys( $GLOBALS['woa_release_check_pins'] ) : array();
		foreach ( $keys as $key ) {
			if ( 0 === strpos( $key, $type . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/** A registered plugin's seal for one Plugins list row, or null (not ours, or this user can't update plugins). */
	function woa_release_check_plugin_seal( $file, $plugin_data ) {
		if ( ! is_string( $file ) || ! preg_match( '#^([A-Za-z0-9._-]{1,100})/[^/]+\.php$#', $file, $m ) || ! isset( $GLOBALS['woa_release_check_pins'][ 'plugin/' . $m[1] ] ) ) {
			return null;
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_plugins' ) ) {
			return null;
		}
		$version = is_array( $plugin_data ) && isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '';
		return array( 'slug' => $m[1], 'version' => $version, 'seal' => woa_release_check_seal_state( 'plugin/' . $m[1], $version ) );
	}

	/**
	 * Plugins list: the mark goes right after the version, in the row's "Version 1.2.3" entry (the one ending in the
	 * version, whatever the language). No such entry: at the end of the line.
	 */
	function woa_release_check_row_meta( $meta, $file, $plugin_data = array() ) {
		try {
			$p = woa_release_check_plugin_seal( $file, $plugin_data );
			if ( ! $p || ! is_array( $meta ) ) {
				return $meta;
			}
			$html = woa_release_check_seal_html( $p['seal'] );
			$at   = null;
			foreach ( $meta as $i => $entry ) {
				if ( '' !== $p['version'] && is_string( $entry ) && preg_match( '/(^|\s)' . preg_quote( $p['version'], '/' ) . '$/', trim( strip_tags( $entry ) ) ) ) {
					$at = $i;
					break;
				}
			}
			if ( null === $at ) {
				$meta[] = $html;
			} else {
				$meta[ $at ] .= ' ' . $html;
			}
		} catch ( Throwable $e ) {
			return $meta;
		}
		return $meta;
	}

	/** Plugins list: a changed copy is named in WordPress's own notice row under the plugin. */
	function woa_release_check_row_notice( $file, $plugin_data = array() ) {
		try {
			$p = woa_release_check_plugin_seal( $file, $plugin_data );
			if ( ! $p || 'changed' !== $p['seal']['state'] ) {
				return;
			}
			$table  = isset( $GLOBALS['wp_list_table'] ) && is_object( $GLOBALS['wp_list_table'] ) && method_exists( $GLOBALS['wp_list_table'], 'get_column_count' ) ? $GLOBALS['wp_list_table'] : null;
			$cols   = $table ? (int) $table->get_column_count() : 4;
			$active = function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ? 'active' : 'inactive';
			// Not WordPress's update-message: that class brings the update icon, and its update scripts write into it.
			// data-plugin as on WordPress's own notice row, so deleting the plugin from this screen removes this row too.
			echo '<tr class="plugin-update-tr ' . esc_attr( $active ) . ' woa-seal-tr" data-slug="' . esc_attr( $p['slug'] ) . '" data-plugin="' . esc_attr( $file ) . '"><td colspan="' . esc_attr( (string) $cols ) . '" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>' . woa_release_check_notice_html( $p['seal']['reason'] ) . '</p></div></td></tr>';
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * The mark's style. a.woa-seal:focus undoes the admin's square focus ring on links (a:focus), which would sit inside
	 * the mark's own round one. The :has() rule joins a plugin row to the notice under it, as WordPress does for its
	 * update notice; a browser without :has() drops that one rule and shows a line between them. On phones the notice
	 * sits flush left, as WordPress's own does there.
	 */
	function woa_release_check_style() {
		return '<style>.woa-seal{position:relative;display:inline-flex;vertical-align:-4px;margin-inline-start:2px;border-radius:50%;color:var(--wp-admin-theme-color,#2271b1)}'
			. '.woa-seal.is-changed{color:#8a5d00}.woa-seal.is-none{color:#757575}.woa-seal svg{display:block}'
			. 'a.woa-seal:focus{border-radius:50%;box-shadow:none}'
			. '.woa-seal:focus-visible{outline:2px solid var(--wp-admin-theme-color,#2271b1);outline-offset:2px}'
			. '.plugins tr:has(+ tr.woa-seal-tr) th,.plugins tr:has(+ tr.woa-seal-tr) td{box-shadow:none}'
			. '@media screen and (max-width:782px){.plugins .plugin-update-tr.woa-seal-tr .notice{margin-left:0}}'
			. '.woa-seal-tip{position:absolute;bottom:calc(100% + 8px);left:50%;transform:translateX(-50%);background:#1e1e1e;color:#fff;font-size:13px;font-weight:400;line-height:1.4;padding:4px 8px;border-radius:2px;white-space:nowrap;opacity:0;pointer-events:none;z-index:5}'
			. '.woa-seal:hover .woa-seal-tip,.woa-seal:focus-visible .woa-seal-tip{opacity:1}</style>';
	}

	/**
	 * Plugins list: the mark's style, in the page head so its tooltip never shows unstyled. After an update from this
	 * screen, WordPress writes the new version into the row without a reload, so the script turns that plugin's mark
	 * back to not checked yet and takes its notice away: the new copy hasn't been checked.
	 */
	function woa_release_check_plugins_head() {
		try {
			if ( woa_release_check_has( 'plugin' ) && function_exists( 'current_user_can' ) && current_user_can( 'update_plugins' ) ) {
				echo woa_release_check_style() . '<script>(function (none) { if (!window.jQuery) { return; } jQuery(document).on("wp-plugin-update-success", function (e, r) { var p = r && r.plugin; document.querySelectorAll("tr[data-plugin]").forEach(function (row) { if (!p || row.getAttribute("data-plugin") !== p) { return; } var m = row.querySelector(".woa-seal"); if (row.classList.contains("woa-seal-tr")) { row.parentNode.removeChild(row); } else if (m) { m.outerHTML = none; } }); }); })(' . wp_json_encode( woa_release_check_seal_html( array( 'state' => 'none' ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ');</script>';
			}
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Themes screen: places the mark right after the version in a registered theme's details view. After an update
	 * from this screen the view shows the new version without a reload, so that theme's mark turns to not checked yet.
	 */
	function woa_release_check_themes_footer() {
		try {
			if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_themes' ) ) {
				return;
			}
			$themes = array();
			$keys   = isset( $GLOBALS['woa_release_check_pins'] ) && is_array( $GLOBALS['woa_release_check_pins'] ) ? array_keys( $GLOBALS['woa_release_check_pins'] ) : array();
			foreach ( $keys as $key ) {
				if ( 0 !== strpos( $key, 'theme/' ) ) {
					continue;
				}
				$theme    = wp_get_theme( substr( $key, 6 ) );
				$themes[] = array(
					'slug' => substr( $key, 6 ),
					'name' => (string) $theme->get( 'Name' ),
					'html' => woa_release_check_seal_html( woa_release_check_seal_state( $key, (string) $theme->get( 'Version' ) ) ),
				);
			}
			if ( ! $themes ) {
				return;
			}
			echo woa_release_check_style() . '<script>(function (t, none) { function put() { var o = document.querySelector(".theme-overlay .theme-wrap"), h = o && o.querySelector(".theme-name"), name = h && h.firstChild ? h.firstChild.textContent.trim() : ""; if (!h || o.querySelector(".woa-seal")) { return; } t.forEach(function (x) { if (x.name === name) { (h.querySelector(".theme-version") || h).insertAdjacentHTML("beforeend", " " + x.html); } }); } put(); new MutationObserver(put).observe(document.body, { childList: true, subtree: true }); if (window.jQuery) { jQuery(document).on("wp-theme-update-success", function (e, r) { var s = document.querySelector(".theme-overlay .woa-seal"); t.forEach(function (x) { if (r && x.slug === r.slug) { x.html = none; } }); if (s) { s.parentNode.removeChild(s); } put(); }); } })(' . wp_json_encode( $themes, JSON_HEX_TAG | JSON_HEX_AMP ) . ', ' . wp_json_encode( woa_release_check_seal_html( array( 'state' => 'none' ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ');</script>';
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * A registered package's installed version and its seal, for a page that shows them, or null: not a type, not
	 * registered, or this user can't update that kind of package.
	 */
	function woa_release_check_own( $type, $slug ) {
		$type = (string) $type;
		$slug = (string) $slug;
		$key  = $type . '/' . $slug;
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $slug || ! isset( $GLOBALS['woa_release_check_pins'][ $key ] ) ) {
			return null;
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			return null;
		}
		$which   = array( 'type' => $type, 'slug' => $slug, 'key' => $key, 'file' => '' );
		$version = woa_release_check_dir_version( $which, woa_release_check_dir( $which ) );
		return array( 'version' => $version, 'seal' => woa_release_check_seal_state( $key, $version ) );
	}

	/**
	 * The installed copy's mark, for a page the package adds itself (a theme's docs page, a plugin's settings page),
	 * placed right after its version: the same mark as on the Plugins and Themes screens, with the mark's style the first
	 * time on a page. '' when the package didn't register this check, or this user can't update that kind of package.
	 */
	function woa_release_check_mark( $type, $slug ) {
		try {
			$own = woa_release_check_own( $type, $slug );
			if ( ! $own ) {
				return '';
			}
			$html = woa_release_check_seal_html( $own['seal'] );
			if ( empty( $GLOBALS['woa_release_check_styled'] ) ) {
				$GLOBALS['woa_release_check_styled'] = true;
				$html                                = woa_release_check_style() . $html;
			}
			return $html;
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/* ------------------------------------------------------------ how to verify, on the site */

	/**
	 * The steps to check the installed copy's certificate by hand, as HTML: the certificate's address as a link, then
	 * three checks (where it loads from, the version, the fingerprint: the first and last 8 characters of the hash the
	 * site checked). '' when there is no certificate to check (not checked yet), the package didn't register this check,
	 * or this user can't update it; a changed copy gets them too, since its certificate exists. Only tags and attributes
	 * WordPress keeps in a plugin's View details, which runs every section through wp_kses (rel goes there): the long
	 * address wraps by WordPress's own word-wrap-break-word class, since no style survives there.
	 */
	function woa_release_check_verify( $type, $slug ) {
		try {
			$own = woa_release_check_own( $type, $slug );
			if ( ! $own || ! in_array( $own['seal']['state'], array( 'signed', 'changed' ), true ) ) {
				return '';
			}
			$w     = woa_release_check_words();
			$hash  = $own['seal']['hash'];
			$url   = woa_release_check_cert_url( $hash );
			$link  = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"><span class="word-wrap-break-word">' . esc_html( $url ) . '</span><span class="screen-reader-text"> ' . esc_html( $w['seal_new_tab'] ) . '</span></a>';
			$print = substr( $hash, 0, 8 ) . "\u{2026}" . substr( $hash, -8 );
			return '<p>' . str_replace( '{url}', $link, esc_html( $w['verify_lead'] ) ) . '</p><ol>'
				. '<li>' . esc_html( $w['verify_check_1'] ) . '</li>'
				. '<li>' . str_replace( '{version}', esc_html( $own['version'] ), esc_html( $w['verify_check_2'] ) ) . '</li>'
				. '<li>' . str_replace( '{fingerprint}', esc_html( $print ), esc_html( $w['verify_check_3'] ) ) . '</li></ol>';
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/** The end of the ids a package's steps and their button carry on its own page: letters, digits, - and _ only. */
	function woa_release_check_verify_id( $type, $slug ) {
		return preg_replace( '/[^A-Za-z0-9_-]/', '-', (string) $type . '-' . (string) $slug );
	}

	/**
	 * The steps' style on a package's own page: the button is WordPress's link-style button, 8px after the seal; the
	 * steps sit under the version line in its grey, a size smaller.
	 */
	function woa_release_check_verify_style() {
		return '<style>.wp-core-ui .button-link.woa-verify-toggle{margin-inline-start:8px;font:inherit;vertical-align:baseline}'
			. '.woa-verify-toggle[hidden],.woa-verify[hidden]{display:none}'
			. '.woa-verify{margin:12px 0 0;font-size:13px;line-height:1.5;color:#646970}.woa-verify p{margin:0;font-size:inherit;line-height:inherit}'
			. '.woa-verify ol{margin:4px 0 0 20px;padding:0}.woa-verify li{margin:2px 0 0}.woa-verify a,.woa-verify .word-wrap-break-word{overflow-wrap:anywhere}</style>';
	}

	/** The style, the first time the button or the steps go on a page. */
	function woa_release_check_verify_styled() {
		if ( ! empty( $GLOBALS['woa_release_check_verify_styled'] ) ) {
			return '';
		}
		$GLOBALS['woa_release_check_verify_styled'] = true;
		return woa_release_check_verify_style();
	}

	/**
	 * A package's own page (a theme's docs page): the button that opens the steps, for right after the seal. It ships
	 * hidden and the steps' script shows it, so a page without scripts shows the steps and no button that does nothing.
	 * '' whenever woa_release_check_verify() is.
	 */
	function woa_release_check_verify_button( $type, $slug ) {
		try {
			if ( '' === woa_release_check_verify( $type, $slug ) ) {
				return '';
			}
			$id = woa_release_check_verify_id( $type, $slug );
			$w  = woa_release_check_words();
			return woa_release_check_verify_styled() . '<button type="button" class="button-link woa-verify-toggle" id="woa-verify-btn-' . esc_attr( $id ) . '" aria-controls="woa-verify-' . esc_attr( $id ) . '" aria-expanded="true" hidden>' . esc_html( $w['verify_toggle'] ) . '</button>';
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/**
	 * A package's own page: the steps, for under the version line, then a small script that shows the button and closes
	 * the steps until it is pressed. '' whenever woa_release_check_verify() is.
	 */
	function woa_release_check_verify_panel( $type, $slug ) {
		try {
			$steps = woa_release_check_verify( $type, $slug );
			if ( '' === $steps ) {
				return '';
			}
			$id   = woa_release_check_verify_id( $type, $slug );
			$b    = wp_json_encode( 'woa-verify-btn-' . $id, JSON_HEX_TAG | JSON_HEX_AMP );
			$p    = wp_json_encode( 'woa-verify-' . $id, JSON_HEX_TAG | JSON_HEX_AMP );
			$open = '(function (b, p) { if (!b || !p) { return; } b.hidden = false; b.setAttribute("aria-expanded", "false"); p.hidden = true; b.addEventListener("click", function () { var o = b.getAttribute("aria-expanded") !== "true"; b.setAttribute("aria-expanded", o ? "true" : "false"); p.hidden = !o; }); })';
			return woa_release_check_verify_styled() . '<div class="woa-verify" id="woa-verify-' . esc_attr( $id ) . '">' . $steps . '</div><script>' . $open . '(document.getElementById(' . $b . '), document.getElementById(' . $p . '));</script>';
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/**
	 * Plugins: the steps as a Verify tab in WordPress's details window (View details) of a registered plugin with a
	 * certificate, after the sections the update server sends. WordPress titles a tab from its key: 'verify' reads
	 * "Verify" (verify_tab).
	 */
	function woa_release_check_plugins_api( $res, $action = '', $args = null ) {
		try {
			if ( 'plugin_information' !== $action || ! is_object( $res ) || is_wp_error( $res ) || ! is_object( $args ) || ! isset( $args->slug ) || ! is_string( $args->slug ) ) {
				return $res;
			}
			$steps = woa_release_check_verify( 'plugin', $args->slug );
			if ( '' !== $steps ) {
				$sections           = isset( $res->sections ) ? (array) $res->sections : array();
				$sections['verify'] = $steps;
				$res->sections      = $sections;
			}
		} catch ( Throwable $e ) {
			return $res;
		}
		return $res;
	}
}

// The root public keys this package trusts (base64), and how many of them must sign each list of signers.
return function ( $type, $slug ) {
	woa_release_check(
		$type,
		$slug,
		array(
			'roots'     => array(
				'1KCp8qcGthJm83O0b3TP/JXisjmLRKT2XpkRAeZbJAs=',
				'rHquoHIhVpBgsHyN230lcWJJVHmBSbjRNRgz1GKRqxk=',
				'5i83wSXrgYwYNTH1eWhUAokBPmNUyN7btiIXMLUpJx0=',
			),
			'threshold' => 2,
		),
		dirname( __DIR__ )
	);
};
