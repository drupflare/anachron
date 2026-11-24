<?php

declare(strict_types=1);

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;

// the page callback answers; PageCallbackController turns them into exceptions
const MENU_NOT_FOUND = 2;

const MENU_ACCESS_DENIED = 3;

const MENU_SITE_OFFLINE = 4;

const MENU_CONTEXT_NONE = 0x0000;

const MENU_CONTEXT_PAGE = 0x0001;

const MENU_CONTEXT_INLINE = 0x0002;

const MENU_MAX_DEPTH = 9;

// node and user classes are not autoloadable yet when this file loads, so these are literals
const NODE_NOT_PUBLISHED = 0;

const NODE_PUBLISHED = 1;

const NODE_ACCESS_ALLOW = 'allow';

const NODE_ACCESS_DENY = 'deny';

const NODE_ACCESS_IGNORE = null;

const FIELD_CARDINALITY_UNLIMITED = FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED;

const FIELD_BEHAVIOR_NONE = 0x0001;

const FIELD_BEHAVIOR_DEFAULT = 0x0002;

const FIELD_BEHAVIOR_CUSTOM = 0x0004;

const FIELD_LOAD_CURRENT = 'FIELD_LOAD_CURRENT';

const FIELD_LOAD_REVISION = 'FIELD_LOAD_REVISION';

// Drupal 7 numbered roles; Drupal 11 keys them by machine name
const DRUPAL_ANONYMOUS_RID = 'anonymous';

const DRUPAL_AUTHENTICATED_RID = 'authenticated';

const DRUPAL_BOOTSTRAP_FULL = 7;

const DRUPAL_CORE_COMPATIBILITY = '7.x';

const DRUPAL_MINIMUM_PHP = '5.2.4';

// the version of the core the code runs on, not 7.x
const VERSION = Drupal::VERSION;

const LANGUAGE_TYPE_CONTENT = LanguageInterface::TYPE_CONTENT;

const LANGUAGE_TYPE_INTERFACE = LanguageInterface::TYPE_INTERFACE;

const USERNAME_MAX_LENGTH = 60;

const SCHEMA_UNINSTALLED = -1;

const IMAGE_STORAGE_DEFAULT = 4;

const MAIL_LINE_ENDINGS = "\n";

const UNICODE_MULTIBYTE = 1;

const STREAM_WRAPPERS_ALL = StreamWrapperInterface::ALL;

const STREAM_WRAPPERS_LOCAL = StreamWrapperInterface::LOCAL;

const STREAM_WRAPPERS_READ = StreamWrapperInterface::READ;

const STREAM_WRAPPERS_WRITE = StreamWrapperInterface::WRITE;

const STREAM_WRAPPERS_VISIBLE = StreamWrapperInterface::VISIBLE;

const STREAM_WRAPPERS_LOCAL_HIDDEN = StreamWrapperInterface::LOCAL_HIDDEN;

const STREAM_WRAPPERS_WRITE_VISIBLE = StreamWrapperInterface::WRITE_VISIBLE;

const STREAM_WRAPPERS_READ_VISIBLE = StreamWrapperInterface::READ_VISIBLE;

const STREAM_WRAPPERS_LOCAL_NORMAL = StreamWrapperInterface::LOCAL_NORMAL;

const UPDATE_NOT_SECURE = 1;

const UPDATE_REVOKED = 2;

const UPDATE_NOT_SUPPORTED = 3;

const UPDATE_NOT_CURRENT = 4;

const UPDATE_CURRENT = 5;
