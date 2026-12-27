<?php

require $argv[1];
echo anachron_stub_apply('the_content', 'body'), "\n";
anachron_stub_do('wp_footer');
anachron_stub_do('admin_menu');
if (function_exists('anachron_wp_legacy_page')) {
	anachron_wp_legacy_page();
}
