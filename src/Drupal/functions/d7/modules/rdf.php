<?php

/**
 * @file
 * Drupal 7 functions from modules/rdf.
 */

declare(strict_types=1);

if (!function_exists('rdf_get_namespaces')) {
	/**
	 * Returns the RDF namespaces, as Drupal 7's rdf_get_namespaces() did.
	 *
	 * The default namespaces of Drupal 7's rdf module are merged with hook_rdf_namespaces()
	 * implementations. A prefix with conflicting URIs is dropped.
	 *
	 * @return array<string, string>
	 *   The namespace URIs keyed by prefix.
	 */
	function rdf_get_namespaces()
	{
		$defaults = [
			'content' => 'http://purl.org/rss/1.0/modules/content/',
			'dc' => 'http://purl.org/dc/terms/',
			'foaf' => 'http://xmlns.com/foaf/0.1/',
			'og' => 'http://ogp.me/ns#',
			'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
			'sioc' => 'http://rdfs.org/sioc/ns#',
			'sioct' => 'http://rdfs.org/sioc/types#',
			'skos' => 'http://www.w3.org/2004/02/skos/core#',
			'xsd' => 'http://www.w3.org/2001/XMLSchema#',
		];
		$rdf_namespaces = array_merge_recursive(
			$defaults,
			Drupal::moduleHandler()->invokeAll('rdf_namespaces'),
		);
		foreach ($rdf_namespaces as $prefix => $uri) {
			if (is_array($uri)) {
				if (count(array_unique($uri)) === 1) {
					$rdf_namespaces[$prefix] = $uri[0];
				} else {
					unset($rdf_namespaces[$prefix]);
				}
			}
		}
		return $rdf_namespaces;
	}
}

if (!function_exists('rdf_rdfa_attributes')) {
	/**
	 * Builds RDFa attributes from a mapping, as Drupal 7's rdf_rdfa_attributes() did.
	 *
	 * @param array $mapping
	 *   The RDF mapping with 'type', 'predicates', and optional 'callback' and 'datatype'.
	 * @param mixed $data
	 *   The value passed through the mapping's callback.
	 *
	 * @return array|null
	 *   The attributes, or null for an unknown mapping type.
	 */
	function rdf_rdfa_attributes($mapping, $data = null)
	{
		$type = $mapping['type'] ?? 'property';
		$attributes = null;

		switch ($type) {
			case 'rel':
			case 'rev':
				$attributes[$type] = $mapping['predicates'];
				break;

			case 'property':
				$attributes['property'] = $mapping['predicates'];
				if (
					isset($data) &&
					isset($mapping['callback']) &&
					function_exists($mapping['callback'])
				) {
					$callback = $mapping['callback'];
					$attributes['content'] = $callback($data);
				}
				if (isset($mapping['datatype'])) {
					$attributes['datatype'] = $mapping['datatype'];
				}
				break;
		}

		return $attributes;
	}
}
