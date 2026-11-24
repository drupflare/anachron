# Supported Hooks

Class names are relative to `Drupflare\Anachron\Drupal`.

## `hook_menu`

Converts the Drupal 7 menu hook into routes and menu link plugins. `Routing\HookMenuRoutes` builds the routes and `Plugin\Derivative\MenuLinkDeriver` builds the menu links.

A normal route uses `Controller\PageCallbackController`. A route whose callback is `drupal_get_form` uses `Controller\DrupalGetFormController`. See [Form API](supported-apis.md#form-api).

Local tasks are supported, and `hook_menu_local_tasks_alter` is described below. Local actions are not, and `hook_admin_paths_alter` is not supported either: `Routing\HookAdminPaths` stores the paths of routes that carry the `_admin_route` option and never calls the hook.

## `hook_menu_local_tasks_alter`

Drupal 7 called it as `(&$data, $router_item, $root_path)`. Drupal 11 calls it as `(&$data, $route_name, $cacheability)`. `Extension\LegacyAlterModuleHandler` decorates the module handler and sends this one alter to `Menu\LegacyLocalTasksAlter`. An implementation whose second parameter is named `route_name` or typed `string` gets the Drupal 11 arguments. Any other gets the Drupal 7 ones: the tabs rebuilt as `menu_local_task` render arrays by level, an empty `actions` list, the router item and the root path with `{name}` segments written as `%`.

What comes back is folded into the Drupal 11 tabs. A tab the module removed is removed. A tab it added is added only when its path is routed and the access check allows it; otherwise it is dropped and recorded as refused. A changed title or weight is kept. Local actions the module adds are not applied, because Drupal 11 builds actions in another manager; each one is recorded as refused. Themes that implement the alter are not called.

## `hook_node_info`

Drupal 11 has no such hook. `node_types_rebuild()` calls it, runs `hook_node_info_alter`, and creates a node type config entity for each declared type that does not exist yet. `has_title`, `title_label`, `has_body` and `locked` have no counterpart and are recorded as not applied.

## Field Hooks

| hook                  | handled by                                                       |
| --------------------- | ---------------------------------------------------------------- |
| `hook_field_info`     | `Plugin\Derivative\FieldItemDeriver::getDerivativeDefinitions()` |
| `hook_field_schema`   | `Plugin\Field\FieldType\FieldItem::schema()`                     |
| `hook_field_is_empty` | `Plugin\Field\FieldType\FieldItem::isEmpty()`                    |
| `hook_field_validate` | `Plugin\Field\FieldType\FieldItemList::validate()`               |

## `hook_permission`

`User\HookPermissions` decorates the permission provider and invokes the hook.

## Block Hooks

| hook                   | handled by                                                   |
| ---------------------- | ------------------------------------------------------------ |
| `hook_block_info`      | `Plugin\Derivative\BlockDeriver::getDerivativeDefinitions()` |
| `hook_block_view`      | `Plugin\Block\Block::build()`                                |
| `hook_block_configure` | `Plugin\Block\Block::blockForm()`                            |
| `hook_block_save`      | `Plugin\Block\Block::blockSubmit()`                          |

## `hook_init` and `hook_exit`

Run from `EventSubscriber\HookInit` and `EventSubscriber\HookExit`.
