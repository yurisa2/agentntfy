<?php
declare(strict_types=1);

namespace AgentNtfy\Models;

use InvalidArgumentException;

/** A publish or coordination field failed validation; maps to 400 invalid_parameter. */
class InvalidParameterException extends InvalidArgumentException
{
}
