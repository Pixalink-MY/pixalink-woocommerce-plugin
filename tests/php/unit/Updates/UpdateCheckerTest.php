<?php
/**
 * Tests for UpdateChecker's download check.
 *
 * @package Pixalink\Loyalty\Tests
 */

namespace Pixalink\Loyalty\Tests\Unit\Updates;

use Brain\Monkey\Functions;
use Pixalink\Loyalty\Tests\Unit\TestCase;
use Pixalink\Loyalty\Updates\UpdateChecker;

/**
 * A self-hosted update is installed only when its zip carries a detached Ed25519 signature (the `.sig` file next to
 * the zip) made with the release key whose public half ships in the plugin. Anything else is refused before WordPress
 * unpacks it, and other plugins' downloads are left alone.
 *
 * @covers \Pixalink\Loyalty\Updates\UpdateChecker
 */
final class UpdateCheckerTest extends TestCase {

	private const BASENAME = 'pixalink-loyalty-for-woocommerce/pixalink-loyalty-for-woocommerce.php';
	private const PACKAGE  = 'https://github.com/Pixalink-MY/pixalink-woocommerce-plugin/releases/download/v9.0.0/pixalink-loyalty-for-woocommerce-9.0.0-selfhosted.zip';

	private string $secret_key;
	private string $public_key;
	private string $zip;

	/**
	 * Body served for the `.sig` URL (null: the request fails).
	 *
	 * @var string|null
	 */
	private ?string $signature_body;

	/**
	 * URLs fetched.
	 *
	 * @var list<string>
	 */
	private array $fetched = array();

	protected function set_up(): void {
		parent::set_up();

		$pair             = sodium_crypto_sign_keypair();
		$this->secret_key = sodium_crypto_sign_secretkey( $pair );
		$this->public_key = base64_encode( sodium_crypto_sign_publickey( $pair ) );
		$this->zip        = (string) tempnam( sys_get_temp_dir(), 'pxl' );
		file_put_contents( $this->zip, 'PK release bytes' );
		$this->signature_body = $this->sign( 'PK release bytes' );
		$this->fetched        = array();

		Functions\when( 'download_url' )->alias(
			function ( string $url ): string {
				$this->fetched[] = $url;

				return $this->zip;
			}
		);
		Functions\when( 'wp_safe_remote_get' )->alias(
			function ( string $url ): array {
				$this->fetched[] = $url;

				return array( 'body' => (string) $this->signature_body );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn (): int => null === $this->signature_body ? 404 : 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );
		Functions\when( 'is_wp_error' )->alias( static fn ( $thing ): bool => $thing instanceof \WP_Error );
		Functions\when( 'wp_delete_file' )->alias( static fn ( string $file ) => @unlink( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	protected function tear_down(): void {
		if ( file_exists( $this->zip ) ) {
			unlink( $this->zip );
		}

		parent::tear_down();
	}

	private function sign( string $bytes ): string {
		return base64_encode( sodium_crypto_sign_detached( $bytes, $this->secret_key ) ) . "\n";
	}

	/**
	 * Run the check as WordPress would for an update of this plugin.
	 *
	 * @param string $public_key Public key the plugin ships.
	 * @return mixed
	 */
	private function check( string $public_key ) {
		return UpdateChecker::check_download( false, self::PACKAGE, array( 'plugin' => self::BASENAME ), self::BASENAME, $public_key );
	}

	public function test_a_zip_signed_with_the_release_key_is_handed_to_wordpress(): void {
		$this->assertSame( $this->zip, $this->check( $this->public_key ) );
		$this->assertSame( array( self::PACKAGE, self::PACKAGE . '.sig' ), $this->fetched );
	}

	public function test_a_zip_without_a_signature_is_refused_and_deleted(): void {
		$this->signature_body = null;

		$this->assertInstanceOf( \WP_Error::class, $this->check( $this->public_key ) );
		$this->assertFileDoesNotExist( $this->zip );
	}

	public function test_a_zip_whose_bytes_differ_from_the_signed_ones_is_refused(): void {
		file_put_contents( $this->zip, 'PK other bytes' );

		$this->assertInstanceOf( \WP_Error::class, $this->check( $this->public_key ) );
		$this->assertFileDoesNotExist( $this->zip );
	}

	public function test_a_zip_signed_with_another_key_is_refused(): void {
		$other = base64_encode( sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) );

		$this->assertInstanceOf( \WP_Error::class, $this->check( $other ) );
	}

	public function test_without_a_release_key_in_the_plugin_nothing_is_installed(): void {
		$this->assertInstanceOf( \WP_Error::class, $this->check( '' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->check( 'not-a-key' ) );
	}

	public function test_downloads_of_other_plugins_are_left_alone(): void {
		$reply = UpdateChecker::check_download( false, 'https://example.com/other.zip', array( 'plugin' => 'other/other.php' ), self::BASENAME, $this->public_key );

		$this->assertFalse( $reply );
		$this->assertSame( array(), $this->fetched );
	}

	public function test_a_file_another_filter_already_downloaded_is_still_checked(): void {
		$tampered = (string) tempnam( sys_get_temp_dir(), 'pxl' );
		file_put_contents( $tampered, 'PK other bytes' );

		$reply = UpdateChecker::check_download( $tampered, self::PACKAGE, array( 'plugin' => self::BASENAME ), self::BASENAME, $this->public_key );

		$this->assertInstanceOf( \WP_Error::class, $reply );
		$this->assertFileDoesNotExist( $tampered );
	}
}
