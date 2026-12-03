<?php

declare(strict_types=1);

namespace Spora\Services\Exceptions;

use RuntimeException;

/**
 * Thrown when an edit is re-checked against the agent's current principal
 * inside the write transaction and the caller no longer may edit here —
 * for example after a concurrent transfer to a group that denies member
 * edits. The transaction is rolled back so a revoked edit cannot commit.
 */
final class EditPermissionLostException extends RuntimeException {}
