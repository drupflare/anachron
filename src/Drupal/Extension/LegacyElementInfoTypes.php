<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Gives `hook_element_info_alter()` the Drupal 7 element types that Drupal 11 dropped.
 *
 * Drupal 7 modules edit `$types['styles']['#pre_render']` without checking that the type exists,
 * and `array_unshift()` on the missing key is a TypeError. Each Drupal 7 core type that Drupal 11
 * does not register is added as an empty stub for the length of the alter and removed afterwards,
 * because nothing in Drupal 11 renders those types. A stub an implementation changed is recorded
 * as refused, so the loss is data. `styles`, `scripts` and `markup` render, so they stay.
 */
final class LegacyElementInfoTypes
{
	/**
	 * The element types Drupal 7 core and its core modules registered.
	 */
	public const D7_TYPES = [
		'form',
		'page',
		'ajax',
		'html_tag',
		'styles',
		'scripts',
		'submit',
		'button',
		'image_button',
		'textfield',
		'machine_name',
		'password',
		'password_confirm',
		'textarea',
		'radios',
		'radio',
		'checkboxes',
		'checkbox',
		'select',
		'weight',
		'date',
		'file',
		'tableselect',
		'item',
		'hidden',
		'value',
		'markup',
		'link',
		'fieldset',
		'vertical_tabs',
		'container',
		'actions',
		'token',
		'text_format',
		'managed_file',
		'contextual_links',
		'user_profile_category',
		'user_profile_item',
		'field_ui_table',
	];

	/**
	 * The types that render: `LegacyElementRenderer` gives them their Drupal 7 callbacks.
	 */
	private const RENDERED = [
		'styles' => [
			'#items' => [],
			'#pre_render' => [[LegacyElementRenderer::class, 'preRenderStyles']],
		],
		'scripts' => [
			'#items' => [],
			'#pre_render' => [[LegacyElementRenderer::class, 'preRenderScripts']],
		],
		'markup' => [
			'#markup' => '',
			'#pre_render' => [[LegacyElementRenderer::class, 'preRenderMarkup']],
		],
	];

	/**
	 * The callback lists a Drupal 7 alter appends to.
	 */
	private const LISTS = [
		'#pre_render',
		'#post_render',
		'#process',
		'#after_build',
		'#element_validate',
		'#theme_wrappers',
	];

	/**
	 * Adds a stub for every Drupal 7 type the info lacks; rendered types keep their callbacks.
	 *
	 * @param array<string, mixed> $info
	 *   The element info, edited in place.
	 * @return list<string>
	 *   The empty stubs that were added.
	 */
	public static function stub(array &$info): array
	{
		$stubbed = [];
		foreach (self::D7_TYPES as $type) {
			if (array_key_exists($type, $info)) {
				continue;
			}
			if (isset(self::RENDERED[$type])) {
				$info[$type] = self::RENDERED[$type];
				continue;
			}
			$info[$type] = array_fill_keys(self::LISTS, []);
			$stubbed[] = $type;
		}
		return $stubbed;
	}

	/**
	 * Removes the stubs, recording each one an implementation changed.
	 *
	 * @param array<string, mixed> $info
	 *   The element info, edited in place.
	 * @param list<string> $stubbed
	 *   The types `stub()` added.
	 */
	public static function drop(array &$info, array $stubbed): void
	{
		$empty = array_fill_keys(self::LISTS, []);
		foreach ($stubbed as $type) {
			if (($info[$type] ?? null) !== $empty) {
				CompatibilityRecord::note(
					'element info alter',
					CompatibilityRecord::REFUSED,
					"changes to the $type element dropped: Drupal 11 has no such element type",
				);
			}
			unset($info[$type]);
		}
	}
}
