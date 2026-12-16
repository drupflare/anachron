<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class CallUserFuncResolutionTest extends TestCase
{
	private const FUNCTIONS = ['call_user_func', 'call_user_func_array'];

	public function testNamespacedFilesImportTheCallbackFunctionsTheyCall(): void
	{
		$bare = [];
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(
				__DIR__ . '/../../src',
				RecursiveDirectoryIterator::SKIP_DOTS,
			),
		);
		foreach ($files as $file) {
			if ($file->getExtension() === 'php') {
				$bare = array_merge($bare, self::bareCalls($file->getPathname()));
			}
		}

		self::assertSame([], $bare);
	}

	/**
	 * Finds unimported calls in a file that declares a namespace with a semicolon.
	 *
	 * An unqualified call in a namespace is resolved when it runs and calls the callee from a C
	 * frame, which the interrupt park refuses to stop at; an imported or qualified one is a plain
	 * VM call.
	 *
	 * @return list<string>
	 *   The file and line of each such call.
	 */
	private static function bareCalls(string $path): array
	{
		$tokens = array_values(
			array_filter(
				PhpToken::tokenize((string) file_get_contents($path)),
				static fn(PhpToken $t) => !$t->isIgnorable(),
			),
		);
		$namespaced = false;
		$imported = [];
		$calls = [];
		foreach ($tokens as $i => $token) {
			$next = $tokens[$i + 1] ?? null;
			$before = $tokens[$i - 1] ?? null;
			if ($token->id === T_NAMESPACE && $next?->id === T_NAME_QUALIFIED) {
				$namespaced = ($tokens[$i + 2] ?? null)?->text === ';';
			} elseif (
				$token->id === T_STRING &&
				in_array($token->text, self::FUNCTIONS, true) &&
				$before?->id === T_FUNCTION
			) {
				if ($next?->text === ';') {
					$imported[] = $token->text;
				}
			} elseif (
				$token->id === T_STRING &&
				in_array($token->text, self::FUNCTIONS, true) &&
				$next?->text === '(' &&
				!in_array(
					$before?->id,
					[T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW],
					true,
				)
			) {
				$calls[] = [$token->text, $token->line];
			}
		}
		if (!$namespaced) {
			return [];
		}
		$found = [];
		foreach ($calls as [$name, $line]) {
			if (!in_array($name, $imported, true)) {
				$found[] = "$path:$line $name";
			}
		}
		return $found;
	}
}
