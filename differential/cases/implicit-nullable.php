<?php

class Thing
{
}

function describe(Thing $x = null)
{
	return $x === null ? 'none' : 'thing';
}

echo describe(), describe(new Thing()), "\n";
