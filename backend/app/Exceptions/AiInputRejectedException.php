<?php

namespace App\Exceptions;

/**
 * Raised when a model rejects the request itself (HTTP 400) rather than failing
 * to serve it. The dedicated transcribe endpoint is stricter about audio formats
 * and language codes than the general models, so GeminiService treats this as
 * "try the next model" instead of giving up on the lecture.
 */
class AiInputRejectedException extends AiRequestFailedException {}
