export { adaptTree, type Adapted, type AdaptOptions } from './adapt.js';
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
export { rewriteIncludes } from './legacy-include.js';
export { rewriteImports, type ImportRefused, type ImportResult } from './legacy-import.js';
export { rewriteDisplayOptions } from './legacy-display.js';
export { rewriteConfigExport } from './legacy-config-export.js';
export { rewriteDispatch } from './legacy-dispatch.js';
export { rewriteAddIndex } from './legacy-add-index.js';
export { rewriteDbSelect } from './legacy-db-select.js';
export { HOOK_INFO_SUFFIX, rewriteHookInfo } from './legacy-hook-info.js';
export {
	D7_ARRAY_CALLS,
	rewriteSyntax,
	type SyntaxOptions,
	type SyntaxRefused,
	type SyntaxResult
} from './syntax-rewriter.js';
export {
	indexParameterTypes,
	parameterTypeIndex,
	rewriteParameterTypes,
	type ParameterIndex
} from './parameter-type.js';
export {
	parseInfoFormat,
	type PhpArray,
	type PhpKey,
	type PhpValue
} from './drupal-info-format.js';
export {
	convertInfo,
	dependencyName,
	kindOf,
	toYaml,
	type InfoConversion
} from './legacy-info-converter.js';
export {
	rewriteTree,
	type TreeConverted,
	type TreeInfo,
	type TreeOptions,
	type TreeRefused,
	type TreeReport,
	type TreeResult
} from './rewrite-tree.js';
export { rewriteCalls } from './joomla-calls.js';
export { rewriteJoomlaVersion } from './joomla-version.js';
export {
	governs as joomla3Governs,
	isJoomla3,
	namesJoomla4,
	isManifest as isJoomlaManifest
} from './joomla3-manifest.js';
export { LOAD_VERSION } from './load-version.js';
export {
	buildContext,
	createLoader,
	needsRewrite,
	rewriteFile,
	type AliasDir,
	type FileContext,
	type FileOutput,
	type FileRewrite,
	type IndexEntry,
	type InfoFacts,
	type LoadContext,
	type Loader
} from './load.js';
export {
	coreCollisions,
	locate,
	matchNames,
	moduleSymbols,
	type Collision,
	type Symbols
} from './core-collisions.js';
