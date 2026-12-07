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
  var saveTokenBtn = document.getElementById('save-token-btn');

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

  function setText(id, text) {
    var el = document.getElementById(id);
    if (el) {
      el.textContent = text;
    }
  }

  function promptForToken(message) {
    setText(topic ? 'poll-status' : 'topics-status', message);
    if (tokenInput) {
      tokenInput.value = '';
      tokenInput.focus();
    }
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

  if (tokenInput) {
    tokenInput.value = getToken();
    tokenInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && saveTokenBtn) {
        saveTokenBtn.click();
      }
    });
  }
  if (saveTokenBtn && tokenInput) {
    saveTokenBtn.addEventListener('click', function () {
      setToken(tokenInput.value.trim());
      needToken = false;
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

  function loadTopics() {
    var list = document.getElementById('topic-list');
    if (!list) {
      return;
    }
    function clearList() {
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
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
        clearList();
        setText('topics-status', data.topics.length === 0
          ? 'No topics yet. Publish a message via curl or open a topic above.'
          : '');
        data.topics.forEach(function (t) {
          var li = document.createElement('li');
          var a = document.createElement('a');
          a.href = basePath + '/' + encodeURIComponent(String(t.topic));
          a.textContent = String(t.topic);
          li.appendChild(a);
          var ts = document.createElement('span');
          ts.className = 'muted ts';
          ts.textContent = t.updated_at ? new Date(t.updated_at * 1000).toLocaleString() : '';
          li.appendChild(ts);
          list.appendChild(li);
        });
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

  function badge(className, text, title) {
    var span = document.createElement('span');
    span.className = 'badge-small ' + className;
    span.textContent = text;
    if (title) {
      span.title = title;
    }
    return span;
  }

  function renderMessage(msg) {
    if (!feed || !msg || !msg.id) {
      return;
    }
    // An X-Sequence-ID update keeps the id: redraw it in place of the old copy.
    var previous = seenIds[msg.id];
    if (previous && previous.dataset.version === JSON.stringify(msg)) {
      return;
    }

    var article = document.createElement('article');
    article.className = 'msg priority-' + String(Number(msg.priority) || 3);

    var header = document.createElement('div');
    header.className = 'msg-header';

    var titleEl = document.createElement('strong');
    titleEl.textContent = msg.title ? String(msg.title) : '(no title)';
    header.appendChild(titleEl);

    var metaEl = document.createElement('span');
    metaEl.className = 'muted';
    var timeStr = msg.time ? new Date(msg.time * 1000).toLocaleString() : '';
    metaEl.textContent = 'P' + String(msg.priority || 3) + ' · ' + timeStr + ' · #' + String(msg.id);
    header.appendChild(metaEl);
    article.appendChild(header);

    var pre = document.createElement('pre');
    pre.className = 'msg-body';
    pre.textContent = typeof msg.message === 'string' ? msg.message : '';
    article.appendChild(pre);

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
    if (typeof msg.sender === 'string' && msg.sender !== '') {
      badges.appendChild(badge('badge-sender', 'from ' + msg.sender));
    }
    if (typeof msg.reply_to === 'string' && msg.reply_to !== '') {
      badges.appendChild(badge('badge-reply', '\u21a9 #' + msg.reply_to, 'Reply to message ' + msg.reply_to));
    }
    if (typeof msg.claimed_by === 'string' && msg.claimed_by !== '') {
      var expires = Number(msg.claim_expires_at) || 0;
      var expired = expires > 0 && expires * 1000 < Date.now();
      badges.appendChild(badge(expired ? 'badge-claim expired' : 'badge-claim',
        (expired ? 'claim expired: ' : 'claimed by ') + msg.claimed_by,
        expires ? 'Until ' + new Date(expires * 1000).toLocaleString() : ''));
    }
    if (typeof msg.sequence_id === 'string' && msg.sequence_id !== '') {
      badges.appendChild(badge('badge-seq', 'seq ' + msg.sequence_id));
    }
    if (msg.data && typeof msg.data === 'object') {
      badges.appendChild(badge('badge-data', 'data', JSON.stringify(msg.data)));
    }
    if (badges.childNodes.length > 0) {
      article.appendChild(badges);
    }

    article.dataset.version = JSON.stringify(msg);
    seenIds[msg.id] = article;
    if (previous && previous.parentNode === feed) {
      feed.removeChild(previous);
    }
    feed.appendChild(article);
  }

  function pollMessages() {
    if (needToken && !getToken()) {
      return; // wait for the user to enter a token after a 401
    }
    if (polling) {
      return;
    }
    polling = true;
    var url = basePath + '/' + encodeURIComponent(topic) + '/json?poll=1&since=' + encodeURIComponent(lastId);
    fetch(url, { headers: authHeaders(), cache: 'no-store' })
      .then(function (res) {
        if (res.status === 401) {
          handleUnauthorized();
          return '';
        }
        if (!res.ok) {
          setText('poll-status', 'Error ' + res.status);
          return '';
        }
        setText('poll-status', 'Live');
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
        setText('poll-status', 'Offline');
      })
      .then(function () {
        polling = false;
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
            setText('poll-status', 'Slow down: try again in ' + wait + ' s');
            return null;
          }
          if (!res.ok) {
            setText('poll-status', 'Publish failed (' + res.status + ')');
            return null;
          }
          return res.json();
        })
        .then(function (msg) {
          if (msg) {
            renderMessage(msg);
            if (bodyEl) {
              bodyEl.value = '';
            }
          }
        })
        .catch(function () {
          setText('poll-status', 'Publish error');
        });
    });
  }

  pollMessages();
  setInterval(pollMessages, POLL_MS);
})();
