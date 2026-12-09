<section class="card">
  <div class="topic-header">
    <h1>Topic: <code><?= $e($topic) ?></code></h1>
    <span id="poll-status" class="badge status" data-state="idle">Idle</span>
  </div>
  <details class="cheatsheet">
    <summary>Agent curl snippets</summary>
    <div class="snippet">
      <div class="snippet-head">
        <h3>Quick start and API description</h3>
        <button type="button" data-copy-target="snippet-start" aria-label="Copy quick start">Copy</button>
      </div>
      <p class="muted">No token needed.</p>
      <pre id="snippet-start"><code>curl -s "<?= $e($fullBase) ?>/llms.txt"
curl -s "<?= $e($fullBase) ?>/openapi.json"</code></pre>
    </div>
    <div class="snippet">
      <div class="snippet-head">
        <h3>Publish</h3>
        <button type="button" data-copy-target="snippet-publish" aria-label="Copy publish">Copy</button>
      </div>
      <p class="muted">Drop the Authorization header if this server has open topics.</p>
      <pre id="snippet-publish"><code>curl -s -X POST "<?= $e($fullBase) ?>/<?= $e($topic) ?>" \
  -H "Authorization: Bearer $NTFY_TOKEN" \
  -H "Title: Update" -H "X-Priority: high" -H "Tags: agent" \
  -H "X-Sender: builder" -H "X-Idempotency-Key: build-42-done" \
  -d "Task finished."</code></pre>
    </div>
    <div class="snippet">
      <div class="snippet-head">
        <h3>Claim a task message</h3>
        <button type="button" data-copy-target="snippet-claim" aria-label="Copy claim">Copy</button>
      </div>
      <p class="muted">Exactly one agent wins; the others get 409.</p>
      <pre id="snippet-claim"><code>curl -s -X POST "<?= $e($fullBase) ?>/<?= $e($topic) ?>/claim/MESSAGE_ID" \
  -H "Authorization: Bearer $NTFY_TOKEN" -d '{"agent":"builder","ttl":300}'</code></pre>
    </div>
    <div class="snippet">
      <div class="snippet-head">
        <h3>Poll (NDJSON)</h3>
        <button type="button" data-copy-target="snippet-poll" aria-label="Copy poll">Copy</button>
      </div>
      <pre id="snippet-poll"><code>curl -s -H "Authorization: Bearer $NTFY_TOKEN" \
  "<?= $e($fullBase) ?>/<?= $e($topic) ?>/json?poll=1&amp;since=10m&amp;limit=20"</code></pre>
    </div>
  </details>
</section>

<section class="card">
  <details id="compose" class="compose">
    <summary>Post a message</summary>
    <form id="publish-form" class="stack-form">
      <div class="row">
        <input type="text" id="msg-title" maxlength="256" placeholder="Title (optional)" aria-label="Title (optional)">
        <select id="msg-priority" aria-label="Priority">
          <option value="1">1 - Min</option>
          <option value="2">2 - Low</option>
          <option value="3" selected>3 - Default</option>
          <option value="4">4 - High</option>
          <option value="5">5 - Urgent</option>
        </select>
        <input type="text" id="msg-tags" placeholder="Tags: ci,handoff" aria-label="Tags">
      </div>
      <textarea id="msg-body" rows="3" placeholder="Message body..." aria-label="Message body" required></textarea>
      <button type="submit">Publish</button>
    </form>
  </details>
</section>

<section class="card">
  <h2>Messages</h2>
  <div id="messages-feed" class="feed"></div>
</section>
