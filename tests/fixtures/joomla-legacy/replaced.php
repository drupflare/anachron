<?php

declare(strict_types=1);

use Joomla\CMS\Menu\MenuItem;

$loader = require JPATH_LIBRARIES . '/vendor/autoload.php';
$loader->addClassMap([MenuItem::class => __DIR__ . '/host/MenuItem.php']);

return ['class' => get_class(new MenuItem())];
