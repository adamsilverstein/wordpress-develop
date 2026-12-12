<?php

/**
 * Tests for the release channels API.
 *
 * @group release-channels
 * @group upgrade
 */
class Tests_Release_Channels extends WP_UnitTestCase {

	/**
	 * URL of the last version check request.
	 *
	 * @var string
	 */
	private string $version_check_url = '';

	public function tear_down(): void {
		delete_site_option( 'release_channel' );
		parent::tear_down();
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_get_release_channel
	 */
	public function test_defaults_to_stable(): void {
		$this->assertSame( 'stable', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_get_release_channel
	 * @covers ::wp_set_release_channel
	 */
	public function test_set_release_channel_stores_the_channel(): void {
		$this->assertTrue( wp_set_release_channel( 'canary' ) );
		$this->assertSame( 'canary', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_set_release_channel
	 */
	public function test_set_release_channel_rejects_unknown_channel(): void {
		$this->assertFalse( wp_set_release_channel( 'beta' ) );
		$this->assertSame( 'stable', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_set_release_channel
	 */
	public function test_set_release_channel_returns_false_when_unchanged(): void {
		wp_set_release_channel( 'dev' );

		$this->assertFalse( wp_set_release_channel( 'dev' ) );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_set_release_channel
	 * @covers ::wp_is_release_channel_locked
	 */
	public function test_set_release_channel_respects_lock(): void {
		add_filter( 'wp_release_channel_locked', '__return_true' );

		$this->assertTrue( wp_is_release_channel_locked() );
		$this->assertFalse( wp_set_release_channel( 'canary' ) );
		$this->assertSame( 'stable', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_set_release_channel
	 */
	public function test_set_release_channel_clears_core_update_offers(): void {
		set_site_transient( 'update_core', (object) array( 'updates' => array() ) );

		wp_set_release_channel( 'preview' );

		$this->assertFalse( get_site_transient( 'update_core' ) );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_get_release_channel
	 */
	public function test_filter_sets_the_channel(): void {
		add_filter(
			'wp_release_channel',
			static function (): string {
				return 'dev';
			}
		);

		$this->assertSame( 'dev', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_get_release_channel
	 */
	public function test_unknown_stored_channel_falls_back_to_stable(): void {
		update_site_option( 'release_channel', 'nightly' );

		$this->assertSame( 'stable', wp_get_release_channel() );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_is_release_channel_at_least
	 *
	 * @dataProvider data_is_release_channel_at_least
	 *
	 * @param string $site_channel     The site's channel.
	 * @param string $required_channel The channel to compare against.
	 * @param bool   $expected         Expected result.
	 */
	public function test_is_release_channel_at_least( string $site_channel, string $required_channel, bool $expected ): void {
		wp_set_release_channel( $site_channel );

		$this->assertSame( $expected, wp_is_release_channel_at_least( $required_channel ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function data_is_release_channel_at_least(): array {
		return array(
			'stable site, stable required' => array( 'stable', 'stable', true ),
			'stable site, canary required' => array( 'stable', 'canary', false ),
			'dev site, preview required'   => array( 'dev', 'preview', true ),
			'dev site, dev required'       => array( 'dev', 'dev', true ),
			'dev site, canary required'    => array( 'dev', 'canary', false ),
			'canary site, dev required'    => array( 'canary', 'dev', true ),
		);
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_is_release_channel_at_least
	 *
	 * @expectedIncorrectUsage wp_is_release_channel_at_least
	 */
	public function test_is_release_channel_at_least_with_unknown_channel(): void {
		$this->assertFalse( wp_is_release_channel_at_least( 'nightly' ) );
	}

	/**
	 * @ticket 67048
	 *
	 * @covers ::wp_version_check
	 *
	 * @dataProvider data_version_check_sends_release_channel
	 *
	 * @param string      $channel        The site's channel.
	 * @param string|null $update_channel Expected update API channel, or null for none.
	 */
	public function test_version_check_sends_release_channel( string $channel, ?string $update_channel ): void {
		if ( defined( 'WP_AUTO_UPDATE_CORE' ) ) {
			$this->markTestSkipped( 'WP_AUTO_UPDATE_CORE sets the update API channel.' );
		}

		wp_set_release_channel( $channel );
		add_filter( 'pre_http_request', array( $this, 'capture_version_check' ), 10, 3 );

		wp_version_check( array(), true );

		$this->assertNotEmpty( $this->version_check_url, 'The version check request was not made.' );

		parse_str( (string) wp_parse_url( $this->version_check_url, PHP_URL_QUERY ), $query );

		$this->assertSame( $channel, $query['release_channel'] ?? null, 'The release channel was not sent.' );
		$this->assertSame( $update_channel, $query['channel'] ?? null, 'The update API channel does not match.' );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public function data_version_check_sends_release_channel(): array {
		return array(
			'stable'  => array( 'stable', null ),
			'preview' => array( 'preview', 'rc' ),
			'dev'     => array( 'dev', 'beta' ),
			'canary'  => array( 'canary', 'development' ),
		);
	}

	/**
	 * Captures the version check request and short-circuits it.
	 *
	 * @param false|array<string, mixed> $response    Preempted response.
	 * @param array<string, mixed>       $parsed_args Request arguments.
	 * @param string                     $url         Request URL.
	 * @return false|array<string, mixed> Fake response for version checks.
	 */
	public function capture_version_check( $response, array $parsed_args, string $url ) {
		if ( ! str_contains( $url, 'core/version-check' ) ) {
			return $response;
		}

		$this->version_check_url = $url;

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
