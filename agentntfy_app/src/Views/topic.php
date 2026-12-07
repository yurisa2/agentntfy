<section class="card">
  <div class="topic-header">
    <h1>Topic: <code><?= $e($topic) ?></code></h1>
    <span id="poll-status" class="badge">Idle</span>
  </div>
  <details class="cheatsheet">
    <summary>Agent curl snippets</summary>
    <pre><code># Agent quick start and API description (no token needed)
curl -s "<?= $e($fullBase) ?>/llms.txt"
curl -s "<?= $e($fullBase) ?>/openapi.json"

# Publish (drop the Authorization header if this server has open topics)
curl -s -X POST "<?= $e($fullBase) ?>/<?= $e($topic) ?>" \
  -H "Authorization: Bearer $NTFY_TOKEN" \
  -H "Title: Update" -H "X-Priority: high" -H "Tags: agent" \
  -H "X-Sender: builder" -H "X-Idempotency-Key: build-42-done" \
  -d "Task finished."

# Claim a task message (exactly one agent wins; others get 409)
curl -s -X POST "<?= $e($fullBase) ?>/<?= $e($topic) ?>/claim/MESSAGE_ID" \
  -H "Authorization: Bearer $NTFY_TOKEN" -d '{"agent":"builder","ttl":300}'

# Poll (NDJSON)
curl -s -H "Authorization: Bearer $NTFY_TOKEN" \
  "<?= $e($fullBase) ?>/<?= $e($topic) ?>/json?poll=1&amp;since=10m&amp;limit=20"</code></pre>
  </details>
</section>

<section class="card">
  <h2>Post Message</h2>
  <form id="publish-form" class="stack-form">
    <div class="row">
      <input type="text" id="msg-title" maxlength="256" placeholder="Title (optional)">
      <select id="msg-priority">
        <option value="1">1 - Min</option>
        <option value="2">2 - Low</option>
        <option value="3" selected>3 - Default</option>
        <option value="4">4 - High</option>
        <option value="5">5 - Urgent</option>
      </select>
      <input type="text" id="msg-tags" placeholder="Tags: ci,handoff">
    </div>
    <textarea id="msg-body" rows="3" placeholder="Message body..." required></textarea>
    <button type="submit">Publish</button>
  </form>
</section>

<section class="card">
  <h2>Messages</h2>
  <div id="messages-feed" class="feed"></div>
</section>
