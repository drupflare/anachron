<?php

/**
 * @file
 * Controller shaped like RulesUIController: menu items come from a method, not a hook.
 */

class MenuControllerExample {
  public function config_menu($base_path) {
    $items = array();
    $base_count = count(explode('/', $base_path));
    $items[$base_path . '/manage/%menu_controller_example_config'] = array(
      'title callback' => 'menu_controller_example_get_title',
      'title arguments' => array('Editing !plugin "!label"', $base_count + 1),
      'page callback' => 'drupal_get_form',
      'page arguments' => array('menu_controller_example_form_edit', $base_count + 1, $base_path),
      'access callback' => 'menu_controller_example_access',
      'access arguments' => array('update', $base_count + 1),
      'type' => MENU_VISIBLE_IN_BREADCRUMB,
      'file' => 'ui/ui.forms.inc',
      'file path' => drupal_get_path('module', 'menu_controller_example'),
    );
    $items[$base_path . '/manage/%menu_controller_example_config/edit/%menu_controller_example_element'] = array(
      'title callback' => 'menu_controller_example_get_title',
      'title arguments' => array('Editing !plugin "!label"', $base_count + 3),
      'page callback' => 'drupal_get_form',
      'page arguments' => array('menu_controller_example_form_element', $base_count + 1, $base_count + 3, $base_path),
      'access callback' => 'menu_controller_example_access',
      'access arguments' => array('update', $base_count + 1),
      'load arguments' => array($base_count + 1),
      'file' => 'ui/ui.forms.inc',
      'file path' => drupal_get_path('module', 'menu_controller_example'),
    );
    $items[$base_path . '/manage/%menu_controller_example_config/delete/event'] = array(
      'title' => 'Remove event',
      'page callback' => 'drupal_get_form',
      'page arguments' => array('menu_controller_example_form_remove', $base_count + 1, $base_path),
      'access callback' => 'menu_controller_example_access',
      'access arguments' => array('update', $base_count + 1),
      'description' => 'Remove an event from a reaction rule.',
      'file' => 'ui/ui.forms.inc',
      'file path' => drupal_get_path('module', 'menu_controller_example'),
    );
    return $items;
  }
}
