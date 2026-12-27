<?php

function wp_case_compare_first($a, $b)
{
	return $a[0] - $b[0];
}

$rows = array();
for ($i = 0; $i < 20; $i++) {
	$rows[] = array($i % 2, $i);
}
usort($rows, 'wp_case_compare_first');
foreach ($rows as $row) {
	echo $row[1], ' ';
}
echo "\n";
