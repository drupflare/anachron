<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal;

use Drupflare\Anachron\Php\ReturnTypeRewriter;

/**
 * The return types Drupal 11 core declares on methods that modules override.
 *
 * Modules written for Drupal 10 and earlier declare these methods with no return type, which
 * is a fatal on a core that declares one. `ReturnTypeRewriter` adds the type from this table.
 */
final class CoreReturnTypes
{
	/**
	 * Return types core classes declare, by class and method name.
	 *
	 * A subclass must return a subtype of these, so the entries name the exact core type
	 * (ArrayIterator, not the wider Traversable). The unit test reads each entry against the
	 * installed core.
	 */
	public const TYPED = [
		'Drupal\Core\TypedData\Plugin\DataType\ItemList' => [
			'offsetExists' => 'bool',
			'offsetGet' => 'mixed',
			'offsetSet' => 'void',
			'offsetUnset' => 'void',
			'getIterator' => '\ArrayIterator',
			'count' => 'int',
		],
		'Drupal\Core\TypedData\Plugin\DataType\Map' => ['getIterator' => '\ArrayIterator'],
		'Drupal\Core\Config\Schema\ArrayElement' => ['getIterator' => '\ArrayIterator'],
		'Drupal\Core\Entity\ContentEntityBase' => ['getIterator' => '\ArrayIterator'],
		'Drupal\Core\Entity\Plugin\DataType\EntityAdapter' => ['getIterator' => '\ArrayIterator'],
		'Drupal\Core\Routing\LazyRouteCollection' => [
			'getIterator' => '\ArrayIterator',
			'count' => 'int',
		],
		'Drupal\Core\TypedData\DataDefinition' => [
			'offsetExists' => 'bool',
			'offsetGet' => 'mixed',
			'offsetSet' => 'void',
			'offsetUnset' => 'void',
		],
		'Drupal\Core\Template\AttributeArray' => [
			'offsetExists' => 'bool',
			'offsetGet' => 'mixed',
			'offsetSet' => 'void',
			'offsetUnset' => 'void',
			'getIterator' => '\ArrayIterator',
		],
		'Drupal\Core\Template\Attribute' => [
			'offsetExists' => 'bool',
			'offsetGet' => 'mixed',
			'offsetSet' => 'void',
			'offsetUnset' => 'void',
			'getIterator' => '\ArrayIterator',
			'jsonSerialize' => 'string',
		],
		'Drupal\Component\Utility\DeprecatedArray' => [
			'offsetExists' => 'bool',
			'offsetGet' => 'mixed',
			'offsetSet' => 'void',
			'offsetUnset' => 'void',
			'getIterator' => '\ArrayIterator',
			'count' => 'int',
		],
		'Drupal\Component\Plugin\LazyPluginCollection' => [
			'getIterator' => '\Traversable',
			'count' => 'int',
		],
		'Drupal\Core\GeneratedLink' => ['jsonSerialize' => 'string', 'count' => 'int'],
		'Drupal\Component\Render\FormattableMarkup' => [
			'jsonSerialize' => 'string',
			'count' => 'int',
		],
		'Drupal\Component\Render\HtmlEscapedText' => [
			'jsonSerialize' => 'string',
			'count' => 'int',
		],
		'Drupal\Core\StringTranslation\TranslatableMarkup' => ['count' => 'int'],
		'Drupal\Core\Database\Query\Condition' => ['count' => 'int'],
		'Drupal\Core\Database\Query\Insert' => ['count' => 'int'],
		'Drupal\serialization\Normalizer\ComplexDataNormalizer' => ['normalize' => 'array'],
		'Drupal\serialization\Normalizer\ListNormalizer' => ['normalize' => 'array'],
		'Drupal\Core\Database\Statement\StatementBase' => [
			'current' => 'mixed',
			'key' => 'mixed',
			'next' => 'void',
			'rewind' => 'void',
			'valid' => 'bool',
		],
	];

	/**
	 * Core classes that extend a table class without redeclaring the table's methods.
	 *
	 * Each entry maps a class to its parent. A class missing here that reaches a table class
	 * through core is refused as unresolved.
	 */
	public const PARENTS = [
		'Drupal\Core\Field\FieldItemList' => 'Drupal\Core\TypedData\Plugin\DataType\ItemList',
		'Drupal\Core\Field\EntityReferenceFieldItemList' => 'Drupal\Core\Field\FieldItemList',
		'Drupal\Core\Field\FieldItemBase' => 'Drupal\Core\TypedData\Plugin\DataType\Map',
		'Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItemBase' =>
			'Drupal\Core\Field\FieldItemBase',
		'Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem' =>
			'Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItemBase',
		'Drupal\Core\Config\Schema\Mapping' => 'Drupal\Core\Config\Schema\ArrayElement',
		'Drupal\Core\Config\Schema\Sequence' => 'Drupal\Core\Config\Schema\ArrayElement',
		'Drupal\Core\Plugin\DefaultLazyPluginCollection' =>
			'Drupal\Component\Plugin\LazyPluginCollection',
		'Drupal\serialization\Normalizer\FieldItemNormalizer' =>
			'Drupal\serialization\Normalizer\ComplexDataNormalizer',
		'Drupal\serialization\Normalizer\EntityNormalizer' =>
			'Drupal\serialization\Normalizer\ComplexDataNormalizer',
		'Drupal\serialization\Normalizer\FieldNormalizer' =>
			'Drupal\serialization\Normalizer\ListNormalizer',
	];

	/**
	 * Builds a rewriter loaded with the core table.
	 *
	 * @return ReturnTypeRewriter
	 *   The rewriter.
	 */
	public static function rewriter(): ReturnTypeRewriter
	{
		return new ReturnTypeRewriter(self::TYPED, self::PARENTS);
	}
}
