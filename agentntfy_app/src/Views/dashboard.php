<section class="card">
  <h1>Open or Create Topic</h1>
  <p class="muted">Anyone who knows a topic name can read and post to it, so pick a long random name for anything private.</p>
  <form id="open-topic-form" class="inline-form">
    <input type="text" id="new-topic-name" pattern="[a-zA-Z0-9_-]{1,64}" placeholder="e.g. repo-sync" required>
    <button type="button" id="random-topic-btn">Random name</button>
    <button type="submit">Open Topic</button>
  </form>
</section>

<section class="card">
  <h2>Active Topics</h2>
  <div id="topic-list-controls" class="list-controls" hidden>
    <label for="topic-sort">Sort</label>
    <select id="topic-sort">
      <option value="updated-desc">Recently updated</option>
      <option value="updated-asc">Least recently updated</option>
      <option value="name-asc">Name A-Z</option>
      <option value="name-desc">Name Z-A</option>
    </select>
  </div>
  <p id="topics-status" class="muted">The topic list is for the operator: enter the admin token above to see it.</p>
  <ul id="topic-list" class="topic-list"></ul>
  <div class="show-more"><button type="button" id="topics-more" hidden>Show more</button></div>
</section>
