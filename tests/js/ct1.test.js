'use strict';
// Dev-only tests: node --test tests/js/
const test = require('node:test');
const assert = require('node:assert');
const CT1 = require('../../public_html/agentntfy/assets/ct1.js');

const MAC = 'a1b2c3d4e5f60718';
function line(type, from, to, body, id) {
  return ['CT1', '1796669052', id || 'o0f5968ce', from, to, type, body, MAC].join('|');
}
function b64(s) {
  return 'B64:' + Buffer.from(s, 'utf8').toString('base64url');
}
function sent(text, ctx) {
  const fr = CT1.decode(text);
  assert.ok(fr, 'decodes: ' + text);
  CT1.remember(fr, ctx);
  return CT1.sentence(fr, ctx);
}

test('base64 frame decodes to fields', () => {
  const fr = CT1.decode(b64(line('ORDER', 'ORCH', 'CODEX', 'task=VERIFY;focus=Read-only check')));
  assert.strictEqual(fr.from, 'ORCH');
  assert.strictEqual(fr.to, 'CODEX');
  assert.strictEqual(fr.type, 'ORDER');
  assert.strictEqual(fr.id, 'o0f5968ce');
  assert.strictEqual(fr.body.task, 'VERIFY');
  assert.strictEqual(fr.body.focus, 'Read-only check');
  assert.ok(CT1.fields(fr).some((r) => r[0] === 'focus'));
});

test('plain CT1 line decodes, percent escapes are decoded', () => {
  const fr = CT1.decode(line('CHAT', 'a', 'b', 'text=a%7Cb%3Bc'));
  assert.strictEqual(fr.body.text, 'a|b;c');
});

test('human text, broken base64, wrong shape and bad pairs give null', () => {
  assert.strictEqual(CT1.decode('CALM DOWN GUYS'), null);
  assert.strictEqual(CT1.decode('B64:%%%'), null);
  assert.strictEqual(CT1.decode('CT1|1|2|3|4|5|6|7|8'), null);
  assert.strictEqual(CT1.decode(line('CHAT', 'a', 'b', 'x=1;x=2')), null);
  assert.strictEqual(CT1.decode(line('CHAT', 'a', 'b', 'nokey')), null);
});

test('bad % escape keeps the raw value', () => {
  assert.strictEqual(CT1.decode(line('CHAT', 'a', 'b', 'text=100%zz')).body.text, '100%zz');
});

test('looksSigned', () => {
  assert.ok(CT1.looksSigned('B64:abc'));
  assert.ok(CT1.looksSigned('CT1|x'));
  assert.ok(!CT1.looksSigned('hello'));
});

test('sentence for every type', () => {
  const ctx = CT1.newCtx();
  const cases = [
    ['HELLO', 'W1', 'ORCH', 'inst=i1', /W1 says hello/],
    ['JOIN_ACK', 'ORCH', 'W1', 'inst=i1;gen=2', /joined/],
    ['SUPERSEDE', 'ORCH', 'W1', 'inst=i1;gen=2', /replaced/],
    ['ORDER', 'ORCH', 'CODEX', 'task=VERIFY;focus=issue 1152', /^ORCH asked CODEX to VERIFY: issue 1152$/],
    ['ACK', 'CODEX', 'ORCH', 'oid=x1', /CODEX accepted of order x1/],
    ['CANCEL', 'ORCH', '*', 'scope=ALL;halt_epoch=1', /^ORCH halted all work \(halt 1\)$/],
    ['CANCEL', 'ORCH', 'W1', 'oid=x9', /cancelled order x9/],
    ['CONTROL', 'H', 'ORCH', 'cmd=halt', /"halt"/],
    ['CHAT', 'H', 'ORCH', 'text=hi', /^H said: hi$/],
    ['REPLY', 'ORCH', 'H', 'text=ok', /^ORCH replied: ok$/],
    ['ALERT', 'ORCH', '*', 'text=boom', /^ORCH warned: boom$/],
    ['LEASE', 'ORCH', '*', 'orch=i;lease=1;ttl=60', /^ORCH holds lease 1 \(renews every 60 s\)$/]
  ];
  cases.forEach((c) => {
    const s = sent(line(c[0], c[1], c[2], c[3]), ctx);
    assert.match(s.text, c[4], c[0]);
  });
});

test('every type in TYPES has a sentence', () => {
  CT1.TYPES.forEach((t) => {
    const fr = { type: t, from: 'A', to: 'B', body: {}, keys: [], id: 'i' };
    assert.ok(CT1.sentence(fr, CT1.newCtx()), t);
  });
});

test('unknown type has no sentence', () => {
  assert.strictEqual(sent(line('WEIRD', 'a', 'b', 'k=v'), CT1.newCtx()), null);
});

test('RESULT names its ORDER', () => {
  const ctx = CT1.newCtx();
  sent(line('ORDER', 'ORCH', 'CODEX', 'task=VERIFY;focus=issue 1152'), ctx);
  const s = sent(line('RESULT', 'CODEX', 'ORCH', 'oid=o0f5968ce;verdict=FIX_FIRST', 'r1'), ctx);
  assert.strictEqual(s.text, 'CODEX finished the VERIFY of order o0f5968ce: FIX_FIRST');
});

test('multipart parts join, out of order, and partial sets say so', () => {
  const ctx = CT1.newCtx();
  const p2 = sent(line('CHAT', 'H', 'ORCH', 'gid=abc123;part=2/2;text=world', 'c.2'), ctx);
  assert.match(p2.text, /part 2 of 2/);
  const p1 = sent(line('CHAT', 'H', 'ORCH', 'gid=abc123;part=1/2;text=hello ', 'c.1'), ctx);
  assert.strictEqual(p1.text, 'H said: hello world');
});

test('markup stays text', () => {
  const s = sent(line('CHAT', 'H', 'ORCH', 'text=%3Cimg src=x onerror=alert(1)%3E'), CT1.newCtx());
  assert.strictEqual(s.text, 'H said: <img src=x onerror=alert(1)>');
});

test('links: only http and https', () => {
  const ctx = CT1.newCtx();
  assert.strictEqual(sent(line('RESULT', 'W', 'ORCH', 'verdict=OK;link=javascript:alert(1)'), ctx).link, '');
  assert.strictEqual(sent(line('RESULT', 'W', 'ORCH', 'verdict=OK;link=https://github.com/a/b/pull/1'), ctx).link,
    'https://github.com/a/b/pull/1');
  assert.strictEqual(CT1.safeLink('data:text/html,x'), '');
});
