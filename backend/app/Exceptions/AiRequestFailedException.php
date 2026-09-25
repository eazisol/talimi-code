<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a call to the AI provider does not produce a usable result.
 */
class AiRequestFailedException extends RuntimeException {}
