<?php
declare(strict_types=1);

use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;
use AgentNtfy\Repositories\TopicLimitException;

/* topic-storage: Message expiry by age (MESSAGE_TTL). */

function ttl_msg(string $topic, string $body, int $time): Message
{
    return new Message($topic, $body, null, 3, [], null, $time);
}

return [
    'expired messages are never returned' => function (): void {
        $dir = tmp_storage();
        $now = time();
        $repo = new JsonTopicRepository($dir, 100, 500, 3600, function () use ($now): int {
            return $now;
        });
        $repo->append('dev-chat', ttl_msg('dev-chat', 'old', $now - 7200));
        $repo->append('dev-chat', ttl_msg('dev-chat', 'new', $now - 60));
        $bodies = array_column($repo->getMessages('dev-chat'), 'message');
        assert_same(['new'], $bodies, 'only the fresh message');
        assert_same([], $repo->getMessages('dev-chat', 'latest', ['title' => 'none']), 'filters still apply');
        rm_tree($dir);
    },
    'expired messages are pruned from storage on the next write' => function (): void {
        $dir = tmp_storage();
        $now = time();
        $plain = new JsonTopicRepository($dir);
        $plain->append('t', ttl_msg('t', 'old', $now - 7200));
        $ttl = new JsonTopicRepository($dir, 100, 500, 3600);
        $ttl->append('t', ttl_msg('t', 'fresh', $now));
        $stored = json_decode((string) file_get_contents($dir . '/topics/t.json'), true)['messages'];
        assert_same(['fresh'], array_column($stored, 'message'), 'old message gone from disk');
        rm_tree($dir);
    },
    'TTL 0 keeps everything (MVP behaviour)' => function (): void {
        $dir = tmp_storage();
        $repo = new JsonTopicRepository($dir, 100, 500, 0);
        $repo->append('t', ttl_msg('t', 'ancient', 1000));
        assert_same(['ancient'], array_column($repo->getMessages('t'), 'message'));
        assert_same(1, count($repo->listTopics()));
        rm_tree($dir);
    },
    'fully expired topics are hidden from the list' => function (): void {
        $dir = tmp_storage();
        (new JsonTopicRepository($dir))->append('stale', ttl_msg('stale', 'x', time()));
        touch($dir . '/topics/stale.json', time() - 7200);
        (new JsonTopicRepository($dir))->append('fresh', ttl_msg('fresh', 'y', time()));
        $repo = new JsonTopicRepository($dir, 100, 500, 3600);
        assert_same(['fresh'], array_column($repo->listTopics(), 'topic'));
        rm_tree($dir);
    },
    'a fully expired topic frees its MAX_TOPICS slot' => function (): void {
        $dir = tmp_storage();
        $repo = new JsonTopicRepository($dir, 1, 500, 3600);
        $repo->append('stale', ttl_msg('stale', 'x', time() - 7200));
        touch($dir . '/topics/stale.json', time() - 7200);
        $repo->append('newcomer', ttl_msg('newcomer', 'hi', time()));
        assert_true(!is_file($dir . '/topics/stale.json'), 'stale topic purged');
        assert_same(['newcomer'], array_column($repo->listTopics(), 'topic'));
        rm_tree($dir);
    },
    'live topics still count toward MAX_TOPICS' => function (): void {
        $dir = tmp_storage();
        $repo = new JsonTopicRepository($dir, 1, 500, 3600);
        $repo->append('live', ttl_msg('live', 'x', time()));
        assert_throws(TopicLimitException::class, function () use ($repo): void {
            $repo->append('second', ttl_msg('second', 'y', time()));
        });
        rm_tree($dir);
    },
];
