<?php
declare(strict_types=1);

namespace AgentNtfy\Models;

class Message
{
    private const ID_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const MAX_TITLE_BYTES = 256;
    private const MAX_TAGS = 16;
    private const MAX_TAG_LENGTH = 32;

    private string $id;
    private int $time;
    private string $event;
    private string $topic;
    private string $message;
    private ?string $title;
    private int $priority;
    private array $tags;

    public function __construct(
        string $topic,
        string $message,
        ?string $title = null,
        int $priority = 3,
        array $tags = [],
        ?string $id = null,
        ?int $time = null
    ) {
        $this->id = $id ?? self::generateId();
        $this->time = $time ?? time();
        $this->event = 'message';
        $this->topic = $topic;
        $this->message = $message;
        $this->title = self::sanitizeTitle($title);
        $this->priority = ($priority >= 1 && $priority <= 5) ? $priority : 3;
        $this->tags = self::sanitizeTags($tags);
    }

    /** 12-char [0-9A-Za-z] ID from random_bytes(), using rejection sampling to avoid modulo bias. */
    public static function generateId(int $length = 12): string
    {
        $alphabetLen = strlen(self::ID_ALPHABET); // 62
        $limit = 256 - (256 % $alphabetLen);      // 248: largest multiple of 62 below 256
        $id = '';
        while (strlen($id) < $length) {
            foreach (str_split(random_bytes($length)) as $byte) {
                $value = ord($byte);
                if ($value < $limit) {
                    $id .= self::ID_ALPHABET[$value % $alphabetLen];
                    if (strlen($id) === $length) {
                        break;
                    }
                }
            }
        }
        return $id;
    }

    /**
     * Resolves a priority from sources in precedence order. Each source is [value, strict]:
     * strict sources (X-Priority, ?priority=, JSON field) must be valid ntfy values or an
     * InvalidPriorityException is thrown; tolerant sources (the plain Priority header) are
     * skipped when they hold RFC 9218 syntax such as "u=0, i" or any unknown value.
     *
     * @param array<int, array{0: mixed, 1: bool}> $sources
     * @throws InvalidPriorityException
     */
    public static function resolvePriority(array $sources): int
    {
        foreach ($sources as [$value, $strict]) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            if (!is_string($value) && !is_int($value)) {
                if ($strict) {
                    throw new InvalidPriorityException('invalid_priority');
                }
                continue;
            }
            $raw = trim((string) $value);
            if (!$strict && (strpos($raw, '=') !== false || strpos($raw, ',') !== false)) {
                continue; // RFC 9218 structured field from a browser
            }
            $mapped = self::mapPriorityValue($raw);
            if ($mapped !== null) {
                return $mapped;
            }
            if ($strict) {
                throw new InvalidPriorityException('invalid_priority');
            }
        }
        return 3;
    }

    public static function mapPriorityValue(string $raw): ?int
    {
        $val = strtolower(trim($raw));
        switch ($val) {
            case '1':
            case 'min':
                return 1;
            case '2':
            case 'low':
                return 2;
            case '3':
            case 'default':
                return 3;
            case '4':
            case 'high':
                return 4;
            case '5':
            case 'max':
            case 'urgent':
                return 5;
            default:
                return null;
        }
    }

    public static function parseTagsFromString(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        return self::sanitizeTags(explode(',', $raw));
    }

    public static function sanitizeTitle(?string $title): ?string
    {
        if ($title === null) {
            return null;
        }
        $trimmed = trim($title);
        if ($trimmed === '') {
            return null;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($trimmed, 0, self::MAX_TITLE_BYTES, 'UTF-8');
        }
        return substr($trimmed, 0, self::MAX_TITLE_BYTES);
    }

    public static function sanitizeTags(array $tags): array
    {
        $clean = [];
        foreach ($tags as $tag) {
            if (!is_string($tag) && !is_numeric($tag)) {
                continue;
            }
            $t = strtolower(trim((string) $tag));
            if ($t === '') {
                continue;
            }
            if (function_exists('mb_substr')) {
                $t = mb_substr($t, 0, self::MAX_TAG_LENGTH, 'UTF-8');
            } else {
                $t = substr($t, 0, self::MAX_TAG_LENGTH);
            }
            if (!in_array($t, $clean, true)) {
                $clean[] = $t;
            }
            if (count($clean) >= self::MAX_TAGS) {
                break;
            }
        }
        return $clean;
    }

    public function toArray(): array
    {
        $out = [
            'id'       => $this->id,
            'time'     => $this->time,
            'event'    => $this->event,
            'topic'    => $this->topic,
            'priority' => $this->priority,
            'message'  => $this->message,
        ];
        if ($this->title !== null) {
            $out['title'] = $this->title;
        }
        if (!empty($this->tags)) {
            $out['tags'] = $this->tags;
        }
        return $out;
    }
}
