<?php

namespace App\Services\Fiscal;

use RuntimeException;

/**
 * A fiscal problem the operator can understand and fix. The message is safe to show on screen.
 */
class FiscalException extends RuntimeException {}
