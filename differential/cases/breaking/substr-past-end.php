<?php

$start = 5;
$cut = substr("abc", $start);
var_dump($cut === false, $cut == false, strlen((string) $cut));
