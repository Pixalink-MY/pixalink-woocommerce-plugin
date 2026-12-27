<?php
/**
 * Self-hosted update channel (removed from WordPress.org and Marketplace builds).
 *
 * @package Pixalink\Loyalty
 */

declare( strict_types=1 );

namespace Pixalink\Loyalty\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Wires yahnis-elsts/plugin-update-checker to the plugin's public GitHub releases.
 *
 * The update is the `*-selfhosted.zip` attached to the latest release (drafts and pre-releases are skipped). A
 * release without that asset is ignored instead of falling back to GitHub's source zip, which is not installable.
 * WordPress installs the zip only after {@see UpdateChecker::check_download()} has verified its `.sig` signature.
 *
 * Only the `selfhosted` build flavour ships this directory and the library; bin/build-zip.sh deletes it for
 * the `wporg` and `marketplace` flavours, where updates come from the directory itself.
 */
final class UpdateChecker {

	public const REPOSITORY_URL = 'https://github.com/Pixalink-MY/pixalink-woocommerce-plugin/';
	public const SLUG           = 'pixalink-loyalty-for-woocommerce';
	public const ASSET_PATTERN  = '/-selfhosted\.zip$/';

	/**
	 * Base64 Ed25519 public key of the release key that signs the self-hosted zip (see .github/workflows/release.yml).
	 * Empty until the release key exists; until then every update is refused rather than installed unchecked.
	 */
	public const PUBLIC_KEY = '';

	/**
	 * The library's `Vcs\Api::REQUIRE_RELEASE_ASSETS`, spelled out because its namespace carries the library's
	 * minor version (v5p7), which a Composer update can change.
	 */
	private const REQUIRE_RELEASE_ASSETS = 2;

	/**
	 * Register the update checker when the library is bundled.
	 *
	 * @param string $plugin_file Absolute path of the main plugin file.
	 * @return void
	 */
	public static function register( string $plugin_file ): void {
		if ( ! class_exists( \YahnisElsts\PluginUpdateChecker\v5\PucFactory::class ) ) {
			return;
		}

		/**
		 * Filters the GitHub repository the self-hosted build takes its updates from (a fork or a mirror).
		 *
		 * @since 1.0.0
		 *
		 * @param string $url Repository URL.
		 */
		$url = apply_filters( 'pixalink_loyalty_update_repository_url', self::REPOSITORY_URL );

		$checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
			is_string( $url ) && '' !== $url ? $url : self::REPOSITORY_URL,
			$plugin_file,
			self::SLUG
		);

		if ( method_exists( $checker, 'getVcsApi' ) ) {
			$api = $checker->getVcsApi();
			if ( is_object( $api ) && method_exists( $api, 'enableReleaseAssets' ) ) {
				$api->enableReleaseAssets( self::ASSET_PATTERN, self::REQUIRE_RELEASE_ASSETS );
			}
		}

		$basename = plugin_basename( $plugin_file );
		add_filter(
			'upgrader_pre_download',
			static function ( $reply, $package, $upgrader = null, $hook_extra = array() ) use ( $basename ) {
				unset( $upgrader );

				return self::check_download( $reply, is_string( $package ) ? $package : '', is_array( $hook_extra ) ? $hook_extra : array(), $basename, self::PUBLIC_KEY );
			},
			PHP_INT_MAX,
			4
		);
	}

	/**
	 * `upgrader_pre_download`: download this plugin's update and hand it to WordPress only when its signature checks out.
	 *
	 * The signature is the `.sig` file next to the zip (base64 of a detached Ed25519 signature over the zip's bytes).
	 * It may come from the same place as the zip: only the release key, whose public half is {@see self::PUBLIC_KEY},
	 * can make one that verifies. Downloads of anything else are left to WordPress.
	 *
	 * @param mixed                $reply      False, or what an earlier filter returned (a downloaded file or an error).
	 * @param string               $package    Package URL.
	 * @param array<string, mixed> $hook_extra Upgrader context (`plugin`: basename of the plugin being updated).
	 * @param string               $basename   This plugin's basename.
	 * @param string               $public_key Base64 Ed25519 public key of the release key.
	 * @return mixed The verified file, a \WP_Error, or $reply untouched.
	 */
	public static function check_download( $reply, string $package, array $hook_extra, string $basename, string $public_key ) {
		if ( ( $hook_extra['plugin'] ?? null ) !== $basename || is_wp_error( $reply ) ) {
			return $reply;
		}

		$file = is_string( $reply ) && '' !== $reply ? $reply : download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		if ( self::signed( (string) $file, $package . '.sig', $public_key ) ) {
			return $file;
		}

		wp_delete_file( (string) $file );

		return new \WP_Error(
			'pixalink_loyalty_update_unsigned',
			__( 'The Pixalink Loyalty update was not installed because its signature could not be verified.', 'pixalink-loyalty-for-woocommerce' )
		);
	}

	/**
	 * Whether the file carries a valid signature from the release key.
	 *
	 * @param string $file          Downloaded zip.
	 * @param string $signature_url URL of its `.sig` file.
	 * @param string $public_key    Base64 Ed25519 public key.
	 * @return bool
	 */
	private static function signed( string $file, string $signature_url, string $public_key ): bool {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The key and signature are binary, published as text.
		$key = base64_decode( $public_key, true );
		if ( false === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
			return false;
		}

		$response = wp_safe_remote_get(
			$signature_url,
			array(
				'timeout'             => 30,
				'limit_response_size' => 1024,
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See above.
		$signature = base64_decode( trim( wp_remote_retrieve_body( $response ) ), true );
		$bytes     = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file WordPress just downloaded.
		if ( false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) || false === $bytes ) {
			return false;
		}

		return sodium_crypto_sign_verify_detached( $signature, $bytes, $key );
	}
}
