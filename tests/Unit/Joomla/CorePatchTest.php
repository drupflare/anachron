<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla;

use Drupflare\Anachron\Joomla\CorePatch;
use Drupflare\Anachron\Tests\Unit\Joomla\Patched\MenuItem;
use PHPUnit\Framework\TestCase;

final class CorePatchTest extends TestCase
{
	/**
	 * The shape of the Joomla 6 class: protected params behind a getter and a setter.
	 */
	private const MENU_ITEM = <<<'PHP'
	<?php

	namespace Drupflare\Anachron\Tests\Unit\Joomla\Patched;

	#[\AllowDynamicProperties]
	class MenuItem
	{
		protected $params = '{"title":"a"}';

		public function getParams()
		{
			return json_decode($this->params);
		}

		public function setParams($params)
		{
			$this->params = $params;
		}
	}
	PHP;

	public function testMenuItemParamsReadAndWriteAsOnJoomla3(): void
	{
		eval('?>' . CorePatch::patch('Joomla\\CMS\\Menu\\MenuItem', self::MENU_ITEM));

		$item = new MenuItem();

		self::assertSame('a', $item->params->title);
		self::assertTrue(isset($item->params));
		self::assertFalse(isset($item->other));

		$item->params = '{"title":"b"}';
		$item->extra = 1;

		self::assertSame('b', $item->params->title);
		self::assertSame(1, $item->extra);
	}

	public function testDriverDefaultsToAnEmptySqlMode(): void
	{
		self::assertSame(
			"\$options['sqlModes'] = isset(\$x) ? \$x : [''];",
			CorePatch::patch(
				'Joomla\\Database\\Mysqli\\MysqliDriver',
				"\$options['sqlModes'] = isset(\$x) ? \$x : \$sqlModes;",
			),
		);
	}

	public function testFactoryAndWebApplicationGainTheJoomla3Behaviour(): void
	{
		$factory = CorePatch::patch('Joomla\\CMS\\Factory', "<?php\nclass Factory\n{\n}\n");
		$web = CorePatch::patch(
			'Joomla\\CMS\\Application\\WebApplication',
			'return $this->document;',
		);

		self::assertStringContainsString('function getUri(', (string) $factory);
		self::assertStringEndsWith("}\n", (string) $factory);
		self::assertSame('return $this->document ??= Factory::getDocument();', $web);
	}

	public function testAChangedShapeIsLeftAlone(): void
	{
		self::assertNull(CorePatch::patch('Joomla\\Database\\Mysql\\MysqlDriver', '<?php'));
		self::assertNull(
			CorePatch::patch(
				'Joomla\\CMS\\Menu\\MenuItem',
				'<?php class A { public function __get($name) {} }',
			),
		);
	}
}
