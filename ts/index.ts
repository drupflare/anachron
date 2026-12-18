export {
	addReturnTypes,
	addWritten,
	CORE_TABLE,
	emptyReport,
	indexClasses,
	receiptOf,
	REFUSALS_LISTED,
	returnTypesOff,
	rewriteSource,
	type ClassInfo,
	type ModuleSource,
	type Refusal,
	type ReturnTypeReport,
	type ReturnTypeTable
} from './return-types.js';
export { tokenize, type PhpToken } from './php-tokens.js';
export {
	HOOK_DISPATCHERS,
	renameCollisions,
	type CollisionOptions,
	type CollisionRefused,
	type CollisionRenamed,
	type CollisionResult
} from './collisions.js';
export {
	rewriteDeprecations,
	type DeprecationOptions,
	type DeprecationRefused,
	type DeprecationResult
} from './deprecations.js';
export {
	rewriteCreateFunction,
	type CreateFunctionRefused,
	type CreateFunctionResult
} from './create-function.js';
export {
	dedupeYamlKeys,
	type YamlDuplicateRefused,
	type YamlDuplicateResult
} from './yaml-duplicates.js';
export {
	rewriteServicePhp,
	rewriteServiceYaml,
	type ServiceDriftRefused,
	type ServiceDriftResult
} from './service-drift.js';
