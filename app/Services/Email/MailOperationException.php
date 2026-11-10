<?php

namespace App\Services\Email;

use RuntimeException;

/**
 * A mail failure whose message is safe to show to the owner or an agent
 * (never contains credentials or raw protocol transcripts).
 */
class MailOperationException extends RuntimeException {}
