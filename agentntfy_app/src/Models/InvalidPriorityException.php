<?php
declare(strict_types=1);

namespace AgentNtfy\Models;

use InvalidArgumentException;

/** An explicitly supplied priority (X-Priority, ?priority=, JSON field) was not recognized. */
class InvalidPriorityException extends InvalidArgumentException
{
}
