<?php

declare(strict_types=1);

namespace Spora\Speech\Exceptions;

use RuntimeException;

/** A speech transcript could not be stored because its media asset was retired. */
final class TranscriptAssetUnavailableException extends RuntimeException {}
