<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when the AdSense OAuth flow cannot complete.
 *
 * The message is shown to the admin as is: it carries Google's error code and
 * the HTTP status at most, never a token, a secret nor a response body.
 */
class AdSenseOAuthException extends RuntimeException {}
