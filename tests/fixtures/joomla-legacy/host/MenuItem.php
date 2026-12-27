<?php

// a host's own class for a patched Joomla class, mapped through composer
class HostMenuItem {}

class_alias(HostMenuItem::class, 'Joomla\\CMS\\Menu\\MenuItem');
