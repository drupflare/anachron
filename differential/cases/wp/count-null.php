<?php

try {
	var_dump(count(null));
} catch (Throwable $e) {
	echo 'threw ', get_class($e), "\n";
}
