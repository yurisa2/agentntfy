<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle) ?></title>
  <link rel="stylesheet" href="<?= $e($asset('style.css')) ?>">
</head>
<body data-base-path="<?= $e($basePath) ?>" data-topic="<?= $e($topic ?? '') ?>" data-ct1-src="<?= $e($asset('ct1.js')) ?>">
  <header class="topbar">
    <a class="brand" href="<?= $e($basePath) ?>/">AgentNtfy</a>
    <div class="token-bar">
      <span id="token-state" class="token-state">No token</span>
      <button type="button" id="token-set-btn" class="secondary">Set token</button>
      <button type="button" id="token-clear-btn" class="secondary" hidden>Clear</button>
      <form id="token-form" class="token-form" hidden>
        <input type="password" id="api-token-input" placeholder="Admin or topic token (optional)" aria-label="Admin or topic token" autocomplete="off">
        <button type="submit" id="save-token-btn">Save</button>
        <button type="button" id="token-cancel-btn" class="secondary">Cancel</button>
      </form>
    </div>
  </header>
  <main class="container">
    <?= $content ?>
  </main>
  <script src="<?= $e($asset('format.js')) ?>" defer></script>
  <script src="<?= $e($asset('app.js')) ?>" defer></script>
</body>
</html>
