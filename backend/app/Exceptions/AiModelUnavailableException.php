<?php

namespace App\Exceptions;

/**
 * Raised when a configured AI model is retired or unavailable to this API key.
 * GeminiService catches this internally so it can try the next Gemini model.
 */
class AiModelUnavailableException extends AiRequestFailedException {}
