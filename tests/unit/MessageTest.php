<?php
declare(strict_types=1);

use AgentNtfy\Models\InvalidPriorityException;
use AgentNtfy\Models\Message;

return [
    'ids are 12 alphanumeric chars and unique' => function (): void {
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $id = Message::generateId();
            assert_true(preg_match('/^[0-9A-Za-z]{12}$/', $id) === 1, "bad id $id");
            $seen[$id] = true;
        }
        assert_same(2000, count($seen), 'ids unique');
    },
    'id characters are roughly uniform (no modulo bias toward 0-7)' => function (): void {
        $counts = array_fill_keys(str_split('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'), 0);
        for ($i = 0; $i < 5000; $i++) {
            foreach (str_split(Message::generateId()) as $c) {
                $counts[$c]++;
            }
        }
        $expected = 5000 * 12 / 62; // ~968
        assert_true(min($counts) > $expected * 0.8 && max($counts) < $expected * 1.2, 'distribution ' . min($counts) . '..' . max($counts));
    },
    'priority names and numbers map per ntfy' => function (): void {
        $map = ['1' => 1, 'min' => 1, '2' => 2, 'low' => 2, '3' => 3, 'default' => 3, '4' => 4, 'high' => 4, 'HIGH' => 4, '5' => 5, 'max' => 5, 'urgent' => 5];
        foreach ($map as $in => $out) {
            assert_same($out, Message::resolvePriority([[$in, true]]), "priority $in");
        }
        assert_same(4, Message::resolvePriority([[4, true]]), 'integer JSON priority');
    },
    'defaults to 3 with no sources' => function (): void {
        assert_same(3, Message::resolvePriority([[null, true], ['', true], [null, false]]));
    },
    'RFC 9218 Priority header is ignored' => function (): void {
        assert_same(3, Message::resolvePriority([[null, true], ['u=0, i', false]]));
        assert_same(3, Message::resolvePriority([['u=3', false]]));
        assert_same(3, Message::resolvePriority([['bogus', false]]), 'unknown tolerant value ignored');
    },
    'X-Priority wins over Priority header' => function (): void {
        assert_same(4, Message::resolvePriority([['4', true], ['u=0, i', false]]));
        assert_same(2, Message::resolvePriority([['low', true], ['5', false]]));
    },
    'plain ntfy Priority header is honored' => function (): void {
        assert_same(5, Message::resolvePriority([[null, true], ['5', false]]));
    },
    'invalid explicit priority throws' => function (): void {
        assert_throws(InvalidPriorityException::class, function (): void { Message::resolvePriority([['banana', true]]); });
        assert_throws(InvalidPriorityException::class, function (): void { Message::resolvePriority([['6', true]]); });
        assert_throws(InvalidPriorityException::class, function (): void { Message::resolvePriority([[[1], true]]); });
    },
    'title truncated to 256 bytes on a UTF-8 boundary' => function (): void {
        $title = Message::sanitizeTitle(str_repeat('é', 200)); // 400 bytes
        assert_true(strlen($title) <= 256, 'length ' . strlen($title));
        assert_same(1, preg_match('//u', $title), 'still valid UTF-8');
        assert_same(null, Message::sanitizeTitle('   '));
    },
    'tags trimmed, lowercased, empties dropped, 16 max, 32 chars each' => function (): void {
        $raw = ' CI ,, agent-1 ,' . implode(',', array_map(static function (int $i): string { return 't' . $i; }, range(1, 20)));
        $tags = Message::parseTagsFromString($raw);
        assert_same(16, count($tags));
        assert_same('ci', $tags[0]);
        assert_same('agent-1', $tags[1]);
        assert_same(32, mb_strlen(Message::sanitizeTags([str_repeat('x', 40)])[0]));
    },
    'toArray includes title and tags only when set' => function (): void {
        $plain = (new Message('t', 'body'))->toArray();
        assert_same(['id', 'time', 'event', 'topic', 'priority', 'message'], array_keys($plain));
        assert_same('message', $plain['event']);
        $full = (new Message('t', 'body', 'Title', 4, ['a']))->toArray();
        assert_same('Title', $full['title']);
        assert_same(['a'], $full['tags']);
    },
];
