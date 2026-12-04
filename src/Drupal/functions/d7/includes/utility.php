<?php

/**
 * @file
 * Drupal 7 functions from includes/utility.
 */

declare(strict_types=1);

if (!function_exists('drupal_var_export')) {
	/**
	 * Exports a value as PHP source, as Drupal 7's drupal_var_export() did.
	 *
	 * @param mixed $var
	 *   The value to export.
	 * @param string $prefix
	 *   Text inserted after each line break of the output.
	 *
	 * @return string
	 *   The exported source.
	 */
	function drupal_var_export($var, $prefix = '')
	{
		if (is_array($var)) {
			if (empty($var)) {
				$output = 'array()';
			} else {
				$output = "array(\n";
				$export_keys = array_values($var) != $var;
				foreach ($var as $key => $value) {
					$output .=
						'  ' .
						($export_keys ? drupal_var_export($key) . ' => ' : '') .
						drupal_var_export($value, '  ') .
						",\n";
				}
				$output .= ')';
			}
		} elseif (is_bool($var)) {
			$output = $var ? 'TRUE' : 'FALSE';
		} elseif (is_string($var)) {
			if (strpos($var, "\n") !== false || strpos($var, "'") !== false) {
				$var = str_replace(
					['\\', '"', "\n", "\r", "\t"],
					['\\\\', '\"', '\n', '\r', '\t'],
					$var,
				);
				$output = '"' . $var . '"';
			} else {
				$output = "'" . $var . "'";
			}
		} elseif (is_object($var) && get_class($var) === 'stdClass') {
			$output = '(object) ' . drupal_var_export((array) $var, $prefix);
		} else {
			$output = var_export($var, true);
		}

		if ($prefix) {
			$output = str_replace("\n", "\n$prefix", $output);
		}

		return $output;
	}
}
