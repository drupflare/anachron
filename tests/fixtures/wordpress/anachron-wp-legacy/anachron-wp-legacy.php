<?php
/**
 * Plugin Name: Anachron WP Legacy
 * Description: Fixture plugin in PHP 5.6 idioms, run through the anachron WordPress bridge.
 * Version: 0.1.0
 * License: GPL-2.0-or-later
 */

add_filter('the_content', 'anachron_wp_legacy_content');
add_action('wp_footer', 'anachron_wp_legacy_footer');
add_action('admin_menu', 'anachron_wp_legacy_menu');

function anachron_wp_legacy_pairs()
{
	$pairs = array('a' => 1, 'b' => 2, 'c' => 3);
	$total = 0;
	while (list($key, $value) = each($pairs)) {
		$total += $value;
	}
	return $total;
}

function anachron_wp_legacy_summary()
{
	$missing = null;
	$magic = get_magic_quotes_gpc() ? 'on' : 'off';
	return 'sum=' . anachron_wp_legacy_pairs() . ' count=' . count($missing) . ' magic=' . $magic;
}

function anachron_wp_legacy_content($content)
{
	return $content . "\n<!-- anachron-wp-legacy content -->";
}

function anachron_wp_legacy_footer()
{
	echo '<!-- anachron-wp-legacy footer ' . anachron_wp_legacy_summary() . " -->\n";
}

function anachron_wp_legacy_menu()
{
	add_menu_page(
		'Anachron WP Legacy',
		'Anachron WP Legacy',
		'manage_options',
		'anachron-wp-legacy',
		'anachron_wp_legacy_page'
	);
}

function anachron_wp_legacy_page()
{
	echo '<div class="wrap"><h1>Anachron WP Legacy</h1><p>' . anachron_wp_legacy_summary() . "</p></div>\n";
}
