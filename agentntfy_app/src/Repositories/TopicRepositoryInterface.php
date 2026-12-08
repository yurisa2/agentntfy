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
     * Publishes a message (creating the topic if needed) and returns the stored record.
     * An idempotency_key already retained returns that message without writing; a
     * retained sequence_id is updated in place (same id, moved to the end).
     *
     * @return array<string, mixed>
     * @throws TopicLimitException when creating a new topic would exceed MAX_TOPICS
     */
    public function append(string $topic, Message $message): array;

    /**
     * Returns retained messages, oldest first. Shorthand for getMessagesForTopics([$topic], ...).
     *
     * @param array{tags?: array<int, string>, priorities?: array<int, int>, title?: ?string, sender?: ?string, reply_to?: ?string} $filters
     * @return array<int, array<string, mixed>>
     */
    public function getMessages(string $topic, string $since = 'all', array $filters = [], ?int $limit = null): array;

    /**
     * Retained messages of several topics merged by (time, id) (one topic keeps storage order).
     * $since: 'all' | 'latest' | message id | unix timestamp (1-11 digits) | duration (30s, 10m, 2h, 1d).
     * Order: id cursor (unknown id = all) or timestamp/duration -> filters -> 'latest' -> limit (last N).
     *
     * @param array<int, string> $topics
     * @return array<int, array<string, mixed>>
     */
    public function getMessagesForTopics(array $topics, string $since = 'all', array $filters = [], ?int $limit = null): array;

    /**
     * One page of a poll: the getMessagesForTopics() window, cut before message id $before
     * (not retained = empty page), newest first when $newestFirst. 'next_before' is the id of
     * the oldest message returned when $limit left older matching messages out, else null.
     *
     * @param array<int, string> $topics
     * @return array{messages: array<int, array<string, mixed>>, next_before: ?string}
     */
    public function getMessagePage(array $topics, string $since, array $filters, ?int $limit, ?string $before, bool $newestFirst): array;

    /**
     * Claims message $id for $agent for $ttl seconds.
     * Returns ['status' => 'ok', 'message' => record] | ['status' => 'conflict', 'claimed_by', 'claim_expires_at']
     * | ['status' => 'message_not_found'].
     *
     * @throws TopicNotFoundException
     */
    public function claim(string $topic, string $id, string $agent, int $ttl): array;

    /** @return array{version: int, updated_at: ?int, state: array} version 0 and [] when unset */
    public function getState(string $topic): array;

    /**
     * Replaces the topic state unless $expectedVersion (null = unconditional) differs from
     * the current version. Returns the state view plus 'status' => 'ok' | 'mismatch'.
     *
     * @throws TopicLimitException
     */
    public function putState(string $topic, array $state, ?string $expectedVersion): array;

    /** @return array<int, array{agent: string, status: string, task?: string, last_seen: int}> seen within $ttl */
    public function getPresence(string $topic, int $ttl): array;

    /**
     * Records a heartbeat. Returns ['status' => 'ok', 'agents' => [...]] or ['status' => 'full'].
     *
     * @throws TopicLimitException
     */
    public function putPresence(string $topic, string $agent, string $status, ?string $task, int $ttl, int $maxAgents): array;

    public function exists(string $topic): bool;

    /**
     * @return array<int, array{topic: string, updated_at: int}> newest first
     */
    public function listTopics(): array;

    /** Returns false when the topic does not exist. */
    public function deleteTopic(string $topic): bool;

    public function isWritable(): bool;
}
