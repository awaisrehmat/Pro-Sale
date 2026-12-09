<?php

namespace App\Domain\Accounting\Exceptions;

use RuntimeException;

class IdempotencyConflictException extends RuntimeException {}
