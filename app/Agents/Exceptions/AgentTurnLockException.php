<?php

declare(strict_types=1);

namespace Spora\Agents\Exceptions;

use RuntimeException;

/** The agent turn could not acquire its ownership transfer guard. */
final class AgentTurnLockException extends RuntimeException {}
