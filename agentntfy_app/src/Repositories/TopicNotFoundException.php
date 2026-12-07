<?php
declare(strict_types=1);

namespace AgentNtfy\Repositories;

use RuntimeException;

/** The operation needs an existing topic file; maps to 404 topic_not_found. */
class TopicNotFoundException extends RuntimeException
{
}
