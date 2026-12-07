<section class="card">
  <h1>Open or Create Topic</h1>
  <form id="open-topic-form" class="inline-form">
    <input type="text" id="new-topic-name" pattern="[a-zA-Z0-9_-]{1,64}" placeholder="e.g. repo-sync" required>
    <button type="submit">Open Topic</button>
  </form>
</section>

<section class="card">
  <h2>Active Topics</h2>
  <p id="topics-status" class="muted">Set your API token above to load topics.</p>
  <ul id="topic-list" class="topic-list"></ul>
</section>
