<?php

var_dump(htmlspecialchars("it's <b>"), htmlentities("it's"), htmlspecialchars("it's", ENT_QUOTES));
