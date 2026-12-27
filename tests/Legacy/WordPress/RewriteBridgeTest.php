<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Legacy\WordPress;

use PHPUnit\Framework\TestCase;

final class RewriteBridgeTest extends TestCase
{
	/**
	 * @var list<string>
	 */
	private array $copies = [];

	/**
	 * @var list<string>
	 */
	private array $sources = [];

	protected function tearDown(): void
	{
		foreach ([...$this->copies, ...$this->sources] as $path) {
			PluginRunner::remove($path);
		}
		parent::tearDown();
	}

	public function testCurlyOffsetIsRewrittenAndRuns(): void
	{
		$source = $this->plugin(
			'<?php' . "\n" . '$word = \'abc\';' . "\n" . 'echo $word{0}, "\n";' . "\n",
		);

		$rewrite = PluginRunner::rewrite($source);
		$this->copies[] = $rewrite['path'];
		$this->assertSame([], $rewrite['report']['refused']);

		$run = PluginRunner::run($rewrite['path'] . '/anachron-wp-bridge.php');

		$this->assertSame(0, $run['code'], $run['output']);
		$this->assertSame([], PluginRunner::diagnostics($run['output']));
		$this->assertSame("a\nbody\n", $run['output']);
	}

	public function testDrupalOnlyRewritesLeaveOtherCodeAlone(): void
	{
		$code = "<?php\nfunction anachron_wp_bridge_default()\n{\n\treturn REQUEST_TIME;\n}\n";

		$rewrite = PluginRunner::rewrite($this->plugin($code));
		$this->copies[] = $rewrite['path'];

		$this->assertSame([], $rewrite['report']['refused']);
		$this->assertSame($code, file_get_contents($rewrite['path'] . '/anachron-wp-bridge.php'));
	}

	private function plugin(string $code): string
	{
		$dir = sys_get_temp_dir() . '/anachron-wp-src-' . bin2hex(random_bytes(6));
		mkdir($dir);
		file_put_contents($dir . '/anachron-wp-bridge.php', $code);
		$this->sources[] = $dir;
		return $dir;
	}
}
