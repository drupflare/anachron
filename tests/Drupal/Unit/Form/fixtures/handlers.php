<?php

/**
 * @file
 * A Drupal 7 style validate handler for the form state tests.
 */

declare(strict_types=1);

function anachron_state_test_handler(&$form, &$form_state)
{
	$form_state->setValue('status', 0);
}

function anachron_state_test_element_handler($element, &$form_state, $complete_form)
{
	$form_state->setValue('element_handler', 'seen');
}

function anachron_state_test_reader(&$form, &$form_state)
{
	$form_state->setValue('seen_by_second', $form_state->getValue('status'));
}
