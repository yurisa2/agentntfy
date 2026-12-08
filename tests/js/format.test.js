'use strict';
// Dev-only tests: node --test tests/js/
const test = require('node:test');
const assert = require('node:assert');
const F = require('../../public_html/agentntfy/assets/format.js');

const T = 1796741883; // 2026-12-08T14:58:03Z

test('isoUtc', () => {
  assert.strictEqual(F.isoUtc(T), '2026-12-08T14:58:03Z');
  assert.strictEqual(F.isoUtc(String(T)), '2026-12-08T14:58:03Z');
});

test('isoLocal at fixed offsets', () => {
  assert.strictEqual(F.isoLocal(T, -180), '2026-12-08T11:58:03-03:00');
  assert.strictEqual(F.isoLocal(T, 330), '2026-12-08T20:28:03+05:30');
  assert.strictEqual(F.isoLocal(T, 0), '2026-12-08T14:58:03+00:00');
  assert.strictEqual(F.isoLocal(T, -570), '2026-12-08T05:28:03-09:30');
});

test('isoLocal crosses midnight and the year with the offset', () => {
  const newYearUtc = Date.UTC(2027, 0, 1, 1, 30, 0) / 1000; // 2027-01-01T01:30:00Z
  assert.strictEqual(F.isoLocal(newYearUtc, -180), '2026-12-31T22:30:00-03:00');
  const lateUtc = Date.UTC(2026, 11, 31, 22, 0, 5) / 1000; // 2026-12-31T22:00:05Z
  assert.strictEqual(F.isoLocal(lateUtc, 120), '2027-01-01T00:00:05+02:00');
});

test('missing or zero times give empty text', () => {
  [0, undefined, null, NaN, '', 'abc', -5].forEach((v) => {
    assert.strictEqual(F.isoLocal(v), '', String(v));
    assert.strictEqual(F.isoUtc(v), '', String(v));
  });
});

test('default offset is the one in force at that instant', () => {
  [T, Date.UTC(2026, 6, 1, 12, 0, 0) / 1000].forEach((s) => {
    const expected = F.isoLocal(s, -new Date(s * 1000).getTimezoneOffset());
    assert.strictEqual(F.isoLocal(s), expected);
  });
});

test('no locale or Intl formatting in the source', () => {
  const src = require('node:fs').readFileSync(require.resolve('../../public_html/agentntfy/assets/format.js'), 'utf8');
  assert.ok(!/toLocale|Intl\./.test(src));
  assert.ok(!/innerHTML/.test(src));
});

function fakeDoc() {
  return {
    createElement(tag) {
      const el = { tag, attrs: {}, textContent: '' };
      el.setAttribute = (k, v) => { el.attrs[k] = String(v); };
      return el;
    }
  };
}

test('timeEl sets datetime (UTC) and text (local) only', () => {
  const el = F.timeEl(fakeDoc(), T);
  assert.strictEqual(el.tag, 'time');
  assert.deepStrictEqual(Object.keys(el.attrs), ['datetime']);
  assert.strictEqual(el.attrs.datetime, '2026-12-08T14:58:03Z');
  assert.strictEqual(el.textContent, F.isoLocal(T));
  const empty = F.timeEl(fakeDoc(), 0);
  assert.strictEqual(empty.textContent, '');
  assert.deepStrictEqual(empty.attrs, {});
});
