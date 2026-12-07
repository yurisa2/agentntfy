<?php
declare(strict_types=1);

use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;

/* topic-storage: Lock files do not outlive their topics. */

function lock_msg(string $topic, string $body): Message
{
    return new Message($topic, $body, null, 3, [], null, time());
}

/** Repository whose lock GC runs on every write and delete. */
function always_gc_repo(string $dir): JsonTopicRepository
{
    return new class ($dir) extends JsonTopicRepository {
        protected function shouldCollectLocks(): bool
        {
            return true;
        }
    };
}

return [
    'deleting a topic removes its lock file' => function (): void {
        $dir = tmp_storage();
        $repo = new JsonTopicRepository($dir);
        $repo->append('scratch-1', lock_msg('scratch-1', 'x'));
        assert_true(is_file($dir . '/locks/scratch-1.lock'), 'lock file exists while the topic does');
        assert_true($repo->deleteTopic('scratch-1'), 'delete succeeds');
        assert_true(!is_file($dir . '/topics/scratch-1.json'), 'topic file gone');
        assert_true(!is_file($dir . '/locks/scratch-1.lock'), 'lock file gone');
        $repo->append('scratch-1', lock_msg('scratch-1', 'again'));
        assert_same(['again'], array_column($repo->getMessages('scratch-1'), 'message'), 're-created topic works');
        rm_tree($dir);
    },
    'purging an expired topic removes its lock file' => function (): void {
        $dir = tmp_storage();
        $repo = new JsonTopicRepository($dir, 1, 500, 3600);
        $repo->append('stale', lock_msg('stale', 'x'));
        touch($dir . '/topics/stale.json', time() - 7200);
        $repo->append('fresh', lock_msg('fresh', 'y'));
        assert_true(!is_file($dir . '/locks/stale.lock'), 'purged topic lost its lock file');
        assert_true(is_file($dir . '/locks/fresh.lock'), 'new topic has one');
        rm_tree($dir);
    },
    'GC removes old orphans only' => function (): void {
        $dir = tmp_storage();
        $repo = always_gc_repo($dir);
        $repo->append('live', lock_msg('live', 'x'));
        touch($dir . '/locks/live.lock', time() - 7200);           // old, but its topic exists
        touch($dir . '/locks/old-topic.lock', time() - 7200);      // old orphan
        touch($dir . '/locks/fresh-orphan.lock');                  // orphan, but too new
        touch($dir . '/locks/.create.lock', time() - 7200);        // never collected
        $repo->append('live', lock_msg('live', 'y'));              // triggers GC
        assert_true(!is_file($dir . '/locks/old-topic.lock'), 'old orphan collected');
        assert_true(is_file($dir . '/locks/live.lock'), 'lock of an existing topic kept');
        assert_true(is_file($dir . '/locks/fresh-orphan.lock'), 'young orphan kept');
        assert_true(is_file($dir . '/locks/.create.lock'), '.create.lock kept');
        rm_tree($dir);
    },
    'GC skips a lock someone holds' => function (): void {
        $dir = tmp_storage();
        touch($dir . '/locks/busy.lock', time() - 7200);
        $held = fopen($dir . '/locks/busy.lock', 'c');
        flock($held, LOCK_EX);
        always_gc_repo($dir)->append('other', lock_msg('other', 'x'));
        assert_true(is_file($dir . '/locks/busy.lock'), 'held lock not deleted');
        flock($held, LOCK_UN);
        fclose($held);
        rm_tree($dir);
    },
    'writer whose lock file vanished retries and stores its message' => function (): void {
        $dir = tmp_storage();
        $repo = new class ($dir) extends JsonTopicRepository {
            public int $removals = 0;
            protected function afterLockOpen(string $path): void
            {
                if ($this->removals < 2 && substr($path, -7) === '/t.lock') {
                    $this->removals++;
                    unlink($path); // another process deleted the lock file before we locked it
                }
            }
        };
        $repo->append('t', lock_msg('t', 'survives'));
        assert_same(2, $repo->removals, 'lock file was removed twice before locking');
        assert_same(['survives'], array_column($repo->getMessages('t'), 'message'), 'message stored after retries');
        assert_true(is_file($dir . '/locks/t.lock'), 'a fresh lock file is in place');
        rm_tree($dir);
    },
];
