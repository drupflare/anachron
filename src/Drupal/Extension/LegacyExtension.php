<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\Extension;

/**
 * An extension that also reads as Drupal 7's `{system}` object.
 *
 * Drupal 7 code reads `$file->name`, `->type`, `->uri`, `->filename` and `->info` from it, and
 * later code calls the methods of `Extension`. One object serves both, so a hook never has to be
 * dated before it is called.
 */
final class LegacyExtension extends Extension
{
	/**
	 * Copies an extension with the info a hook should see.
	 *
	 * @param array<string, mixed> $info
	 *   The info array so far.
	 */
	public static function of(Extension $extension, array $info): self
	{
		$copy = new self(
			$extension->root,
			$extension->type,
			$extension->pathname,
			$extension->filename,
		);
		$copy->info = $info;
		return $copy;
	}

	public function __get(string $name): mixed
	{
		return match ($name) {
			'name' => $this->getName(),
			'type' => $this->getType(),
			'uri', 'filename' => $this->getExtensionPathname(),
			default => null,
		};
	}

	public function __isset(string $name): bool
	{
		return $this->__get($name) !== null;
	}
}
