<?php
/**
 * Signs a self-hosted release zip for UpdateChecker::check_download().
 *
 * Usage: RELEASE_SIGNING_KEY=<base64 Ed25519 secret key> php bin/sign-release.php <zip> <UpdateChecker.php>
 *
 * The second argument is UpdateChecker.php as shipped in that zip: the script refuses to sign unless its PUBLIC_KEY
 * is the public half of the signing key, so a release can never carry a key that rejects its own signature.
 * Writes <zip>.sig (base64 of the detached signature) and verifies it.
 *
 * A key pair for a new release key: php -r '$k = sodium_crypto_sign_keypair();
 * echo base64_encode(sodium_crypto_sign_secretkey($k)), "\n", base64_encode(sodium_crypto_sign_publickey($k)), "\n";'
 *
 * @package Pixalink\Loyalty
 */

// phpcs:disable -- Release tooling, not shipped in the plugin.

declare( strict_types=1 );

if ( 3 !== $argc ) {
	fwrite( STDERR, "Usage: RELEASE_SIGNING_KEY=... php bin/sign-release.php <zip> <UpdateChecker.php>\n" );
	exit( 2 );
}

[ , $zip, $checker ] = $argv;

$secret = base64_decode( (string) getenv( 'RELEASE_SIGNING_KEY' ), true );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "RELEASE_SIGNING_KEY is missing or is not a base64 Ed25519 secret key.\n" );
	exit( 1 );
}

$public = base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
$source = (string) file_get_contents( $checker );
if ( 1 !== preg_match( "/const PUBLIC_KEY = '([^']*)';/", $source, $match ) || $match[1] !== $public ) {
	fwrite( STDERR, "UpdateChecker::PUBLIC_KEY in the zip is not the public half of RELEASE_SIGNING_KEY ($public).\n" );
	exit( 1 );
}

$bytes = file_get_contents( $zip );
if ( false === $bytes || '' === $bytes ) {
	fwrite( STDERR, "Cannot read $zip.\n" );
	exit( 1 );
}

$signature = sodium_crypto_sign_detached( $bytes, $secret );
if ( ! sodium_crypto_sign_verify_detached( $signature, $bytes, base64_decode( $public ) ) ) {
	fwrite( STDERR, "The signature does not verify.\n" );
	exit( 1 );
}

file_put_contents( $zip . '.sig', base64_encode( $signature ) . "\n" );
echo 'Signed ' . basename( $zip ) . "\n";
