<?php
/**
 * Test file for the Core Features help tab template.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Templates\Help_Tab;

/**
 * Test class for the Core Features help tab template.
 */
class Test_Core_Features extends \WP_UnitTestCase {
	/**
	 * Filter that sets the home URL.
	 *
	 * @var callable
	 */
	private $set_home;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		$this->set_home = static function () {
			return 'https://www.example.org';
		};
		\add_filter( 'pre_option_home', $this->set_home );
	}

	/**
	 * Clean up after the test.
	 */
	public function tear_down() {
		\remove_filter( 'pre_option_home', $this->set_home );
		\delete_option( 'activitypub_webfinger_without_www' );
		\delete_option( 'activitypub_actor_mode' );

		parent::tear_down();
	}

	/**
	 * Render the template.
	 *
	 * @return string The output of the template.
	 */
	private function render() {
		\ob_start();
		include ACTIVITYPUB_PLUGIN_DIR . 'templates/help-tab/core-features.php';
		return \ob_get_clean();
	}

	/**
	 * The example handles follow the setting to leave out the `www.`.
	 */
	public function test_example_handles_follow_the_www_setting() {
		// Neither the current user nor the blog has a profile, so the examples are shown.
		\wp_set_current_user( 0 );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$output = $this->render();
		$this->assertStringContainsString( 'username@www.example.org', $output );
		$this->assertStringContainsString( 'blog@www.example.org', $output );

		\update_option( 'activitypub_webfinger_without_www', '1' );

		$output = $this->render();
		$this->assertStringContainsString( 'username@example.org', $output );
		$this->assertStringContainsString( 'blog@example.org', $output );
		$this->assertStringNotContainsString( '@www.example.org', $output );
	}
}
