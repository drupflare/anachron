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
} from './return-types';
export { tokenize, type PhpToken } from './php-tokens';
export {
	HOOK_DISPATCHERS,
	renameCollisions,
	type CollisionOptions,
	type CollisionRefused,
	type CollisionRenamed,
	type CollisionResult
} from './collisions';
export {
	rewriteDeprecations,
	type DeprecationOptions,
	type DeprecationRefused,
	type DeprecationResult
} from './deprecations';
