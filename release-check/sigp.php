<?php
/**
 * Checks a passkey-signed release of a theme or plugin before WordPress installs it, PHP 7.4 to 8.x.
 * No WordPress calls and no network: the caller fetches the bundle and holds the pinned root keys.
 *
 * Bundle (everything a site fetches for one release):
 *   keylist       base64 of the key list's exact bytes (JSON), signed by enough of the pinned roots
 *   keylist_sigs  base64 Ed25519 signatures over those bytes, one from each root that signed (others are ignored)
 *   batch         base64 of the batch's exact bytes (JSON): releases with each manifest's SHA-256
 *   assertion     the passkey's WebAuthn assertion over SHA-256(batch), base64url parts
 *   manifest      base64 of this release's manifest bytes (JSON, manifest format 1)
 * Sites hash bytes as received and parse them after, so no canonical JSON is needed on a site.
 *
 * First hook (upgrader_pre_download): sigp_verify_release(). Second hook (upgrader_source_selection):
 * sigp_check_unpacked(). Each returns true or the accepted manifest, or a refusal reason. A reason can be shown to a
 * site admin as it is: plain words, no links, no key material, and nothing quoted from a file not yet checked.
 */

function sigp_b64url_decode( $s ) {
	$s   = strtr( (string) $s, '-_', '+/' );
	$pad = strlen( $s ) % 4;
	if ( $pad ) {
		$s .= str_repeat( '=', 4 - $pad );
	}
	$out = base64_decode( $s, true );
	return false === $out ? '' : $out;
}

function sigp_b64url_encode( $bin ) {
	return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
}

/**
 * The key list if $threshold of the pinned roots signed it (every root when no threshold is given) and it isn't older
 * than one this site has seen; else a reason. The threshold is pinned beside the roots, never read from a key list, and
 * is at least two: a single root that leaked could otherwise sign a list with a huge version, and every later list,
 * including the one carrying a release that pins new roots, would be refused as older. A root counts once, however
 * often it is pinned or has signed.
 */
function sigp_check_keylist( $keylist_b64, array $sigs, array $roots, $min_version, $threshold = null ) {
	$bytes = base64_decode( (string) $keylist_b64, true );
	if ( false === $bytes ) {
		return 'The list of trusted signers is damaged.';
	}
	$pinned = array();
	foreach ( $roots as $root_b64 ) {
		$root = base64_decode( (string) $root_b64, true );
		if ( false === $root || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $root ) ) {
			return 'The keys this site trusts are set up wrong.';
		}
		$pinned[ bin2hex( $root ) ] = $root;
	}
	$need = null === $threshold ? count( $pinned ) : $threshold;
	if ( ! is_int( $need ) || $need < 2 || $need > count( $pinned ) ) {
		return 'The keys this site trusts are set up wrong.';
	}
	$signed = 0;
	foreach ( $pinned as $root ) {
		if ( $signed >= $need ) {
			break;
		}
		foreach ( $sigs as $sig_b64 ) {
			$sig = base64_decode( (string) $sig_b64, true );
			if ( false !== $sig && SODIUM_CRYPTO_SIGN_BYTES === strlen( $sig ) && sodium_crypto_sign_verify_detached( $sig, $bytes, $root ) ) {
				++$signed;
				break;
			}
		}
	}
	if ( $signed < $need ) {
		return "The list of trusted signers isn't signed by enough of the keys this site trusts.";
	}
	$list = json_decode( $bytes, true );
	// A version past 2^53 - 1 either way is refused, so PHP and the signing service's JavaScript read it the same.
	if ( ! is_array( $list ) || ! isset( $list['version'], $list['signers'] ) || ! is_int( $list['version'] ) || abs( $list['version'] ) > 9007199254740991 || ! is_array( $list['signers'] ) ) {
		return 'The list of trusted signers is damaged.';
	}
	if ( $list['version'] < $min_version ) {
		return 'The list of trusted signers is older than one this site has already seen.';
	}
	return $list;
}

/** True if the WebAuthn assertion is this signer's signature over $challenge; else a reason. */
function sigp_check_assertion( array $signer, array $a, $challenge ) {
	$auth = sigp_b64url_decode( isset( $a['authenticator_data'] ) ? $a['authenticator_data'] : '' );
	$cdj  = sigp_b64url_decode( isset( $a['client_data_json'] ) ? $a['client_data_json'] : '' );
	$sig  = sigp_b64url_decode( isset( $a['signature'] ) ? $a['signature'] : '' );
	if ( strlen( $auth ) < 37 || '' === $cdj || '' === $sig ) {
		return 'The release signature is incomplete.';
	}
	$cd = json_decode( $cdj, true );
	if ( ! is_array( $cd ) ) {
		return 'The release signature is damaged.';
	}
	if ( ! isset( $cd['type'] ) || 'webauthn.get' !== $cd['type'] ) {
		return "The release signature isn't a signing approval.";
	}
	if ( ! isset( $cd['challenge'] ) || ! is_string( $cd['challenge'] ) || ! hash_equals( sigp_b64url_encode( $challenge ), $cd['challenge'] ) ) {
		return 'The signature was made for a different set of releases.';
	}
	if ( ! isset( $cd['origin'] ) || ! is_string( $cd['origin'] ) || ! hash_equals( (string) $signer['origin'], $cd['origin'] ) ) {
		return "The signature was made on a web page this site doesn't trust.";
	}
	if ( ! empty( $cd['crossOrigin'] ) ) {
		return 'The signature was made inside a frame on another web page.';
	}
	if ( ! hash_equals( hash( 'sha256', (string) $signer['rp_id'], true ), substr( $auth, 0, 32 ) ) ) {
		return 'The signature was made for a different signing service than the one this site trusts.';
	}
	$flags = ord( $auth[32] );
	if ( ! ( $flags & 0x01 ) ) {
		return "The signature wasn't confirmed by a person at the device.";
	}
	if ( ! ( $flags & 0x04 ) ) {
		return "The signer wasn't verified (Touch ID or a PIN) when signing.";
	}
	// Bytes 33 to 36 are the signature counter. Not checked: synced passkeys send 0, and sites share no state to compare it with.
	$signed = $auth . hash( 'sha256', $cdj, true );
	$key    = base64_decode( (string) $signer['public_key'], true );
	if ( false === $key ) {
		return "A trusted signer's key is damaged.";
	}
	if ( -7 === $signer['alg'] ) {
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_verify' ) ) {
			return "This site's PHP is missing the OpenSSL extension, which this signature needs. Ask the web host to turn it on.";
		}
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $key ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		return 1 === openssl_verify( $signed, $sig, $pem, OPENSSL_ALGO_SHA256 ) ? true : "The release signature doesn't match.";
	}
	if ( -8 === $signer['alg'] ) {
		// An Ed25519 SubjectPublicKeyInfo is a fixed 12-byte prefix and the 32-byte key.
		if ( 44 !== strlen( $key ) || "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00" !== substr( $key, 0, 12 ) ) {
			return "A trusted signer's key is damaged.";
		}
		$ok = SODIUM_CRYPTO_SIGN_BYTES === strlen( $sig ) && sodium_crypto_sign_verify_detached( $sig, $signed, substr( $key, 12 ) );
		return $ok ? true : "The release signature doesn't match.";
	}
	return "The signature uses a method this site can't check.";
}

/**
 * The first hook's whole check (upgrader_pre_download). Returns the accepted manifest as an array, or a reason.
 * $roots: pinned root public keys (base64). $min_keylist: highest key list version this site has accepted.
 * $threshold: how many of the roots must sign a key list, pinned beside them (every root when null).
 */
function sigp_verify_release( array $bundle, array $roots, $min_keylist, $slug, $version, $installed, $threshold = null ) {
	$list = sigp_check_keylist( isset( $bundle['keylist'] ) ? $bundle['keylist'] : '', isset( $bundle['keylist_sigs'] ) ? (array) $bundle['keylist_sigs'] : array(), $roots, $min_keylist, $threshold );
	if ( is_string( $list ) ) {
		return $list;
	}
	$a      = isset( $bundle['assertion'] ) && is_array( $bundle['assertion'] ) ? $bundle['assertion'] : array();
	$cred   = isset( $a['credential_id'] ) ? (string) $a['credential_id'] : '';
	$signer = null;
	foreach ( $list['signers'] as $s ) {
		if ( is_array( $s ) && isset( $s['id'], $s['alg'], $s['public_key'], $s['origin'], $s['rp_id'], $s['slugs'] ) && hash_equals( (string) $s['id'], $cred ) ) {
			$signer = $s;
			break;
		}
	}
	if ( null === $signer ) {
		return "The release was signed by someone who isn't on the list of trusted signers.";
	}
	if ( ! in_array( '*', (array) $signer['slugs'], true ) && ! in_array( $slug, (array) $signer['slugs'], true ) ) {
		return "The signer isn't allowed to sign this plugin or theme.";
	}
	$batch = base64_decode( isset( $bundle['batch'] ) ? (string) $bundle['batch'] : '', true );
	if ( false === $batch ) {
		return 'The set of signed releases is damaged.';
	}
	$ok = sigp_check_assertion( $signer, $a, hash( 'sha256', $batch, true ) );
	if ( true !== $ok ) {
		return $ok;
	}
	$manifest = base64_decode( isset( $bundle['manifest'] ) ? (string) $bundle['manifest'] : '', true );
	return sigp_accept_manifest( $batch, false === $manifest ? '' : $manifest, $slug, $version, $installed );
}

/** This release's entry in the batch bytes (exactly one, format 1), or a reason. */
function sigp_find_release( $batch, $slug, $version ) {
	$b = json_decode( (string) $batch, true );
	if ( ! is_array( $b ) || ! isset( $b['format'], $b['releases'] ) || ! is_array( $b['releases'] ) ) {
		return 'The set of signed releases is damaged.';
	}
	if ( 1 !== $b['format'] ) {
		return "The set of signed releases is in a format this site doesn't know.";
	}
	$hits = array();
	foreach ( $b['releases'] as $r ) {
		if ( is_array( $r ) && isset( $r['slug'], $r['version'], $r['manifest_sha256'] ) && $r['slug'] === $slug && $r['version'] === $version ) {
			$hits[] = $r;
		}
	}
	if ( 1 !== count( $hits ) ) {
		return $hits ? 'This release appears twice in the signed set.' : "This release isn't among the signed releases.";
	}
	return $hits[0];
}

/** files_hash: sha256sum-style lines ("hash  path\n") sorted by path bytes, then SHA-256 of the text. */
function sigp_files_hash( array $files ) {
	usort( $files, function ( $a, $b ) {
		return strcmp( (string) $a['path'], (string) $b['path'] );
	} );
	$text = '';
	foreach ( $files as $f ) {
		$text .= $f['sha256'] . '  ' . $f['path'] . "\n";
	}
	return hash( 'sha256', $text );
}

/**
 * Everything after the signature: the signed batch names this release once, the manifest bytes are the ones it names,
 * the manifest is format 1 and agrees with its own files_hash, and the release is newer than the installed version.
 * Returns the manifest as an array, or a reason.
 */
function sigp_accept_manifest( $batch, $manifest, $slug, $version, $installed ) {
	$entry = sigp_find_release( $batch, $slug, $version );
	if ( is_string( $entry ) ) {
		return $entry;
	}
	if ( ! hash_equals( (string) $entry['manifest_sha256'], hash( 'sha256', (string) $manifest ) ) ) {
		return "The release's file list isn't the one that was signed.";
	}
	$m = json_decode( (string) $manifest, true );
	if ( ! is_array( $m ) || ! isset( $m['format'] ) ) {
		return "The release's file list is damaged.";
	}
	if ( 1 !== $m['format'] ) {
		return "The release's file list is in a format this site doesn't know.";
	}
	if ( ! isset( $m['slug'], $m['version'], $m['main'], $m['files_hash'], $m['files'] ) || ! is_array( $m['files'] ) || ! is_string( $m['files_hash'] ) ) {
		return "The release's file list is damaged.";
	}
	foreach ( $m['files'] as $f ) {
		if ( ! is_array( $f ) || ! isset( $f['path'], $f['size'], $f['sha256'] ) ) {
			return "The release's file list is damaged.";
		}
	}
	if ( ! hash_equals( sigp_files_hash( $m['files'] ), $m['files_hash'] ) ) {
		return "The release's file list doesn't match its own checksum.";
	}
	if ( $m['slug'] !== $slug || $m['version'] !== $version ) {
		return 'The signed release is for a different plugin, theme or version.';
	}
	if ( version_compare( $version, (string) $installed, '<=' ) ) {
		return 'The signed release is not newer than the installed version.';
	}
	return $m;
}

/** The unpacked folder holds exactly the manifest's files: nothing extra, nothing missing, no links. */
function sigp_check_files( $dir, array $manifest ) {
	$want = array();
	foreach ( $manifest['files'] as $f ) {
		if ( ! is_array( $f ) || ! isset( $f['path'], $f['size'], $f['sha256'] ) || isset( $want[ $f['path'] ] ) ) {
			return "The release's file list is damaged.";
		}
		$want[ (string) $f['path'] ] = $f;
	}
	$base = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR;
	$seen = 0;
	$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $it as $f ) {
		$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) ) );
		if ( $f->isLink() ) {
			return 'The update contains a link where a file should be.';
		}
		if ( ! $f->isFile() ) {
			continue;
		}
		// Names of files the manifest doesn't list come from the unchecked package, so they never go into the reason.
		if ( ! isset( $want[ $rel ] ) ) {
			return "The update contains a file that isn't in the signed release.";
		}
		if ( (int) $want[ $rel ]['size'] !== $f->getSize() || ! hash_equals( (string) $want[ $rel ]['sha256'], hash_file( 'sha256', $f->getPathname() ) ) ) {
			return "The file $rel doesn't match the signed release.";
		}
		++$seen;
	}
	return count( $want ) === $seen ? true : 'The update is missing files from the signed release.';
}

/** The main file's Version header, read like WordPress's get_file_data(), equals the manifest's version. */
function sigp_check_version_header( $dir, array $manifest ) {
	$file = rtrim( $dir, '/\\' ) . '/' . $manifest['main'];
	$head = is_file( $file ) ? (string) file_get_contents( $file, false, null, 0, 8192 ) : '';
	$head = str_replace( "\r", "\n", $head );
	$said = '';
	if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*Version:(.*)$/mi', $head, $m ) ) {
		$said = trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
	}
	// What the file says is never quoted: it comes from the package being checked.
	return $said === $manifest['version'] ? true : "The main file's version doesn't match the signed version {$manifest['version']}.";
}

/** The second hook's whole check (upgrader_source_selection), against the manifest the first hook accepted. */
function sigp_check_unpacked( $dir, array $manifest ) {
	$ok = sigp_check_files( $dir, $manifest );
	return true === $ok ? sigp_check_version_header( $dir, $manifest ) : $ok;
}
