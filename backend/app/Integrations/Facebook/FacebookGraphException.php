<?php

namespace App\Integrations\Facebook;

use RuntimeException;

/** Message is safe to show in the admin: it is Graph's own error text, never a token. */
class FacebookGraphException extends RuntimeException {}
