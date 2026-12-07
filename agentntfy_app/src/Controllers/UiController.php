<?php
declare(strict_types=1);

namespace AgentNtfy\Controllers;

use AgentNtfy\Core\Request;
use AgentNtfy\Core\Response;

/**
 * Serves data-free HTML shells. Topic lists and messages are loaded by
 * assets/app.js from the token-protected API, never rendered server-side.
 */
class UiController
{
    private string $basePath;
    private string $viewsDir;
    private ?string $assetsDir;

    /**
     * $assetsDir is public_html/agentntfy/assets: asset URLs then carry ?v=<mtime>, so a
     * deploy reaches browsers and Cloudflare at once despite their day-long cache.
     */
    public function __construct(string $basePath, string $viewsDir, ?string $assetsDir = null)
    {
        $this->basePath = rtrim($basePath, '/');
        $this->viewsDir = rtrim($viewsDir, '/');
        $this->assetsDir = $assetsDir === null ? null : rtrim($assetsDir, '/');
    }

    /** URL of a file in assets/, versioned by its modification time when it can be read. */
    private function assetUrl(string $name): string
    {
        $url = $this->basePath . '/assets/' . $name;
        if ($this->assetsDir !== null) {
            $mtime = @filemtime($this->assetsDir . '/' . $name);
            if ($mtime !== false) {
                $url .= '?v=' . $mtime;
            }
        }
        return $url;
    }

    public function dashboard(Request $request): void
    {
        Response::html($this->render('dashboard', [
            'pageTitle' => 'AgentNtfy — Topics',
            'topic'     => null,
        ]));
    }

    public function showTopic(Request $request, string $topic): void
    {
        Response::html($this->render('topic', [
            'pageTitle' => 'AgentNtfy — ' . $topic,
            'fullBase'  => $request->schemeAndHost() . $this->basePath,
            'topic'     => $topic,
        ]));
    }

    /** GET /llms.txt: plain-text agent guide with examples for this server's URL. */
    public function llms(Request $request): void
    {
        $base = $request->schemeAndHost() . $this->basePath;
        $text = (static function (string $file, string $base): string {
            return (string) require $file;
        })($this->viewsDir . '/llms.txt.php', $base);
        Response::text($text);
    }

    private function render(string $view, array $vars): string
    {
        $e = static function (?string $val): string {
            return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $basePath = $this->basePath;
        $asset = function (string $name): string {
            return $this->assetUrl($name);
        };
        extract($vars, EXTR_SKIP);

        ob_start();
        require $this->viewsDir . '/' . $view . '.php';
        $content = (string) ob_get_clean();

        ob_start();
        require $this->viewsDir . '/layout.php';
        return (string) ob_get_clean();
    }
}
