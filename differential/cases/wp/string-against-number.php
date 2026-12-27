<?php

// the shapes wordpress compares when a query variable is the number 0 or a string
$qv = ['w' => 0, 'm' => '', 'n' => 3, 'name' => 'all'];
var_dump('' != $qv['w'], $qv['w'] == '', $qv['w'] == 'all', '' == $qv['m'], $qv['n'] != '', $qv['name'] == 'all');
