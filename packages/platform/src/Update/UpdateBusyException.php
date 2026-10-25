<?php

namespace Anvil\Platform\Update;

/**
 * The backup before an update did not start because another backup or restore
 * was running. Nothing is wrong; the update can be tried again in a minute.
 */
class UpdateBusyException extends UpdateException {}
