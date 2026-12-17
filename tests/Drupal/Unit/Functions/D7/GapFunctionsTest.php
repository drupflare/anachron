<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

final class GapFunctionsTest extends TestCase
{
	public function testEveryGapFunctionIsDefinedAfterTheAutoloaderLoads(): void
	{
		$names = [
			'_drupal_http_use_proxy',
			'_registry_check_code',
			'drupal_cache_system_paths',
			'module_implements_write_cache',
			'drupal_page_set_cache',
			'_system_theme_settings_validate_path',
			'_user_mail_text',
			'comment_get_display_page',
			'translation_path_get_translations',
			'drupal_strip_dangerous_protocols',
			'element_validate_number',
			'form_get_error',
			'file_create_htaccess',
			'file_validate_extensions',
			'drupal_move_uploaded_file',
			'file_managed_file_process',
			'file_field_widget_process',
			'file_field_widget_settings_form',
			'file_field_widget_submit',
			'file_field_widget_upload_validators',
			'_file_field_get_description_from_element',
			'image_field_widget_process',
			'image_effect_definition_load',
			'image_style_transform_dimensions',
		];
		$this->assertCount(24, $names);
		foreach ($names as $name) {
			$this->assertTrue(function_exists($name), $name . ' is not defined');
		}
	}
}
