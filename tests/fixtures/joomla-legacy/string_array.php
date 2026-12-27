<?php

defined('_JEXEC') or die;

jimport('joomla.utilities.arrayhelper');

$ids = ['1', 'x', '3'];
JArrayHelper::toInteger($ids);

$rows = [(object) ['name' => 'b', 'n' => 2], (object) ['name' => 'a', 'n' => 1]];
JArrayHelper::sortObjects($rows, 'name');

return [
	'length' => JString::strlen('héllo'),
	'substr' => JString::substr('abcdef', 1, 3),
	'lower' => JString::strtolower('ABC'),
	'camel' => JString::splitCamelCase('fooBarBaz'),
	'parseUrlHost' => JString::parse_url('https://example.test/path')['host'] ?? null,
	'toInteger' => $ids,
	'sortedNames' => array_column($rows, 'name'),
	'invert' => JArrayHelper::invert(['a' => ['x', 'y']]),
	'getValue' => JArrayHelper::getValue(['k' => 'v'], 'k', 'none'),
	'getColumn' => JArrayHelper::getColumn([['id' => 4], ['id' => 9]], 'id'),
];
