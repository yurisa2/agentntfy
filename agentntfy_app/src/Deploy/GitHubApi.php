<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * What the deployer asks GitHub. Every method throws DeployError
 * (upstream_unavailable or invalid_release) when GitHub cannot answer.
 */
interface GitHubApi
{
    /** Whether $sha is in the history of the deploy branch. */
    public function isOnBranch(string $sha): bool;

    /** Whether the latest run of every required check concluded "success" for $sha. */
    public function checksPassed(string $sha): bool;

    /**
     * How $head relates to $base: "ahead" ($head contains $base and is newer),
     * "behind", "identical" or "diverged".
     */
    public function relation(string $base, string $head): string;

    /** Saves the .tar.gz archive of exactly $sha to $destination. */
    public function downloadArchive(string $sha, string $destination): void;
}
