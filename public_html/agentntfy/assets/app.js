/*
 * AgentNtfy web inspector. The HTML pages are data-free shells: every topic and
 * message comes from the token-protected API. All dynamic text is inserted with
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

  // Any 401: forget the stored token and ask again.
  function handleUnauthorized() {
    setToken('');
    promptForToken('Token rejected. Enter a valid API token above.');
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
      refresh();
    });
  }

  // ---- Dashboard -------------------------------------------------------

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
    if (!getToken()) {
      promptForToken('Set your API token above to load topics.');
      return;
    }
    fetch(basePath + '/api/topics', { headers: authHeaders(), cache: 'no-store' })
      .then(function (res) {
        if (res.status === 401) {
          handleUnauthorized();
          return null;
        }
        if (!res.ok) {
          setText('topics-status', 'Error ' + res.status);
          return null;
        }
        return res.json();
      })
      .then(function (data) {
        if (!data || !Array.isArray(data.topics)) {
          return;
        }
        while (list.firstChild) {
          list.removeChild(list.firstChild);
        }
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

  function renderMessage(msg) {
    if (!feed || !msg || !msg.id || seenIds[msg.id]) {
      return;
    }
    seenIds[msg.id] = true;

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

    feed.appendChild(article);
  }

  function pollMessages() {
    if (!getToken()) {
      promptForToken('Enter your API token above to watch this topic.');
      return;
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
      if (!getToken()) {
        promptForToken('Enter your API token above before posting.');
        return;
      }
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
