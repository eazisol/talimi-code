<?php

namespace App\Exceptions;

/**
 * Raised when one transcription model succeeds technically but produces no text.
 * GeminiService catches this internally so it can try the next Gemini model.
 */
class AiEmptyTranscriptionException extends AiRequestFailedException {}
