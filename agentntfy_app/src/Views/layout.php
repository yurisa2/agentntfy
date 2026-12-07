<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle) ?></title>
  <link rel="stylesheet" href="<?= $e($basePath) ?>/assets/style.css">
</head>
<body data-base-path="<?= $e($basePath) ?>" data-topic="<?= $e($topic ?? '') ?>">
  <header class="topbar">
    <a class="brand" href="<?= $e($basePath) ?>/">AgentNtfy</a>
    <div class="token-bar">
      <input type="password" id="api-token-input" placeholder="Admin or topic token (optional)" aria-label="Admin or topic token" autocomplete="off">
      <button type="button" id="save-token-btn">Set Token</button>
    </div>
  </header>
  <main class="container">
    <?= $content ?>
  </main>
  <script src="<?= $e($basePath) ?>/assets/app.js" defer></script>
</body>
</html>
