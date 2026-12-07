<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

/**
 * Write limits for non-admin writes (publish, claim, state, presence): first the
 * bucket per client IP and topic, then (only if that allowed) the per-topic ceiling
 * shared by all clients, which forged client IPs can't dodge. Reports the tighter
 * bucket in X-RateLimit-* headers; sends 429 and returns false when a bucket refuses.
 */
class WriteLimits
{
    private ?RateLimiter $clientLimiter;
    private ?RateLimiter $topicLimiter;
    private string $clientIp;

    public function __construct(?RateLimiter $clientLimiter, ?RateLimiter $topicLimiter, string $clientIp)
    {
        $this->clientLimiter = $clientLimiter;
        $this->topicLimiter = $topicLimiter;
        $this->clientIp = $clientIp;
    }

    public function allow(bool $isAdmin, string $topic): bool
    {
        if ($isAdmin) {
            return true;
        }
        $state = null;
        if ($this->clientLimiter !== null) {
            $state = $this->clientLimiter->consume('write:' . $this->clientIp . ':' . $topic);
        }
        if ($this->topicLimiter !== null && ($state === null || $state['retry'] === 0)) {
            $topicState = $this->topicLimiter->consume('topic:' . $topic);
            if ($state === null || $topicState['retry'] > 0 || $topicState['remaining'] < $state['remaining']) {
                $state = $topicState;
            }
        }
        if ($state === null) {
            return true;
        }
        header('X-RateLimit-Limit: ' . $state['limit']);
        header('X-RateLimit-Remaining: ' . $state['remaining']);
        header('X-RateLimit-Reset: ' . $state['reset']);
        if ($state['retry'] > 0) {
            header('Retry-After: ' . $state['retry']);
            Response::error('rate_limited', 429);
            return false;
        }
        return true;
    }
}
