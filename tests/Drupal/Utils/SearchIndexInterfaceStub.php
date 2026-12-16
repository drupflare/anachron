<?php

declare(strict_types=1);

namespace Drupal\search;

interface SearchIndexInterface
{
	public function index($type, $sid, $langcode, $text, $update_weights = true);

	public function clear($type = null, $sid = null, $langcode = null);

	public function markForReindex($type = null, $sid = null, $langcode = null);

	public function updateWordWeights(array $words);
}
