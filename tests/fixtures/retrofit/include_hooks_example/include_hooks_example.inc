<?php

function include_hooks_example_plain_probe() {
  return array('file' => 'inc');
}

function include_hooks_example_update_7001() {
  return 'an update function, not a hook';
}

class IncludeHooksExampleHelper {
  public function include_hooks_example_method_probe() {
    return array('file' => 'method');
  }
}

function include_hooks_example_wrapper() {
  function include_hooks_example_nested_probe() {
    return array('file' => 'nested');
  }
}
