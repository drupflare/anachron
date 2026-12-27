<?php

class Base
{
	var $a = 0;

	function Base($a)
	{
		$this->a = $a;
	}
}

class Child extends Base
{
	function Child()
	{
		parent::Base(5);
	}
}

$one = new Base(3);
$two = new Child();
var_dump($one->a, $two->a, method_exists($two, 'Child'));
