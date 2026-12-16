<?php

$a = array('x' => 1, 'y' => 2, 'z' => 3);
while (list($k, $v) = each($a)) {
	echo "$k=$v\n";
}
reset($a);
$pair = each($a);
echo $pair['key'], $pair[1], "\n";
