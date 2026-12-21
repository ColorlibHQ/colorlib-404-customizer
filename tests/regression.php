<?php
/**
 * Security regression test. Not part of the release zip.
 *
 *   wp eval-file wp-content/plugins/colorlib-404-customizer/tests/regression.php
 *
 * Run it on a throwaway site: it saves plugin settings and puts them back at the
 * end. Every check marked [fix] fails on 1.1.2.
 *
 * @package Colorlib_404_Customizer
 */

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';

// WP-CLI includes this file inside a function, so the counters must be made global.
global $cnfp_failed, $cnfp_total;

$cnfp_failed = 0;
$cnfp_total  = 0;

/**
 * Print one result.
 *
 * @param string $label What is checked.
 * @param bool   $ok    Whether it holds.
 * @return void
 */
function cnfp_check( $label, $ok ) {
	global $cnfp_failed, $cnfp_total;

	++$cnfp_total;
	$cnfp_failed += $ok ? 0 : 1;
	echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . "\n";
}

/**
 * Load the Customizer as the given user, save the posted values and return it.
 *
 * @param int   $user   User ID.
 * @param array $values Setting key => value.
 * @return WP_Customize_Manager
 */
function cnfp_customize_as( $user, $values = array() ) {
	global $wp_customize;

	wp_set_current_user( $user );

	$wp_customize = new WP_Customize_Manager( array( 'changeset_uuid' => wp_generate_uuid4() ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The callbacks read this global.
	$plugin       = ( new ReflectionClass( 'CNFP_Customizer' ) )->newInstanceWithoutConstructor();

	$wp_customize->register_controls();
	$plugin->cnfp_panels_initialize( $wp_customize );
	$plugin->cnfp_customizer_controls( $wp_customize );

	foreach ( $values as $key => $value ) {
		$wp_customize->set_post_value( "cnfp_settings[$key]", $value );
	}

	foreach ( array_keys( $values ) as $key ) {
		// save() is what the Customizer calls on publish; it checks the capability.
		$wp_customize->get_setting( "cnfp_settings[$key]" )->save();
	}

	return $wp_customize;
}

$cnfp_saved = get_option( 'cnfp_settings' );
$cnfp_admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$cnfp_css   = 'colorlib_404_customizer_custom_css_control';
$cnfp_text  = 'colorlib_404_customizer_page_heading';

// An administrator without unfiltered_html: a site admin on multisite, or DISALLOW_UNFILTERED_HTML.
$cnfp_limit = static function ( $caps, $cap ) {
	return in_array( $cap, array( 'unfiltered_html', 'edit_css' ), true ) ? array( 'do_not_allow' ) : $caps;
};

// Custom CSS.
update_option( 'cnfp_settings', array_merge( (array) $cnfp_saved, array( $cnfp_css => 'h1{color:#111}' ) ) );
add_filter( 'map_meta_cap', $cnfp_limit, 10, 2 );
$cnfp_c = cnfp_customize_as( $cnfp_admin, array( $cnfp_css => 'h1{color:#222}', $cnfp_text => 'New heading' ) );
$cnfp_o = get_option( 'cnfp_settings' );
cnfp_check( '[fix] a user who may not edit CSS cannot save Custom CSS', 'h1{color:#111}' === $cnfp_o[ $cnfp_css ] );
cnfp_check( '[fix] that user does not get the Custom CSS control', ! $cnfp_c->get_control( "cnfp_settings[$cnfp_css]" )->check_capabilities() );
cnfp_check( 'that user can still save the other settings', 'New heading' === $cnfp_o[ $cnfp_text ] );
cnfp_check( 'CSS that was saved before is still used on the page', false !== strpos( cnfp_get_option( $cnfp_css ), '#111' ) );
remove_filter( 'map_meta_cap', $cnfp_limit, 10 );

$cnfp_c = cnfp_customize_as( $cnfp_admin, array( $cnfp_css => 'h1 > a{color:#333}' ) );
$cnfp_o = get_option( 'cnfp_settings' );
cnfp_check( 'an administrator can save Custom CSS', 'h1 > a{color:#333}' === $cnfp_o[ $cnfp_css ] );
cnfp_check( 'saving it leaves the other settings alone', 'New heading' === $cnfp_o[ $cnfp_text ] );

// Rich text reaches the Customizer as it is stored.
foreach ( array( $cnfp_text, 'colorlib_404_customizer_content', 'colorlib_404_customizer_button_text' ) as $cnfp_key ) {
	$cnfp_value = '<strong>Fish &amp; chips</strong> &lt;em data-marker="1"&gt;text&lt;/em&gt; &amp;lt; "ā"';
	$cnfp_c     = cnfp_customize_as( $cnfp_admin, array( $cnfp_key => $cnfp_value ) );
	$cnfp_o     = get_option( 'cnfp_settings' );
	$cnfp_js    = $cnfp_c->get_setting( "cnfp_settings[$cnfp_key]" )->js_value();
	cnfp_check( "[fix] $cnfp_key: text that looks like a tag stays text", false === strpos( $cnfp_js, '<em' ) );
	cnfp_check( "[fix] $cnfp_key: the editor gets the saved value unchanged", $cnfp_o[ $cnfp_key ] === $cnfp_js );
	cnfp_check( "$cnfp_key: real formatting is kept", false !== strpos( $cnfp_js, '<strong>' ) );
}

update_option( 'cnfp_settings', $cnfp_saved );

echo "\n" . ( $cnfp_total - $cnfp_failed ) . " of $cnfp_total checks passed\n";
exit( $cnfp_failed ? 1 : 0 );
