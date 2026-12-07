<?php
declare(strict_types=1);

use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;
use AgentNtfy\Repositories\TopicLimitException;

$withRepo = static function (callable $fn, int $maxTopics = 100, int $maxMessages = 500): void {
    $dir = tmp_storage();
    try {
        $fn(new JsonTopicRepository($dir, $maxTopics, $maxMessages), $dir);
    } finally {
        rm_tree($dir);
    }
};
$msg = static function (string $topic, string $body, array $opts = []): Message {
    return new Message($topic, $body, $opts['title'] ?? null, $opts['priority'] ?? 3, $opts['tags'] ?? [], $opts['id'] ?? null, $opts['time'] ?? null);
};
$ids = static function (array $messages): array {
    return array_map(static function (array $m): string { return $m['id']; }, $messages);
};

return [
    'first publish creates the topic' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir) use ($msg): void {
            $rec = $repo->append('fresh', $msg('fresh', 'hello'));
            assert_same('hello', $rec['message']);
            assert_true(is_file("$dir/topics/fresh.json"));
            $file = json_decode((string) file_get_contents("$dir/topics/fresh.json"), true);
            assert_same('fresh', $file['topic']);
            assert_same(1, count($file['messages']));
            assert_same([], glob("$dir/topics/.*.tmp") ?: [], 'no temp files left');
        });
    },
    'nonexistent topic reads as empty without creating files' => function () use ($withRepo): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir): void {
            assert_same([], $repo->getMessages('never-used'));
            assert_same(false, is_file("$dir/locks/never-used.lock"));
        });
    },
    'topic cap rejects new topics with no files left behind' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir) use ($msg): void {
            $repo->append('topic-1', $msg('topic-1', 'a'));
            $repo->append('topic-2', $msg('topic-2', 'b'));
            assert_throws(TopicLimitException::class, function () use ($repo, $msg): void {
                $repo->append('topic-3', $msg('topic-3', 'c'));
            });
            assert_same(false, is_file("$dir/topics/topic-3.json"));
            assert_same(false, is_file("$dir/locks/topic-3.lock"), 'no lock file for rejected topic');
        }, 2);
    },
    'existing topic stays writable at the cap' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg): void {
            $repo->append('topic-1', $msg('topic-1', 'a'));
            $repo->append('topic-2', $msg('topic-2', 'b'));
            $repo->append('topic-1', $msg('topic-1', 'again'));
            assert_same(2, count($repo->getMessages('topic-1')));
        }, 2);
    },
    'FIFO eviction keeps the newest messages' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            foreach (['m1', 'm2', 'm3', 'm4'] as $id) {
                $repo->append('small', $msg('small', $id, ['id' => $id]));
            }
            assert_same(['m2', 'm3', 'm4'], $ids($repo->getMessages('small')));
        }, 100, 3);
    },
    'corrupt file is quarantined on publish' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir) use ($msg): void {
            file_put_contents("$dir/topics/broken.json", '{"topic":"broken","messages":[{"id":');
            $repo->append('broken', $msg('broken', 'fresh start'));
            $all = $repo->getMessages('broken');
            assert_same(1, count($all));
            assert_same('fresh start', $all[0]['message']);
            assert_same(1, count(glob("$dir/corrupt/broken.*.json") ?: []), 'quarantined copy');
        });
    },
    'corrupt file is quarantined on poll' => function () use ($withRepo): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir): void {
            file_put_contents("$dir/topics/broken.json", 'not json');
            assert_same([], $repo->getMessages('broken'));
            assert_same(false, is_file("$dir/topics/broken.json"));
            assert_same(1, count(glob("$dir/corrupt/broken.*.json") ?: []));
        });
    },
    'delete removes the topic and its lock file' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir) use ($msg): void {
            $repo->append('temp-sprint', $msg('temp-sprint', 'x'));
            assert_same(true, $repo->deleteTopic('temp-sprint'));
            assert_same(false, is_file("$dir/topics/temp-sprint.json"));
            assert_same(false, is_file("$dir/locks/temp-sprint.lock"), 'lock file removed (harden-abuse-limits)');
            assert_same(false, $repo->deleteTopic('temp-sprint'), 'second delete reports missing');
            $repo->append('temp-sprint', $msg('temp-sprint', 'again'));
            assert_same(1, count($repo->getMessages('temp-sprint')), 'republish after delete');
        });
    },
    'listTopics is index-free and newest first' => function () use ($withRepo, $msg): void {
        $withRepo(function (JsonTopicRepository $repo, string $dir) use ($msg): void {
            $repo->append('topic-a', $msg('topic-a', 'a'));
            $repo->append('topic-b', $msg('topic-b', 'b'));
            touch("$dir/topics/topic-a.json", time() - 100);
            $list = $repo->listTopics();
            assert_same(['topic-b', 'topic-a'], array_column($list, 'topic'));
            assert_same(['topic', 'updated_at'], array_keys($list[0]));
            assert_same(false, is_file("$dir/topics_index.json"));
            $repo->deleteTopic('topic-a');
            assert_same(['topic-b'], array_column($repo->listTopics(), 'topic'));
        });
    },
    'since id returns later messages; evicted id returns all' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            foreach (['m1', 'm2', 'm3', 'm4', 'm5', 'm6'] as $id) {
                $repo->append('dev-chat', $msg('dev-chat', $id, ['id' => $id]));
            }
            assert_same(['m4', 'm5', 'm6'], $ids($repo->getMessages('dev-chat', 'all')));
            assert_same(['m6'], $ids($repo->getMessages('dev-chat', 'm5')));
            assert_same([], $ids($repo->getMessages('dev-chat', 'm6')));
            assert_same(['m4', 'm5', 'm6'], $ids($repo->getMessages('dev-chat', 'm1')), 'evicted id');
            assert_same(['m6'], $ids($repo->getMessages('dev-chat', 'latest')));
        }, 100, 3);
    },
    'since timestamp is inclusive; 12-digit ids are not timestamps' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            $repo->append('ts', $msg('ts', 'a', ['id' => 'a', 'time' => 100]));
            $repo->append('ts', $msg('ts', 'b', ['id' => '123456789012', 'time' => 200]));
            $repo->append('ts', $msg('ts', 'c', ['id' => 'c', 'time' => 300]));
            assert_same(['123456789012', 'c'], $ids($repo->getMessages('ts', '200')));
            assert_same(['c'], $ids($repo->getMessages('ts', '123456789012')), 'numeric id treated as id');
        });
    },
    'filters apply before since=latest' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            $repo->append('dev-chat', $msg('dev-chat', 'one', ['id' => 'm1', 'tags' => ['blocker']]));
            $repo->append('dev-chat', $msg('dev-chat', 'two', ['id' => 'm2', 'tags' => ['info']]));
            assert_same(['m1'], $ids($repo->getMessages('dev-chat', 'latest', ['tags' => ['blocker']])));
            assert_same(['m1'], $ids($repo->getMessages('dev-chat', 'all', ['tags' => ['BLOCKER']])), 'case-insensitive');
        });
    },
    'priority filter matches any, tags must all match, title exact' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            $repo->append('f', $msg('f', '1', ['id' => 'p2', 'priority' => 2, 'tags' => ['a']]));
            $repo->append('f', $msg('f', '2', ['id' => 'p4', 'priority' => 4, 'tags' => ['a', 'b'], 'title' => 'Done']));
            $repo->append('f', $msg('f', '3', ['id' => 'p5', 'priority' => 5, 'tags' => ['b']]));
            assert_same(['p4', 'p5'], $ids($repo->getMessages('f', 'all', ['priorities' => [4, 5]])));
            assert_same(['p4'], $ids($repo->getMessages('f', 'all', ['tags' => ['a', 'b']])));
            assert_same(['p4'], $ids($repo->getMessages('f', 'all', ['title' => 'Done'])));
            assert_same([], $ids($repo->getMessages('f', 'all', ['title' => 'done'])));
        });
    },
    'id cursor is resolved before filters' => function () use ($withRepo, $msg, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($msg, $ids): void {
            $repo->append('c', $msg('c', '1', ['id' => 'x1', 'tags' => ['info']]));
            $repo->append('c', $msg('c', '2', ['id' => 'x2', 'tags' => ['blocker']]));
            assert_same(['x2'], $ids($repo->getMessages('c', 'x1', ['tags' => ['blocker']])), 'cursor id need not match the filter');
        });
    },
    'storage writability is reported' => function () use ($withRepo): void {
        $withRepo(function (JsonTopicRepository $repo): void {
            assert_same(true, $repo->isWritable());
        });
        assert_same(false, (new JsonTopicRepository('/nonexistent/storage'))->isWritable());
    },
];
