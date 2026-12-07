/*
 * CT1 frame decoder for the AgentNtfy inspector. Pure functions: no DOM, no network,
 * no storage, no eval. The page has no key, so nothing here checks a signature.
 */
(function (root) {
  'use strict';

  var TYPES = ['HELLO', 'JOIN_ACK', 'SUPERSEDE', 'ORDER', 'ACK', 'RESULT', 'ERROR',
    'CANCEL', 'CONTROL', 'CHAT', 'REPLY', 'ALERT', 'LEASE'];
  var KEY_RE = /^[a-z][a-z0-9_]{0,31}$/;

  function b64urlDecode(s) {
    var t = s.replace(/-/g, '+').replace(/_/g, '/');
    while (t.length % 4 !== 0) {
      t += '=';
    }
    var bin = atob(t);
    var bytes = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) {
      bytes[i] = bin.charCodeAt(i);
    }
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
  }

  function pct(v) {
    try {
      return decodeURIComponent(v);
    } catch (e) {
      return v; // bad escape: keep the raw value
    }
  }

  // The wire text of a message: base64url-decoded when it starts with B64:, else as is.
  // Returns null when the base64 part is broken.
  function wireText(text) {
    if (typeof text !== 'string') {
      return null;
    }
    if (text.indexOf('B64:') === 0) {
      try {
        return b64urlDecode(text.slice(4).trim());
      } catch (e) {
        return null;
      }
    }
    return text;
  }

  function looksSigned(text) {
    return typeof text === 'string' && (text.indexOf('B64:') === 0 || text.indexOf('CT1|') === 0);
  }

  function decode(text) {
    var line = wireText(text);
    if (line === null) {
      return null;
    }
    line = line.replace(/[\r\n]+$/, '');
    var p = line.split('|');
    if (p.length !== 8 || p[0] !== 'CT1') {
      return null;
    }
    var body = {};
    var order = [];
    if (p[6] !== '') {
      var items = p[6].split(';');
      for (var i = 0; i < items.length; i++) {
        var at = items[i].indexOf('=');
        if (at < 1) {
          return null;
        }
        var k = items[i].slice(0, at);
        if (!KEY_RE.test(k) || Object.prototype.hasOwnProperty.call(body, k)) {
          return null;
        }
        body[k] = pct(items[i].slice(at + 1));
        order.push(k);
      }
    }
    return { ts: p[1], id: p[2], from: p[3], to: p[4], type: p[5], body: body, keys: order, mac: p[7] };
  }

  function fields(frame) {
    var rows = [['from', frame.from], ['to', frame.to], ['type', frame.type], ['id', frame.id],
      ['time', frame.ts]];
    frame.keys.forEach(function (k) {
      rows.push([k, frame.body[k]]);
    });
    return rows;
  }

  function newCtx() {
    return { orders: Object.create(null), parts: Object.create(null) };
  }

  // Remember what later frames need: ORDER task/focus by id, multipart pieces by sender and gid.
  function remember(frame, ctx) {
    if (frame.type === 'ORDER') {
      ctx.orders[frame.id] = { to: frame.to, task: frame.body.task || '', focus: frame.body.focus || '' };
    }
    var b = frame.body;
    if (b.gid && b.part && /^(CHAT|REPLY|ALERT)$/.test(frame.type)) {
      var m = /^(\d+)\/(\d+)$/.exec(b.part);
      if (m) {
        var key = frame.from + ':' + b.gid;
        var set = ctx.parts[key] || (ctx.parts[key] = {});
        set[m[1]] = b.text || '';
      }
    }
  }

  function joined(frame, ctx) {
    var b = frame.body;
    var m = b.part && b.gid ? /^(\d+)\/(\d+)$/.exec(b.part) : null;
    if (!m) {
      return { text: b.text || '', note: '' };
    }
    var set = ctx.parts[frame.from + ':' + b.gid] || {};
    var n = Number(m[2]);
    var out = '';
    for (var i = 1; i <= n; i++) {
      if (set[i] === undefined) {
        return { text: b.text || '', note: ' (part ' + m[1] + ' of ' + n + ')' };
      }
      out += set[i];
    }
    return { text: out, note: '' };
  }

  function safeLink(v) {
    return typeof v === 'string' && /^https?:\/\//i.test(v) ? v : '';
  }

  // One plain sentence per frame; unknown types and unusable frames return null (use Fields).
  function sentence(frame, ctx) {
    ctx = ctx || newCtx();
    var b = frame.body;
    var f = frame.from;
    var t = frame.to;
    var o = b.oid ? ctx.orders[b.oid] : null;
    var of = b.oid ? ' of order ' + b.oid : '';
    var task = o && o.task ? ' the ' + o.task : '';
    var link = '';
    var text = null;
    var j;
    switch (frame.type) {
      case 'HELLO':
        text = f + ' says hello' + (b.inst ? ' (instance ' + b.inst + ')' : '');
        break;
      case 'JOIN_ACK':
        text = f + ' joined' + (b.gen ? ' as generation ' + b.gen : '') + (b.lease ? ', lease ' + b.lease : '');
        break;
      case 'SUPERSEDE':
        text = f + ' was replaced by a newer start' + (b.gen ? ' (generation ' + b.gen + ')' : '');
        break;
      case 'ORDER':
        text = f + ' asked ' + t + ' to ' + (b.task || 'work') + (b.focus ? ': ' + b.focus : '');
        break;
      case 'ACK':
        text = f + ' accepted' + of;
        break;
      case 'RESULT':
        text = f + ' finished' + (task ? task : ' the work') + of + (b.verdict ? ': ' + b.verdict : '') +
          (b.note ? ' (' + b.note + ')' : '');
        link = safeLink(b.link);
        break;
      case 'ERROR':
        text = f + ' failed' + (task ? task : ' the work') + of + (b.reason ? ': ' + b.reason : '');
        break;
      case 'CANCEL':
        text = b.scope === 'ALL'
          ? f + ' halted all work' + (b.halt_epoch ? ' (halt ' + b.halt_epoch + ')' : '')
          : f + ' cancelled order ' + (b.oid || '?');
        break;
      case 'CONTROL':
        text = f + ' sent the command "' + (b.cmd || '') + '" to ' + t;
        break;
      case 'CHAT':
      case 'REPLY':
      case 'ALERT':
        j = joined(frame, ctx);
        text = f + (frame.type === 'CHAT' ? ' said' : frame.type === 'REPLY' ? ' replied' : ' warned') +
          j.note + ': ' + j.text;
        break;
      case 'LEASE':
        text = f + ' holds lease ' + (b.lease || '?') + (b.ttl ? ' (renews every ' + b.ttl + ' s)' : '');
        break;
      default:
        return null;
    }
    return { text: text, link: link };
  }

  var api = {
    TYPES: TYPES, decode: decode, fields: fields, sentence: sentence, newCtx: newCtx,
    remember: remember, safeLink: safeLink, looksSigned: looksSigned, wireText: wireText
  };
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
  root.CT1 = api;
})(typeof window !== 'undefined' ? window : globalThis);
