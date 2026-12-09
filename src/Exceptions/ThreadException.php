<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Exceptions;

use RuntimeException;

/**
 * Base of the errors of conversation state. A node that throws one is not retried: the same state would fail again.
 */
abstract class ThreadException extends RuntimeException {}
