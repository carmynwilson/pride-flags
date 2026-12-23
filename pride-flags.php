<?php
/**
 * Pride Flags
 *
 * @package   pride_flags
 * @copyright Copyright (C) 2026, Carmyn Wilson
 * @license   http://www.gnu.org/licenses/gpl-3.0.html GNU General Public License, version 3 or higher
 *
 * @wordpress-plugin
 * Plugin Name: Pride Flags
 * Version:     1.1.6
 * Plugin URI:  https://carmyn.me/?pride-flags
 * Description: A simple [pride flag=""] shortcode that renders pride & identity flags. Defaults to the Progress Pride flag. Includes a built-in flag library reference in the dashboard.
 * Author:      Carmyn Wilson
 * Author URI:  https://carmyn.me
 * Text Domain: pride-flags
 * License:     GPL v3
 * Requires at least: 6.0.0
 * Requires PHP: 8.0
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define constants
define( 'PRIDE_FLAGS_VERSION', '1.1.6' );
define( 'PRIDE_FLAGS_PATH', plugin_dir_path( __FILE__ ) );
define( 'PRIDE_FLAGS_URL', plugin_dir_url( __FILE__ ) );

// Do the plugin stuff
require_once PRIDE_FLAGS_PATH . 'inc/registry.php';
require_once PRIDE_FLAGS_PATH . 'inc/shortcode.php';
require_once PRIDE_FLAGS_PATH . 'inc/admin-library.php';

/**
 * Front-end styles for the [pride] shortcode. Registered always,
 * enqueued on demand by the shortcode so we never load CSS on pages
 * that don't use a flag.
 */
function pride_flags_register_assets() {
	wp_register_style(
		'pride-flags',
		PRIDE_FLAGS_URL . 'assets/css/pride-flags.css',
		[],
		PRIDE_FLAGS_VERSION
	);
}
add_action( 'wp_enqueue_scripts', 'pride_flags_register_assets' );

require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';

// Plugin updates from update.wizardofads.dev.
if ( ! function_exists( 'woa_updates_request' ) ) {
	function woa_updates_request( $args, $url ) {
		if ( 0 === strpos( $url, 'https://update.wizardofads.dev/' ) && is_array( $args['headers'] ?? array() ) ) {
			$args['redirection'] = 0;
			$args['headers']['X-Update-Site-Title'] = rawurlencode( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
			$key = get_option( 'woa_update_key' );
			if ( $key ) {
				$args['headers']['X-Update-Key'] = $key;
			} else {
				$pair = get_option( 'woa_update_pair' );
				if ( ! $pair ) {
					global $wpdb;
					$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('woa_update_pair', %s, 'no')", wp_generate_password( 40, false, false ) ) );
					wp_cache_delete( 'notoptions', 'options' );
					$pair = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'woa_update_pair'" );
				}
				if ( $pair ) {
					$args['headers']['X-Update-Pair'] = $pair;
				}
			}
		}
		return $args;
	}
	add_filter( 'http_request_args', 'woa_updates_request', 10, 2 );

	function woa_updates_response( $response, $args, $url ) {
		if ( 0 === strpos( $url, 'https://update.wizardofads.dev/' ) && ! is_wp_error( $response ) && ! get_option( 'woa_update_key' ) ) {
			$key = wp_remote_retrieve_header( $response, 'x-update-key-issued' );
			if ( is_string( $key ) && preg_match( '/^[a-z0-9][a-z0-9-]{0,62}\.[A-Za-z0-9_-]{43}$/', $key ) ) {
				update_option( 'woa_update_key', $key, false );
				delete_option( 'woa_update_pair' );
			}
		}
		return $response;
	}
	add_filter( 'http_response', 'woa_updates_response', 10, 3 );
}
if ( ! function_exists( 'woa_updates_new_key' ) ) {
	function woa_updates_new_key( $response, $args, $url ) {
		if ( 0 === strpos( $url, 'https://update.wizardofads.dev/' ) && ! is_wp_error( $response ) && get_option( 'woa_update_key' ) ) {
			$key = wp_remote_retrieve_header( $response, 'x-update-key-issued' );
			if ( is_string( $key ) && preg_match( '/^[a-z0-9][a-z0-9-]{0,62}\.[A-Za-z0-9_-]{43}$/', $key ) ) {
				update_option( 'woa_update_key', $key, false );
			}
		}
		return $response;
	}
	add_filter( 'http_response', 'woa_updates_new_key', 10, 3 );
}
if ( ! function_exists( 'woa_updates_wait' ) ) {
	function woa_updates_wait( $response, $args, $url ) {
		if ( is_wp_error( $response ) || ! preg_match( '#^https://update\.wizardofads\.dev/v1/(plugin|theme)/([A-Za-z0-9._-]+)/info\.json#', $url, $m ) ) {
			return $response;
		}
		$why  = wp_remote_retrieve_header( $response, 'x-update-wait' );
		$was  = get_option( 'woa_updates_wait', array() );
		$wait = is_array( $was ) ? $was : array();
		if ( in_array( $why, array( 'approval', 'full', 'domain' ), true ) ) {
			$wait[ $m[1] . '/' . $m[2] ] = $why;
		} else {
			unset( $wait[ $m[1] . '/' . $m[2] ] );
		}
		if ( $wait !== $was ) {
			update_option( 'woa_updates_wait', $wait, false );
		}
		return $response;
	}
	add_filter( 'http_response', 'woa_updates_wait', 10, 3 );

	function woa_updates_wait_notice( $why, $name ) {
		$text = array(
			'approval' => '%s is waiting for license approval, so it can\'t check for updates yet. Just approved? Reload this page in a minute.',
			'full'     => "%s isn't receiving updates yet. Too many sites are already waiting for license approval, so this one couldn't join the line. It will try again on its next check.",
			'domain'   => "%s isn't licensed to this domain (yet). It's waiting for license approval.",
		);
		if ( ! is_string( $why ) || ! isset( $text[ $why ] ) ) {
			return '';
		}
		return '<div class="notice inline notice-warning notice-alt woa-updates-wait"><p>' . esc_html( sprintf( $text[ $why ], $name ) ) . '</p></div>';
	}

	function woa_updates_wait_row( $file, $data ) {
		$wait   = get_option( 'woa_updates_wait', array() );
		$key    = 'plugin/' . dirname( $file );
		$notice = is_array( $wait ) && isset( $wait[ $key ] ) ? woa_updates_wait_notice( $wait[ $key ], $data['Name'] ) : '';
		if ( '' === $notice || false === strpos( $file, '/' ) ) {
			return;
		}
		$table = _get_list_table( 'WP_Plugins_List_Table', array( 'screen' => get_current_screen() ) );
		printf(
			'<tr class="plugin-update-tr%s"><td colspan="%d" class="plugin-update colspanchange">%s</td></tr>',
			is_plugin_active( $file ) ? ' active' : '',
			(int) $table->get_column_count(),
			$notice
		);
	}
	add_action( 'after_plugin_row', 'woa_updates_wait_row', 10, 2 );

	function woa_updates_wait_themes() {
		$wait  = get_option( 'woa_updates_wait', array() );
		$cards = array();
		foreach ( is_array( $wait ) ? $wait : array() as $key => $why ) {
			$theme = 0 === strpos( $key, 'theme/' ) ? wp_get_theme( substr( $key, 6 ) ) : null;
			if ( $theme && $theme->exists() ) {
				$cards[ substr( $key, 6 ) ] = woa_updates_wait_notice( $why, $theme->get( 'Name' ) );
			}
		}
		if ( array_filter( $cards ) ) {
			echo '<script>(function (c) { function put() { for (var s in c) { var t = document.querySelector(\'.theme[data-slug="\' + s + \'"]\'); if (c[s] && t && !t.querySelector(".woa-updates-wait")) { t.insertAdjacentHTML("afterbegin", c[s]); } } } put(); new MutationObserver(put).observe(document.body, { childList: true, subtree: true }); })(' . wp_json_encode( $cards ) . ');</script>';
		}
	}
	add_action( 'admin_footer-themes.php', 'woa_updates_wait_themes' );
}
if ( ! function_exists( 'woa_updates_ask_soon' ) ) {
	function woa_updates_ask_soon( $checker, $slug ) {
		add_action( 'admin_init', function () use ( $checker, $slug ) {
			if ( wp_doing_ajax() || get_option( 'woa_update_key' ) || get_transient( 'woa_update_asked_' . $slug ) || ! current_user_can( 'manage_options' ) ) {
				return;
			}
			set_transient( 'woa_update_asked_' . $slug, 1, 10 * MINUTE_IN_SECONDS );
			$checker->checkForUpdates();
		} );
	}
}
if ( ! function_exists( 'woa_updates_ask' ) ) {
	function woa_updates_ask( $checker, $slug ) {
		add_action( 'admin_init', function () use ( $checker, $slug ) {
			if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$wait    = get_option( 'woa_updates_wait', array() );
			$url     = isset( $checker->metadataUrl ) ? (string) $checker->metadataUrl : '';
			$waiting = preg_match( '#/v1/(plugin|theme)/([A-Za-z0-9._-]+)/info\.json#', $url, $m ) && is_array( $wait ) && isset( $wait[ $m[1] . '/' . $m[2] ] );
			if ( $waiting && in_array( $GLOBALS['pagenow'] ?? '', array( 'plugins.php', 'themes.php', 'update-core.php' ), true ) ) {
				if ( get_transient( 'woa_update_reask_' . $slug ) ) {
					return;
				}
			} elseif ( get_option( 'woa_update_key' ) || get_transient( 'woa_update_asked_' . $slug ) ) {
				return;
			}
			set_transient( 'woa_update_reask_' . $slug, 1, MINUTE_IN_SECONDS );
			set_transient( 'woa_update_asked_' . $slug, 1, 10 * MINUTE_IN_SECONDS );
			$checker->checkForUpdates();
		} );
	}

	function woa_updates_keyed() {
		$wait = get_option( 'woa_updates_wait', array() );
		if ( is_array( $wait ) ) {
			$left = array_diff( $wait, array( 'approval', 'full' ) );
			if ( $left !== $wait ) {
				update_option( 'woa_updates_wait', $left, false );
			}
		}
	}
	add_action( 'add_option_woa_update_key', 'woa_updates_keyed' );
	add_action( 'update_option_woa_update_key', 'woa_updates_keyed' );
}

woa_updates_ask(
	\YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://update.wizardofads.dev/v1/plugin/' . basename( __DIR__ ) . '/info.json',
		__FILE__,
		basename( __DIR__ )
	),
	basename( __DIR__ )
);
if ( is_file( __DIR__ . '/release-check/release-check.php' ) ) {
	try {
		call_user_func( include __DIR__ . '/release-check/release-check.php', 'plugin', basename( __DIR__ ) );
	} catch ( Throwable $woa_release_check_error ) {
		unset( $woa_release_check_error );
	}
}
