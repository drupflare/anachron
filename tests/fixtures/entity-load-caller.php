<?php

// stands in for a caller named get_result_entities(); entity_load() must not wrap for it
function get_result_entities(array $ids): array
{
	return entity_load('node', $ids);
}
