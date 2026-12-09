/*
 * AgentNtfy web inspector. The HTML pages are data-free shells: every topic and
 * message comes from the API. Open (anonymous) topics work without a token; the
 * admin token is only sent when the user stored one. All dynamic text is inserted with
 * textContent, never parsed as HTML; config arrives via data-* attributes because the
 * CSP forbids inline scripts.
 */
(function () {
  'use strict';

  var body = document.body;
  var basePath = (body.dataset.basePath || '').replace(/\/$/, '');
  var topic = (body.dataset.topic || '').trim();
  var TOKEN_KEY = 'agentntfy_api_token';
  var POLL_MS = 3000;
  var needToken = false; // set after a 401 without a stored token; cleared when one is saved

  var tokenInput = document.getElementById('api-token-input');
  var tokenForm = document.getElementById('token-form');
  var tokenStateEl = document.getElementById('token-state');
  var tokenSetBtn = document.getElementById('token-set-btn');
  var tokenClearBtn = document.getElementById('token-clear-btn');
  var tokenCancelBtn = document.getElementById('token-cancel-btn');

  function getToken() {
    return sessionStorage.getItem(TOKEN_KEY) || '';
  }

  function setToken(val) {
    if (val) {
      sessionStorage.setItem(TOKEN_KEY, val);
    } else {
      sessionStorage.removeItem(TOKEN_KEY);
    }
  }

  function authHeaders() {
    var headers = {};
    var tok = getToken();
    if (tok) {
      headers.Authorization = 'Bearer ' + tok;
    }
    return headers;
  }

  ['poll-status', 'topics-status'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) {
      el.setAttribute('role', 'status');
      el.setAttribute('aria-live', 'polite');
    }
  });

  // Times are ISO 8601 in the viewer's local time with offset (format.js); empty if it is missing.
  var Fmt = window.AgentNtfyFormat || null;
  function isoLocal(unixSeconds) {
    return Fmt ? Fmt.isoLocal(unixSeconds) : '';
  }
  function timeEl(unixSeconds) {
    return Fmt ? Fmt.timeEl(document, unixSeconds) : document.createElement('time');
  }

  function setText(id, text) {
    var el = document.getElementById(id);
    if (el) {
      el.textContent = text;
    }
  }

  // Topic connection status: the state (idle, live, offline, error) picks the marker and
  // colour in CSS, so the state and its text are always set together. Unchanged values are
  // left alone so the polite live region does not repeat itself every poll.
  function setStatus(state, text) {
    var el = document.getElementById('poll-status');
    if (!el) {
      return;
    }
    if (el.getAttribute('data-state') !== state) {
      el.setAttribute('data-state', state);
    }
    if (el.textContent !== text) {
      el.textContent = text;
    }
  }

  // ---- Token control: "No token" + Set token, or "Token set" + Change + Clear. The input
  // form is shown only while a token is being entered; the token itself is never shown.
  function showTokenState() {
    var has = !!getToken();
    if (tokenStateEl) {
      tokenStateEl.textContent = has ? 'Token set' : 'No token';
    }
    if (tokenSetBtn) {
      tokenSetBtn.textContent = has ? 'Change' : 'Set token';
    }
    if (tokenClearBtn) {
      tokenClearBtn.hidden = !has;
    }
  }

  function openTokenForm() {
    if (!tokenForm || !tokenInput) {
      return;
    }
    tokenForm.hidden = false;
    if (tokenSetBtn) {
      tokenSetBtn.hidden = true;
    }
    if (tokenClearBtn) {
      tokenClearBtn.hidden = true;
    }
    tokenInput.value = '';
    tokenInput.focus();
  }

  function closeTokenForm(focusControl) {
    if (!tokenForm) {
      return;
    }
    tokenForm.hidden = true;
    if (tokenInput) {
      tokenInput.value = '';
    }
    if (tokenSetBtn) {
      tokenSetBtn.hidden = false;
    }
    showTokenState();
    if (focusControl && tokenSetBtn) {
      tokenSetBtn.focus();
    }
  }

  function promptForToken(message) {
    if (topic) {
      setStatus('error', message);
    } else {
      setText('topics-status', message);
    }
    showTokenState();
    openTokenForm();
  }

  // 401: a stored token was rejected -> forget it and ask again; no token -> this
  // server (or route) needs one.
  function handleUnauthorized() {
    if (getToken()) {
      setToken('');
      promptForToken('Token rejected. Enter a valid token above.');
    } else {
      promptForToken('This server requires a token for this. Enter it above.');
    }
    needToken = true;
  }

  function refresh() {
    if (topic) {
      pollMessages();
    } else {
      loadTopics();
    }
  }

  showTokenState();
  if (tokenSetBtn) {
    tokenSetBtn.addEventListener('click', openTokenForm);
  }
  if (tokenCancelBtn) {
    tokenCancelBtn.addEventListener('click', function () { closeTokenForm(true); });
  }
  if (tokenInput) {
    tokenInput.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        e.preventDefault();
        closeTokenForm(true);
      }
    });
  }
  if (tokenForm && tokenInput) {
    tokenForm.addEventListener('submit', function (e) {
      e.preventDefault(); // Enter in the input submits the form
      setToken(tokenInput.value.trim());
      needToken = false;
      closeTokenForm(true);
      refresh();
    });
  }
  if (tokenClearBtn) {
    tokenClearBtn.addEventListener('click', function () {
      setToken('');
      needToken = false;
      showTokenState();
      if (tokenSetBtn) {
        tokenSetBtn.focus();
      }
      refresh();
    });
  }

  // ---- Dashboard -------------------------------------------------------

  // Hard-to-guess topic names: on an open server the name is the only secret.
  function randomTopicName(length) {
    var alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
    var out = '';
    var buf = new Uint8Array(1);
    while (out.length < length) {
      window.crypto.getRandomValues(buf);
      if (buf[0] < 252) { // 252 = 7 * 36: reject the tail to avoid modulo bias
        out += alphabet.charAt(buf[0] % 36);
      }
    }
    return out;
  }

  var randomTopicBtn = document.getElementById('random-topic-btn');
  if (randomTopicBtn) {
    randomTopicBtn.addEventListener('click', function () {
      var input = document.getElementById('new-topic-name');
      if (input) {
        input.value = randomTopicName(16);
        input.focus();
      }
    });
  }

  var openTopicForm = document.getElementById('open-topic-form');
  if (openTopicForm) {
    openTopicForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var input = document.getElementById('new-topic-name');
      var name = (input ? input.value : '').trim().toLowerCase();
      if (/^[a-z0-9_-]{1,64}$/.test(name)) {
        window.location.href = basePath + '/' + encodeURIComponent(name);
      }
    });
  }

  // ---- Dashboard topic list: sorted and shown 25 at a time, in the browser ----
  var TOPICS_PAGE = 25;
  var TOPIC_SORT_KEY = 'agentntfy_topic_sort';
  var TOPIC_SORTS = ['updated-desc', 'updated-asc', 'name-asc', 'name-desc'];
  var allTopics = [];
  var topicsShown = TOPICS_PAGE;
  var topicSort = (function () {
    try {
      var v = window.localStorage.getItem(TOPIC_SORT_KEY);
      return TOPIC_SORTS.indexOf(v) >= 0 ? v : 'updated-desc';
    } catch (e) {
      return 'updated-desc';
    }
  })();

  function sortedTopics() {
    var list = allTopics.slice();
    var byName = function (a, b) {
      return String(a.topic) < String(b.topic) ? -1 : String(a.topic) > String(b.topic) ? 1 : 0;
    };
    var byTime = function (a, b) {
      return ((a.updated_at || 0) - (b.updated_at || 0)) || byName(a, b);
    };
    list.sort(topicSort.indexOf('name') === 0 ? byName : byTime);
    if (/-desc$/.test(topicSort)) {
      list.reverse();
    }
    return list;
  }

  function drawTopics() {
    var list = document.getElementById('topic-list');
    var more = document.getElementById('topics-more');
    var controls = document.getElementById('topic-list-controls');
    if (!list) {
      return;
    }
    while (list.firstChild) {
      list.removeChild(list.firstChild);
    }
    if (controls) {
      controls.hidden = allTopics.length === 0;
    }
    sortedTopics().slice(0, topicsShown).forEach(function (t) {
      var li = document.createElement('li');
      var a = document.createElement('a');
      a.href = basePath + '/' + encodeURIComponent(String(t.topic));
      a.textContent = String(t.topic);
      li.appendChild(a);
      var ts = document.createElement('span');
      ts.className = 'muted ts';
      ts.appendChild(timeEl(t.updated_at));
      li.appendChild(ts);
      list.appendChild(li);
    });
    if (more) {
      var left = allTopics.length - topicsShown;
      more.hidden = left <= 0;
      more.textContent = 'Show more (' + Math.max(0, left) + ' left)';
    }
  }

  var topicSortEl = document.getElementById('topic-sort');
  if (topicSortEl) {
    topicSortEl.value = topicSort;
    topicSortEl.addEventListener('change', function () {
      topicSort = TOPIC_SORTS.indexOf(topicSortEl.value) >= 0 ? topicSortEl.value : 'updated-desc';
      try {
        window.localStorage.setItem(TOPIC_SORT_KEY, topicSort);
      } catch (e) {
        // storage blocked: the choice just is not remembered
      }
      drawTopics();
    });
  }
  var topicsMoreEl = document.getElementById('topics-more');
  if (topicsMoreEl) {
    topicsMoreEl.addEventListener('click', function () {
      // Focus the first newly shown link so keyboard users continue where the list grew.
      var firstNew = topicsShown;
      topicsShown += TOPICS_PAGE;
      drawTopics();
      var links = document.querySelectorAll('#topic-list a');
      if (links[firstNew]) {
        links[firstNew].focus();
      }
    });
  }

  function loadTopics() {
    var list = document.getElementById('topic-list');
    if (!list) {
      return;
    }
    function clearList() {
      allTopics = [];
      drawTopics();
    }
    if (!getToken()) {
      clearList();
      // Listing topics is admin-only: topic names are secrets on an open server.
      setText('topics-status', 'The topic list is for the operator: enter the admin token above to see it.');
      return;
    }
    fetch(basePath + '/api/topics', { headers: authHeaders(), cache: 'no-store' })
      .then(function (res) {
        if (res.status === 401) {
          clearList();
          handleUnauthorized();
          return null;
        }
        if (!res.ok) {
          clearList();
          setText('topics-status', 'Error ' + res.status);
          return null;
        }
        return res.json();
      })
      .then(function (data) {
        if (!data || !Array.isArray(data.topics)) {
          return;
        }
        allTopics = data.topics;
        setText('topics-status', allTopics.length === 0
          ? 'No topics yet. Publish a message via curl or open a topic above.'
          : allTopics.length + ' topic' + (allTopics.length === 1 ? '' : 's'));
        drawTopics();
      })
      .catch(function () {
        setText('topics-status', 'Offline');
      });
  }

  if (!topic) {
    loadTopics();
    return;
  }

  // ---- Topic inspector -------------------------------------------------

  var feed = document.getElementById('messages-feed');
  var publishForm = document.getElementById('publish-form');
  var lastId = 'all';
  var seenIds = Object.create(null);
  var polling = false;

  var VIEW_KEY = 'agentntfy_ct1_view';
  var VIEWS = ['raw', 'fields', 'plain'];
  var VIEW_LABELS = { raw: 'Raw', fields: 'Fields', plain: 'Plain' };
  var COLLAPSE_CHARS = 400;
  var COLLAPSE_LINES = 6;
  var KIND_LABELS = { text: 'Text', reply: 'Reply', signed: 'Signed frame' };
  var messages = [];          // stored messages, in first-seen order
  var indexById = Object.create(null);
  var showRawIds = Object.create(null);   // per-message "raw" control open
  var dataOpenIds = Object.create(null);  // per-message "data" disclosure open
  var expandedIds = Object.create(null);  // "Show all" open
  var dirty = false;
  var PAGE_SIZE = 50;
  var ORDER_KEY = 'agentntfy_feed_order';
  var ORDERS = ['asc', 'desc'];
  var ORDER_LABELS = { asc: 'Oldest first', desc: 'Newest first' };
  var order = readOrder();
  var orderButtons = {};
  var olderCursor = null;     // X-Next-Before of the last page fetch: older messages exist
  var loadingOlder = false;
  var olderWrap = null;
  var olderBtn = null;
  var announceReady = false;  // false until the first poll finished: no backlog announcement
  var firstPageDone = false;  // the first page arrived: an empty feed may say so
  var FOCUSABLE = 'button, summary, a[href]';
  var unseen = 0;             // new messages since the newest end was last in view
  var newestObserver = null;
  var newBtn = null;
  var verifyNote = null;
  var view = readView();
  var viewButtons = {};
  var live = document.createElement('div');
  live.className = 'sr-only';
  live.setAttribute('aria-live', 'polite');
  live.setAttribute('role', 'status');
  document.body.appendChild(live);

  function announce(text) {
    // Clear first so the same text (a second "Copied") is announced again.
    live.textContent = '';
    window.setTimeout(function () { live.textContent = text; }, 50);
  }

  // ---- "N new messages": shown while new messages arrived and the newest end of the feed is
  // out of view. An IntersectionObserver watches the newest card (last one oldest-first, first
  // one newest-first); without it the button never shows. "Load older" never counts.
  function newestCard() {
    var arts = feed ? feed.querySelectorAll('article[data-id]') : [];
    if (arts.length === 0) {
      return null;
    }
    return order === 'desc' ? arts[0] : arts[arts.length - 1];
  }

  function updateNewButton(newestInView) {
    if (!newBtn) {
      return;
    }
    if (newestInView) {
      unseen = 0;
    }
    newBtn.hidden = unseen === 0;
    newBtn.className = 'new-msgs' + (order === 'desc' ? ' at-top' : '');
    newBtn.textContent = unseen + ' new message' + (unseen === 1 ? '' : 's');
  }

  function buildNewButton() {
    if (!feed || !feed.parentNode || typeof window.IntersectionObserver !== 'function') {
      return;
    }
    newBtn = document.createElement('button');
    newBtn.type = 'button';
    newBtn.hidden = true;
    newBtn.addEventListener('click', function () {
      var card = newestCard();
      unseen = 0;
      updateNewButton(true);
      if (card) {
        card.tabIndex = -1;
        card.scrollIntoView({ block: 'nearest' });
        card.focus({ preventScroll: true });
      }
    });
    feed.parentNode.insertBefore(newBtn, feed.nextSibling);
    newestObserver = new window.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        updateNewButton(entry.isIntersecting);
      });
    });
  }

  function watchNewest() {
    if (!newestObserver) {
      return;
    }
    newestObserver.disconnect();
    var card = newestCard();
    if (card) {
      newestObserver.observe(card); // reports the current state at once, then on every change
    } else {
      updateNewButton(true);
    }
  }

  // One visible line explains "not verified" while decoded views are on: no hover needed.
  function buildVerifyNote() {
    var viewWrap = feed && feed.parentNode ? feed.parentNode.querySelector('.view-control') : null;
    if (!viewWrap) {
      return;
    }
    verifyNote = document.createElement('p');
    verifyNote.className = 'muted verify-note';
    verifyNote.textContent = 'Signed frames are decoded for reading but not verified: this page cannot check signatures.';
    viewWrap.parentNode.insertBefore(verifyNote, viewWrap.nextSibling);
    verifyNote.hidden = view === 'raw';
  }

  // ---- "Post a message": a disclosure, closed by default; its open state is remembered.
  var COMPOSE_KEY = 'agentntfy_compose_open';
  var compose = document.getElementById('compose');
  if (compose) {
    try {
      compose.open = window.localStorage.getItem(COMPOSE_KEY) === '1';
    } catch (e) {
      compose.open = false;
    }
    compose.addEventListener('toggle', function () {
      try {
        window.localStorage.setItem(COMPOSE_KEY, compose.open ? '1' : '0');
      } catch (e) {
        // storage blocked: the choice just is not remembered
      }
    });
  }

  // ---- Copy buttons on the curl snippets. Without the clipboard API the text is selected
  // so the user can press Ctrl/Cmd+C.
  function selectText(el) {
    var range = document.createRange();
    range.selectNodeContents(el);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    announce('Text selected: press Ctrl+C or Cmd+C to copy');
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-copy-target]'), function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-copy-target'));
      if (!target) {
        return;
      }
      var text = target.textContent;
      var done = function () {
        announce('Copied');
        btn.textContent = 'Copied';
        window.setTimeout(function () { btn.textContent = 'Copy'; }, 2000);
      };
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(text).then(done, function () { selectText(target); });
      } else {
        selectText(target);
      }
    });
  });

  function readView() {
    try {
      var v = window.localStorage.getItem(VIEW_KEY);
      return VIEWS.indexOf(v) >= 0 ? v : 'raw';
    } catch (e) {
      return 'raw';
    }
  }

  function setView(v) {
    view = v;
    try {
      window.localStorage.setItem(VIEW_KEY, v);
    } catch (e) {
      // storage blocked: the choice just is not remembered
    }
    VIEWS.forEach(function (name) {
      var on = name === v;
      viewButtons[name].setAttribute('aria-checked', on ? 'true' : 'false');
      viewButtons[name].tabIndex = on ? 0 : -1;
    });
    if (verifyNote) {
      verifyNote.hidden = v === 'raw';
    }
    renderAll();
  }

  function buildViewControl() {
    if (!feed || !feed.parentNode) {
      return;
    }
    var wrap = document.createElement('div');
    wrap.className = 'view-control';
    var label = document.createElement('span');
    label.className = 'muted';
    label.id = 'view-control-label';
    label.textContent = 'View';
    var group = document.createElement('div');
    group.setAttribute('role', 'radiogroup');
    group.setAttribute('aria-labelledby', 'view-control-label');
    VIEWS.forEach(function (name, i) {
      var b = document.createElement('button');
      b.type = 'button';
      b.setAttribute('role', 'radio');
      b.textContent = VIEW_LABELS[name];
      b.addEventListener('click', function () { setView(name); });
      b.addEventListener('keydown', function (e) {
        var step = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1
          : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0;
        if (step) {
          e.preventDefault();
          var next = VIEWS[(i + step + VIEWS.length) % VIEWS.length];
          setView(next);
          viewButtons[next].focus();
        }
      });
      viewButtons[name] = b;
      group.appendChild(b);
    });
    wrap.appendChild(label);
    wrap.appendChild(group);
    feed.parentNode.insertBefore(wrap, feed);
    setView(view);
  }

  // ct1.js is a separate file, loaded the way the CSP allows: a script element from this origin.
  function loadDecoder() {
    var s = document.createElement('script');
    s.src = body.dataset.ct1Src || basePath + '/assets/ct1.js'; // versioned URL from the page
    s.onload = function () { renderAll(); };
    document.head.appendChild(s);
  }

  // Badges carry everything in their text: nothing is left to a hover tooltip.
  function badge(className, text) {
    var span = document.createElement('span');
    span.className = 'badge-small ' + className;
    span.textContent = text;
    return span;
  }

  function kindOf(msg) {
    var text = typeof msg.message === 'string' ? msg.message : '';
    if (text.indexOf('B64:') === 0 || text.indexOf('CT1|') === 0) {
      return 'signed';
    }
    return Array.isArray(msg.tags) && msg.tags.indexOf('ct-mirror') >= 0 ? 'reply' : 'text';
  }

  function button(text, onClick, expanded) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = text;
    if (expanded !== undefined) {
      b.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    }
    b.addEventListener('click', onClick);
    return b;
  }

  function needsCollapse(text) {
    return text.length > COLLAPSE_CHARS || text.split('\n').length > COLLAPSE_LINES;
  }

  function rawBlock(article, actions, msg, text) {
    var pre = document.createElement('pre');
    pre.className = 'msg-body';
    pre.textContent = text;
    article.appendChild(pre);
    if (needsCollapse(text)) {
      var open = !!expandedIds[msg.id];
      if (!open) {
        pre.className += ' collapsed';
      }
      actions.appendChild(button(open ? 'Show less' : 'Show all', function () {
        expandedIds[msg.id] = !open;
        renderAll();
      }, open));
    }
  }

  function decodedBlock(article, msg, frame, ctx) {
    var s = null;
    if (view === 'plain') {
      s = window.CT1.sentence(frame, ctx);
    }
    if (s) {
      var p = document.createElement('p');
      p.className = 'msg-sentence';
      p.textContent = s.text;
      article.appendChild(p);
      if (s.link) {
        var a = document.createElement('a');
        a.href = s.link;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        a.textContent = s.link;
        var wrap = document.createElement('p');
        wrap.appendChild(a);
        article.appendChild(wrap);
      }
      return;
    }
    var table = document.createElement('table');
    table.className = 'fields-table';
    window.CT1.fields(frame).forEach(function (row) {
      var tr = document.createElement('tr');
      var th = document.createElement('th');
      th.scope = 'row';
      th.textContent = row[0];
      var td = document.createElement('td');
      td.textContent = row[1];
      tr.appendChild(th);
      tr.appendChild(td);
      table.appendChild(tr);
    });
    article.appendChild(table);
  }

  function buildArticle(msg, ctx) {
    var kind = kindOf(msg);
    var text = typeof msg.message === 'string' ? msg.message : '';
    var article = document.createElement('article');
    article.className = 'msg kind-' + kind + ' priority-' + String(Number(msg.priority) || 3);
    article.setAttribute('data-id', String(msg.id));

    var header = document.createElement('div');
    header.className = 'msg-header';
    var kindEl = document.createElement('span');
    kindEl.className = 'kind-label';
    kindEl.textContent = KIND_LABELS[kind];
    header.appendChild(kindEl);
    if (msg.title) {
      var titleEl = document.createElement('strong');
      titleEl.textContent = String(msg.title);
      header.appendChild(titleEl);
    }
    if (typeof msg.sender === 'string' && msg.sender !== '') {
      var fromEl = document.createElement('span');
      fromEl.className = 'msg-from';
      fromEl.textContent = 'from ' + msg.sender;
      header.appendChild(fromEl);
    }
    var metaEl = document.createElement('span');
    metaEl.className = 'msg-meta';
    metaEl.appendChild(document.createTextNode('P' + String(msg.priority || 3) + ' · '));
    metaEl.appendChild(timeEl(msg.time));
    metaEl.appendChild(document.createTextNode(' · #' + String(msg.id)));
    header.appendChild(metaEl);
    article.appendChild(header);

    var actions = document.createElement('div');
    actions.className = 'msg-actions';
    var frame = null;
    if (view !== 'raw' && window.CT1 && kind === 'signed') {
      frame = window.CT1.decode(text);
    }
    if (frame) {
      var shown = !!showRawIds[msg.id];
      if (shown) {
        rawBlock(article, actions, msg, text);
      } else {
        decodedBlock(article, msg, frame, ctx);
      }
      actions.appendChild(badge('badge-unverified', 'not verified'));
      actions.appendChild(button(shown ? 'Hide raw' : 'Raw', function () {
        showRawIds[msg.id] = !shown;
        renderAll();
      }, shown));
    } else {
      rawBlock(article, actions, msg, text);
    }
    if (actions.childNodes.length > 0) {
      article.appendChild(actions);
    }

    if (Array.isArray(msg.tags) && msg.tags.length > 0) {
      var tagsWrap = document.createElement('div');
      tagsWrap.className = 'tags';
      msg.tags.forEach(function (t) {
        var span = document.createElement('span');
        span.className = 'tag';
        span.textContent = String(t);
        tagsWrap.appendChild(span);
      });
      article.appendChild(tagsWrap);
    }

    var badges = document.createElement('div');
    badges.className = 'tags';
    if (typeof msg.reply_to === 'string' && msg.reply_to !== '') {
      badges.appendChild(badge('badge-reply', '\u21a9 reply to #' + msg.reply_to));
    }
    if (typeof msg.claimed_by === 'string' && msg.claimed_by !== '') {
      var expires = Number(msg.claim_expires_at) || 0;
      var expired = expires > 0 && expires * 1000 < Date.now();
      var until = !expired && expires ? isoLocal(expires) : '';
      badges.appendChild(badge(expired ? 'badge-claim expired' : 'badge-claim',
        expired ? 'claim expired: ' + msg.claimed_by
          : 'claimed by ' + msg.claimed_by + (until ? ' until ' + until : '')));
    }
    if (typeof msg.sequence_id === 'string' && msg.sequence_id !== '') {
      badges.appendChild(badge('badge-seq', 'seq ' + msg.sequence_id));
    }
    if (badges.childNodes.length > 0) {
      article.appendChild(badges);
    }
    if (msg.data && typeof msg.data === 'object') {
      article.appendChild(dataDisclosure(msg));
    }
    return article;
  }

  // The `data` payload as a keyboard-operable disclosure; its open state survives redraws.
  function dataDisclosure(msg) {
    var details = document.createElement('details');
    details.className = 'msg-data';
    details.open = !!dataOpenIds[msg.id];
    var summary = document.createElement('summary');
    summary.textContent = 'data';
    var pre = document.createElement('pre');
    pre.textContent = JSON.stringify(msg.data, null, 2);
    details.appendChild(summary);
    details.appendChild(pre);
    details.addEventListener('toggle', function () {
      dataOpenIds[msg.id] = details.open;
    });
    return details;
  }

  // Redraw the whole feed from the stored messages: a view switch, a "raw" or "Show all"
  // click, or a new message all use this one path. Keyboard focus is put back on the
  // control that was used.
  function renderAll() {
    if (!feed) {
      return;
    }
    dirty = false;
    // Remember the focused control (or the focused card itself) by message id and position,
    // so focus survives the redraw even when new messages are drawn above it.
    var active = document.activeElement;
    var keep = null;
    if (active && feed.contains(active)) {
      var art = active.closest ? active.closest('article[data-id]') : null;
      if (art) {
        var focusables = art.querySelectorAll(FOCUSABLE);
        keep = { id: art.getAttribute('data-id'), at: -1 };
        for (var j = 0; j < focusables.length; j++) {
          if (focusables[j] === active) {
            keep.at = j;
          }
        }
      }
    }
    var ctx = null;
    if (view !== 'raw' && window.CT1) {
      ctx = window.CT1.newCtx();
      messages.forEach(function (m) {
        var fr = kindOf(m) === 'signed' ? window.CT1.decode(m.message) : null;
        if (fr) {
          window.CT1.remember(fr, ctx);
        }
      });
    }
    while (feed.firstChild) {
      feed.removeChild(feed.firstChild);
    }
    // messages stay chronological (CT1 context above reads them in order); only the drawing flips.
    var shown = order === 'desc' ? messages.slice().reverse() : messages;
    shown.forEach(function (m) {
      feed.appendChild(buildArticle(m, ctx));
    });
    if (messages.length === 0 && firstPageDone) {
      var empty = document.createElement('p');
      empty.className = 'muted feed-empty';
      empty.textContent = 'No messages yet. Publish with the curl snippets above, or open Post a message.';
      feed.appendChild(empty);
    }
    placeOlderButton();
    if (keep) {
      var again = null;
      for (var k = 0; k < feed.children.length; k++) {
        if (feed.children[k].getAttribute('data-id') === keep.id) {
          again = keep.at < 0 ? feed.children[k] : feed.children[k].querySelectorAll(FOCUSABLE)[keep.at];
          if (keep.at < 0) {
            feed.children[k].tabIndex = -1;
          }
        }
      }
      if (again) {
        again.focus({ preventScroll: true });
      }
    }
    watchNewest();
  }

  function renderMessage(msg) {
    if (!feed || !msg || !msg.id) {
      return;
    }
    // An X-Sequence-ID update keeps the id: it replaces the old copy in place.
    var at = indexById[msg.id];
    if (at !== undefined) {
      if (JSON.stringify(messages[at]) === JSON.stringify(msg)) {
        return;
      }
      messages[at] = msg;
    } else {
      indexById[msg.id] = messages.length;
      messages.push(msg);
      if (announceReady) {
        var who = msg.sender || msg.title || '';
        live.textContent = 'New ' + KIND_LABELS[kindOf(msg)].toLowerCase() + ' message' + (who ? ' from ' + who : '');
        unseen++;
      }
    }
    dirty = true;
  }

  function readOrder() {
    try {
      var o = window.localStorage.getItem(ORDER_KEY);
      return ORDERS.indexOf(o) >= 0 ? o : 'asc';
    } catch (e) {
      return 'asc';
    }
  }

  function setOrder(o) {
    order = o;
    try {
      window.localStorage.setItem(ORDER_KEY, o);
    } catch (e) {
      // storage blocked: the choice just is not remembered
    }
    ORDERS.forEach(function (name) {
      var on = name === o;
      orderButtons[name].setAttribute('aria-checked', on ? 'true' : 'false');
      orderButtons[name].tabIndex = on ? 0 : -1;
    });
    renderAll();
  }

  function buildOrderControl() {
    var viewWrap = feed && feed.parentNode ? feed.parentNode.querySelector('.view-control') : null;
    if (!viewWrap) {
      return;
    }
    var label = document.createElement('span');
    label.className = 'muted';
    label.id = 'order-control-label';
    label.textContent = 'Order';
    var group = document.createElement('div');
    group.setAttribute('role', 'radiogroup');
    group.setAttribute('aria-labelledby', 'order-control-label');
    ORDERS.forEach(function (name, i) {
      var b = document.createElement('button');
      b.type = 'button';
      b.setAttribute('role', 'radio');
      b.textContent = ORDER_LABELS[name];
      b.addEventListener('click', function () { setOrder(name); });
      b.addEventListener('keydown', function (e) {
        var step = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1
          : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0;
        if (step) {
          e.preventDefault();
          var next = ORDERS[(i + step + ORDERS.length) % ORDERS.length];
          setOrder(next);
          orderButtons[next].focus();
        }
      });
      orderButtons[name] = b;
      group.appendChild(b);
    });
    viewWrap.appendChild(label);
    viewWrap.appendChild(group);
    setOrder(order);
  }

  // "Load older" lives next to the feed, at its oldest end: above it oldest-first, below it newest-first.
  function placeOlderButton() {
    if (!feed || !feed.parentNode) {
      return;
    }
    if (!olderWrap) {
      olderWrap = document.createElement('div');
      olderWrap.className = 'load-older';
      olderBtn = button('Load older', loadOlder);
      olderWrap.appendChild(olderBtn);
    }
    var hadFocus = document.activeElement === olderBtn;
    if (!olderCursor) {
      if (olderWrap.parentNode) {
        olderWrap.parentNode.removeChild(olderWrap);
      }
      return;
    }
    if (order === 'desc') {
      feed.parentNode.insertBefore(olderWrap, feed.nextSibling);
    } else {
      feed.parentNode.insertBefore(olderWrap, feed);
    }
    if (hadFocus) {
      olderBtn.focus();
    }
  }

  function loadOlder() {
    if (!olderCursor || loadingOlder) {
      return;
    }
    loadingOlder = true;
    // Not `disabled`: a disabled button drops keyboard focus, and focus must stay here.
    var keepFocus = document.activeElement === olderBtn;
    olderBtn.setAttribute('aria-disabled', 'true');
    olderBtn.textContent = 'Loading…';
    var url = basePath + '/' + encodeURIComponent(topic) + '/json?poll=1&limit=' + PAGE_SIZE +
      '&before=' + encodeURIComponent(olderCursor);
    fetch(url, { headers: authHeaders(), cache: 'no-store' })
      .then(function (res) {
        if (res.status === 401) {
          handleUnauthorized();
          return null;
        }
        if (!res.ok) {
          setStatus('error', 'Error ' + res.status);
          return null;
        }
        olderCursor = res.headers.get('X-Next-Before');
        return res.text();
      })
      .then(function (text) {
        if (text === null) {
          return;
        }
        var older = [];
        (text || '').split('\n').forEach(function (line) {
          line = line.trim();
          if (!line) {
            return;
          }
          try {
            var msg = JSON.parse(line);
            if (msg && msg.id && indexById[msg.id] === undefined) {
              older.push(msg);
            }
          } catch (err) {
            // skip malformed line
          }
        });
        messages = older.concat(messages);
        indexById = Object.create(null);
        messages.forEach(function (m, i) { indexById[m.id] = i; });
        live.textContent = 'Loaded ' + older.length + ' older message' + (older.length === 1 ? '' : 's') +
          (olderCursor ? '' : '; this is the start of the topic');
        renderAll();
        if (keepFocus && olderCursor) {
          olderBtn.focus();
        } else if (keepFocus) {
          // The button is gone: keep keyboard users in the feed.
          feed.tabIndex = -1;
          feed.focus();
        }
      })
      .catch(function () {
        setStatus('offline', 'Offline');
      })
      .then(function () {
        loadingOlder = false;
        olderBtn.removeAttribute('aria-disabled');
        olderBtn.textContent = 'Load older';
      });
  }

  function pollMessages() {
    if (needToken && !getToken()) {
      return; // wait for the user to enter a token after a 401
    }
    if (polling) {
      return;
    }
    polling = true;
    // Until the first message is seen, ask for the newest page; then only for newer messages.
    var firstPage = lastId === 'all';
    var url = basePath + '/' + encodeURIComponent(topic) + '/json?poll=1&' +
      (firstPage ? 'limit=' + PAGE_SIZE : 'since=' + encodeURIComponent(lastId));
    fetch(url, { headers: authHeaders(), cache: 'no-store' })
      .then(function (res) {
        if (firstPage && res.ok) {
          olderCursor = res.headers.get('X-Next-Before');
          firstPageDone = true;
          dirty = true;
        }
        if (res.status === 401) {
          handleUnauthorized();
          return '';
        }
        if (!res.ok) {
          setStatus('error', 'Error ' + res.status);
          return '';
        }
        setStatus('live', 'Live');
        return res.text();
      })
      .then(function (text) {
        (text || '').split('\n').forEach(function (line) {
          line = line.trim();
          if (!line) {
            return;
          }
          try {
            var msg = JSON.parse(line);
            renderMessage(msg);
            // Only poll results advance the cursor: a message posted from this page
            // may be newer than an agent message the next poll still has to fetch.
            if (msg && msg.id) {
              lastId = msg.id;
            }
          } catch (err) {
            // skip malformed line
          }
        });
      })
      .catch(function () {
        setStatus('offline', 'Offline');
      })
      .then(function () {
        polling = false;
        announceReady = firstPageDone; // the backlog (first page) is never announced or counted
        if (dirty) {
          renderAll();
        }
      });
  }

  if (publishForm) {
    publishForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var titleEl = document.getElementById('msg-title');
      var prioEl = document.getElementById('msg-priority');
      var tagsEl = document.getElementById('msg-tags');
      var bodyEl = document.getElementById('msg-body');

      var headers = authHeaders();
      headers['Content-Type'] = 'text/plain; charset=utf-8';
      headers['X-Priority'] = prioEl ? prioEl.value : '3'; // explicit: browsers may add RFC 9218 Priority
      if (titleEl && titleEl.value.trim() !== '') {
        headers['X-Title'] = titleEl.value.trim();
      }
      if (tagsEl && tagsEl.value.trim() !== '') {
        headers['X-Tags'] = tagsEl.value.trim();
      }

      fetch(basePath + '/' + encodeURIComponent(topic), {
        method: 'POST',
        headers: headers,
        body: bodyEl ? bodyEl.value : ''
      })
        .then(function (res) {
          if (res.status === 401) {
            handleUnauthorized();
            return null;
          }
          if (res.status === 429) {
            // Keep the draft; tell the user when to retry.
            var wait = res.headers.get('Retry-After') || '1';
            setStatus('error', 'Slow down: try again in ' + wait + ' s');
            return null;
          }
          if (!res.ok) {
            setStatus('error', 'Publish failed (' + res.status + ')');
            return null;
          }
          return res.json();
        })
        .then(function (msg) {
          if (msg) {
            renderMessage(msg);
            renderAll();
            if (bodyEl) {
              bodyEl.value = '';
            }
          }
        })
        .catch(function () {
          setStatus('offline', 'Publish error');
        });
    });
  }

  buildViewControl();
  buildOrderControl();
  buildVerifyNote();
  buildNewButton();
  loadDecoder();
  pollMessages();
  setInterval(pollMessages, POLL_MS);
})();
