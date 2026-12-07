<?php
declare(strict_types=1);

namespace AgentNtfy\Repositories;

use AgentNtfy\Models\Message;

/**
 * Storage contract for topics. JsonTopicRepository is the default; a
 * PdoMysqlTopicRepository can implement the same contract if file locking on
 * network storage ever proves unreliable.
 */
interface TopicRepositoryInterface
{
    /**
     * Appends a message (creating the topic if needed) and returns the stored record.
     *
     * @return array<string, mixed>
     * @throws TopicLimitException when creating a new topic would exceed MAX_TOPICS
     */
    public function append(string $topic, Message $message): array;

    /**
     * Returns retained messages, oldest first.
     * $since: 'all' | 'latest' | message id | unix timestamp (1-11 digits).
     * Order: id cursor (on the full retained list; unknown id = all) -> timestamp cursor
     * -> filters (tags all-match, priorities any-match, exact title) -> 'latest'.
     *
     * @param array{tags?: array<int, string>, priorities?: array<int, int>, title?: ?string} $filters
     * @return array<int, array<string, mixed>>
     */
    public function getMessages(string $topic, string $since = 'all', array $filters = []): array;

    /**
     * @return array<int, array{topic: string, updated_at: int}> newest first
     */
    public function listTopics(): array;

    /** Returns false when the topic does not exist. */
    public function deleteTopic(string $topic): bool;

    public function isWritable(): bool;
}
