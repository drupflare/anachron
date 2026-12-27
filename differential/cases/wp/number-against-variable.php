<?php

// the shapes legacy code compares, on values only known at run time
$query = ['p' => '', 'page' => '2abc', 'name' => 'abc'];
var_dump($query['p'] < 0, $query['p'] == 0, $query['name'] == 0, 1 < $query['page'], $query['page'] != 2);
