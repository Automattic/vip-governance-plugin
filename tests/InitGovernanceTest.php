<?php

namespace WPCOMVIP\Governance\Tests;

use PHPUnit\Framework\TestCase;
use WPCOMVIP\Governance\InitGovernance;
use WPCOMVIP\Governance\NestedGovernanceProcessing;
use function WPCOMVIP\Governance\vip_governance_pre_init;

#[\PHPUnit\Framework\Attributes\CoversClass( InitGovernance::class )]
class InitGovernanceTest extends TestCase {
	protected function tearDown(): void {
		wp_dequeue_style( 'wpcomvip-governance' );
		wp_deregister_style( 'wpcomvip-governance' );
		remove_all_filters( 'vip_governance__governance_rules_json' );
		$editor_context = new \ReflectionProperty( InitGovernance::class, 'editor_context' );
		$editor_context->setValue( null, null );
		InitGovernance::$governance_configuration = [];
		$nested_cache                             = new \ReflectionProperty( NestedGovernanceProcessing::class, 'nested_settings_and_css' );
		$nested_cache->setValue( null, null );
		parent::tearDown();
	}

	public function test_pre_init_uses_canonical_wordpress_version(): void {
		global $wp_version;

		$original_wp_version = $wp_version;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberately simulate a plugin overriding the version global.
		$wp_version = '1.0';

		try {
			$this->assertTrue( vip_governance_pre_init() );
			$this->assertNotSame( '1.0', $wp_version );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore shared test state.
			$wp_version = $original_wp_version;
		}
	}

	public function test_plugin_double_load_returns_without_redeclaring_bootstrap_function(): void {
		$this->assertTrue( function_exists( 'WPCOMVIP\\Governance\\vip_governance_pre_init' ) );

		require WPCOMVIP_GOVERNANCE_ROOT_PLUGIN_FILE;

		$this->assertTrue( function_exists( 'WPCOMVIP\\Governance\\vip_governance_pre_init' ) );
	}

	public function test_site_editor_allows_template_blocks_alongside_configured_rules(): void {
		$settings = [
			'canLockBlocks'      => true,
			'codeEditingEnabled' => true,
		];
		$context  = new \WP_Block_Editor_Context( [
			'name' => 'core/edit-site',
			'post' => new \WP_Post( (object) [ 'post_type' => 'page' ] ),
		] );

		$this->assertTrue( InitGovernance::capture_editor_context( true, $context ) );
		add_filter(
			'vip_governance__governance_rules_json',
			static fn (): string => '{
				"version": "1.0.0",
				"rules": [
					{ "type": "default", "allowedBlocks": ["core/paragraph", "core/template-part"] },
					{ "type": "postType", "postTypes": ["page"], "allowedBlocks": ["core/list"], "allowedFeatures": ["lockBlocks"] }
				]
			}'
		);
		$theme_settings = static function ( array $editor_settings ): array {
			$editor_settings['canLockBlocks']      = true;
			$editor_settings['codeEditingEnabled'] = true;
			return $editor_settings;
		};
		add_filter( 'block_editor_settings_all', $theme_settings );
		try {
			InitGovernance::load_css();
			$editor_settings = apply_filters( 'block_editor_settings_all', $settings, $context );
			$this->assertFalse( $editor_settings['canLockBlocks'] );
			$this->assertFalse( $editor_settings['codeEditingEnabled'] );
		} finally {
			remove_filter( 'block_editor_settings_all', $theme_settings );
		}
		$allowed_blocks = InitGovernance::$governance_configuration['governanceRules']['allowedBlocks'];
		$this->assertTrue( array_is_list( $allowed_blocks ) );
		$this->assertSame( array_unique( $allowed_blocks ), $allowed_blocks );
		$this->assertContains( 'core/paragraph', $allowed_blocks );
		$this->assertContains( 'core/template-part', $allowed_blocks );
		$this->assertContains( 'core/navigation', $allowed_blocks );
		$this->assertContains( 'core/query', $allowed_blocks );
		$this->assertNotContains( 'core/list', $allowed_blocks );
		$this->assertNotContains( 'core/widget-area', $allowed_blocks );
	}

	public function test_widgets_editor_keeps_the_widget_area_container_allowed(): void {
		add_filter(
			'vip_governance__governance_rules_json',
			static fn (): string => '{
				"version": "1.0.0",
				"rules": [{ "type": "default", "allowedBlocks": ["core/paragraph"] }]
			}'
		);

		$context = new \WP_Block_Editor_Context( [ 'name' => 'core/edit-widgets' ] );
		$this->assertSame( [ 'core/paragraph' ], InitGovernance::capture_editor_context( [ 'core/paragraph' ], $context ) );
		InitGovernance::load_css();

		$this->assertSame(
			[ 'core/paragraph', 'core/widget-area' ],
			InitGovernance::$governance_configuration['governanceRules']['allowedBlocks']
		);
	}

	public function test_load_css__enqueues_styles_outside_admin(): void {
		InitGovernance::$governance_configuration = [
			'nestedSettingsAndCss' => [ 'css' => '.test{color:red;}' ],
		];

		InitGovernance::load_css();

		$this->assertTrue( wp_style_is( 'wpcomvip-governance', 'enqueued' ) );
	}

	public function test_load_css__recovers_when_the_host_converts_warnings_to_exceptions(): void {
		add_filter(
			'vip_governance__governance_rules_json',
			static fn (): never => throw new \RuntimeException( 'Synthetic rule-loading failure.' )
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Simulate a host handler for this test.
		set_error_handler(
			static fn (): never => throw new \ErrorException( 'Test handler converted a PHP warning.', 0, E_USER_WARNING ),
			E_USER_WARNING
		);

		try {
			InitGovernance::load_css();
		} finally {
			restore_error_handler();
		}

		$this->assertSame(
			'Governance rules could not be loaded due to a plugin error.',
			InitGovernance::$governance_configuration['error']
		);
		$this->assertTrue( wp_style_is( 'wpcomvip-governance', 'enqueued' ) );
	}

	public function test_load_css__with_no_usable_rules__uses_compatibility_safe_fallback_without_error(): void {
		add_filter(
			'vip_governance__governance_rules_json',
			static fn (): string => '{
				"version": "1.0.0",
				"rules": [
					{ "type": "unknown", "allowedBlocks": [ "core/paragraph" ] }
				]
			}'
		);

		InitGovernance::load_css();

		$this->assertFalse( InitGovernance::$governance_configuration['error'] );
		$this->assertSame(
			[
				'allowedBlocks'   => [ '*' ],
				'blockSettings'   => [],
				'allowedFeatures' => [ 'codeEditor', 'lockBlocks' ],
			],
			InitGovernance::$governance_configuration['governanceRules']
		);
	}

	public function test_load_css__with_repaired_rules__does_not_include_settings_warnings_in_editor_configuration(): void {
		add_filter(
			'vip_governance__governance_rules_json',
			static fn (): string => '{
				"version": "1.0.0",
				"rules": [
					{ "type": "default", "allowedBlocks": "core/paragraph" }
				]
			}'
		);

		InitGovernance::load_css();

		$this->assertFalse( InitGovernance::$governance_configuration['error'] );
		$this->assertSame(
			[ 'core/paragraph' ],
			InitGovernance::$governance_configuration['governanceRules']['allowedBlocks']
		);
		$this->assertArrayNotHasKey( 'warnings', InitGovernance::$governance_configuration );
		$this->assertArrayNotHasKey( 'warnings', InitGovernance::$governance_configuration['governanceRules'] );
	}
}
