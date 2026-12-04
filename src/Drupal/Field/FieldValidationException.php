<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use RuntimeException;

/**
 * Raised when field validation fails, as Drupal 7's FieldValidationException was.
 *
 * The D7 entity functions aliases this class to the Drupal 7 global name.
 */
final class FieldValidationException extends RuntimeException
{
	/**
	 * @param array<string, array<string, array<int, list<array{error: string, message: string}>>>> $errors
	 *   Keyed by field name, language and delta.
	 */
	public function __construct(public readonly array $errors)
	{
		parent::__construct('Field validation failed.');
	}
}
