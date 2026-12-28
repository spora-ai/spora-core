<?php

declare(strict_types=1);

namespace Spora\Agents\Exceptions;

use RuntimeException;

/** The prepared model request no longer belongs to the active turn. */
final class StaleTurnException extends RuntimeException {}
