<?php

function deferred_include_example_pre_render($element)
{
	$element['#markup'] = 'from a deferred include';
	return $element;
}
