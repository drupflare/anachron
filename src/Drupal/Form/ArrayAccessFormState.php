<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

#[\AllowDynamicProperties]
final class ArrayAccessFormState extends FormState implements \ArrayAccess
{
	/**
	 * The Drupal 7 form state keys that hold the entity an entity form edits, by entity type.
	 */
	private const ENTITY_KEYS = [
		'node' => 'node',
		'term' => 'taxonomy_term',
		'user' => 'user',
		'comment' => 'comment',
		'file' => 'file',
	];

	/**
	 * @var array<string, LegacyEntity>
	 */
	private array $entityViews = [];

	private const MEMBER_KEYS = [
		'always_process',
		'build_info',
		'buttons',
		'cache',
		'clicked_button',
		'complete form',
		'complete_form',
		'errors',
		'executed',
		'groups',
		'has_file_element',
		'input',
		'invalid_token',
		'limit_validation_errors',
		'method',
		'must_validate',
		'no_cache',
		'no_redirect',
		'process_input',
		'programmed',
		'programmed_bypass_access_check',
		'rebuild',
		'rebuild_info',
		'redirect',
		'storage',
		'submit_handlers',
		'submitted',
		'temporary',
		'triggering_element',
		'validate_handlers',
		'validation_complete',
		'values',
	];

	public function __construct(bool $errors = false)
	{
		static::setAnyErrors($errors);
	}

	public function offsetExists(mixed $offset): bool
	{
		if (in_array($offset, self::MEMBER_KEYS, true)) {
			return $this->offsetGet($offset) !== null;
		}
		return $this->has($offset) || $this->entityView($offset) !== null;
	}

	public function &offsetGet(mixed $offset): mixed
	{
		switch ($offset) {
			case 'complete_form':
			case 'complete form':
				return $this->getCompleteForm();
			case 'groups':
				return $this->getGroups();
			case 'input':
				return $this->getUserInput();
			case 'storage':
				return $this->getStorage();
			case 'clicked_button':
			case 'triggering_element':
				return $this->getTriggeringElement();
			case 'values':
				return $this->getValues();
			case 'build_info':
				// We do not use getBuildInfo due to references.
				return $this->build_info;
			case 'always_process':
				return $this->always_process;
			case 'buttons':
				return $this->buttons;
			case 'cache':
				return $this->cache;
			case 'errors':
				return $this->errors;
			case 'executed':
				return $this->executed;
			case 'has_file_element':
				return $this->has_file_element;
			case 'invalid_token':
				return $this->invalidToken;
			case 'limit_validation_errors':
				return $this->limit_validation_errors;
			case 'method':
				return $this->method;
			case 'must_validate':
				return $this->must_validate;
			case 'no_cache':
				return $this->no_cache;
			case 'no_redirect':
				return $this->no_redirect;
			case 'process_input':
				return $this->process_input;
			case 'programmed':
				return $this->programmed;
			case 'programmed_bypass_access_check':
				return $this->programmed_bypass_access_check;
			case 'rebuild':
				return $this->rebuild;
			case 'rebuild_info':
				return $this->rebuild_info;
			case 'redirect':
				return $this->redirect;
			case 'submit_handlers':
				return $this->submit_handlers;
			case 'submitted':
				return $this->submitted;
			case 'temporary':
				return $this->temporary;
			case 'validate_handlers':
				return $this->validate_handlers;
			case 'validation_complete':
				return $this->validation_complete;
			default:
				if (!$this->has($offset) && ($view = $this->entityView($offset)) !== null) {
					return $view;
				}
				return $this->get($offset);
		}
	}

	/**
	 * Gives the Drupal 7 view of the entity of an entity form, for `$form_state['node']`.
	 */
	private function entityView(mixed $offset): ?LegacyEntity
	{
		if (!is_string($offset) || !isset(self::ENTITY_KEYS[$offset])) {
			return null;
		}
		if (isset($this->entityViews[$offset])) {
			return $this->entityViews[$offset];
		}
		$form = $this->build_info['callback_object'] ?? null;
		$entity = $form instanceof EntityFormInterface ? $form->getEntity() : null;
		if (
			!($entity instanceof ContentEntityInterface) ||
			$entity->getEntityTypeId() !== self::ENTITY_KEYS[$offset]
		) {
			return null;
		}
		return $this->entityViews[$offset] = new LegacyEntity($entity);
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		switch ($offset) {
			case 'redirect':
				if ($value instanceof Url) {
					$this->redirect = $value;
				} elseif (
					is_string($value) &&
					($url = \Drupal::pathValidator()->getUrlIfValidWithoutAccessCheck($value))
				) {
					$this->redirect = $url;
				} elseif (is_array($value)) {
					$path = array_shift($value);
					if (
						is_string($path) &&
						($url = \Drupal::pathValidator()->getUrlIfValidWithoutAccessCheck($path))
					) {
						$options = array_shift($value) ?: [];
						$url->mergeOptions((array) $options);
						$this->redirect = $url;
					}
				}
				break;
			case 'rebuild':
				$this->setRebuild((bool) $value);
				break;
			case 'build_info':
				$this->setBuildInfo($value);
				break;
			case 'input':
				// null is no input yet, so the form builder reads the request
				$this->input = $value === null ? null : (array) $value;
				break;
			case 'values':
				$this->setValues((array) $value);
				break;
			case 'storage':
				$this->setStorage((array) $value);
				break;
			case 'complete_form':
			case 'complete form':
				$complete_form = (array) $value;
				$this->setCompleteForm($complete_form);
				break;
			case 'clicked_button':
			case 'triggering_element':
				$this->setTriggeringElement($value);
				break;
			case 'errors':
				$this->errors = (array) $value;
				if ($this->errors) {
					static::setAnyErrors();
				}
				break;
			case 'groups':
				$this->setGroups((array) $value);
				break;
			case 'buttons':
				$this->setButtons((array) $value);
				break;
			case 'rebuild_info':
				$this->setRebuildInfo((array) $value);
				break;
			case 'validate_handlers':
				$this->setValidateHandlers((array) $value);
				break;
			case 'submit_handlers':
				$this->setSubmitHandlers((array) $value);
				break;
			case 'temporary':
				$this->setTemporary((array) $value);
				break;
			case 'limit_validation_errors':
				$this->setLimitValidationErrors($value);
				break;
			case 'process_input':
				$this->setProcessInput((bool) $value);
				break;
			case 'programmed':
				$this->setProgrammed((bool) $value);
				break;
			case 'programmed_bypass_access_check':
				$this->setProgrammedBypassAccessCheck((bool) $value);
				break;
			case 'no_redirect':
				$this->disableRedirect((bool) $value);
				break;
			case 'always_process':
				$this->setAlwaysProcess((bool) $value);
				break;
			case 'must_validate':
				$this->setValidationEnforced((bool) $value);
				break;
			case 'has_file_element':
				$this->setHasFileElement((bool) $value);
				break;
			case 'invalid_token':
				$this->setInvalidToken($value);
				break;
			case 'validation_complete':
				$this->setValidationComplete((bool) $value);
				break;
			case 'submitted':
				if ($value) {
					$this->setSubmitted();
				} else {
					$this->submitted = false;
				}
				break;
			case 'executed':
				if ($value) {
					$this->setExecuted();
				} else {
					$this->executed = false;
				}
				break;
			case 'cache':
				// the setter throws on get requests, and d7 forms cache on get.
				$this->cache = (bool) $value;
				break;
			case 'no_cache':
				if ($value) {
					$this->disableCache();
				} else {
					$this->no_cache = false;
				}
				break;
			case 'method':
				$this->setMethod((string) $value);
				break;
			default:
				$this->set($offset, $value);
		}
	}

	public function offsetUnset(mixed $offset): void
	{
		NestedArray::unsetValue($this->storage, (array) $offset);
	}
}
