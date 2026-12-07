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

    public function __construct(string $basePath, string $viewsDir)
    {
        $this->basePath = rtrim($basePath, '/');
        $this->viewsDir = rtrim($viewsDir, '/');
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
        extract($vars, EXTR_SKIP);

        ob_start();
        require $this->viewsDir . '/' . $view . '.php';
        $content = (string) ob_get_clean();

        ob_start();
        require $this->viewsDir . '/layout.php';
        return (string) ob_get_clean();
    }
}
