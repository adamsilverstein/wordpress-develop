<?php

/**
 * Tests for the release channels API.
 *
 * @group release-channels
 * @group upgrade
 */
class Tests_Release_Channels extends WP_UnitTestCase {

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
}
