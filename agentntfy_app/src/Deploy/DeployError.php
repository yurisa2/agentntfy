<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * A deploy step that failed with a known API error: carries the error code and
 * HTTP status the deploy endpoint answers with, plus an internal cause for the log.
 */
class DeployError extends \RuntimeException
{
    private string $errorCode;
    private int $httpStatus;

    public function __construct(string $errorCode, int $httpStatus, string $cause = '')
    {
        parent::__construct($cause !== '' ? $cause : $errorCode);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public static function upstream(string $cause): self
    {
        return new self('upstream_unavailable', 502, $cause);
    }

    public static function invalidRelease(string $cause): self
    {
        return new self('invalid_release', 502, $cause);
    }
}
