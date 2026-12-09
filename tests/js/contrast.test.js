'use strict';
// Dev-only: WCAG contrast of both palettes in style.css (text 4.5:1, UI parts 3:1).
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '../../public_html/agentntfy/assets/style.css'), 'utf8');

function vars(block) {
  const out = {};
  const re = /--([a-z-]+):\s*(#[0-9a-fA-F]{6});/g;
  let m;
  while ((m = re.exec(block))) {
    out[m[1]] = m[2];
  }
  return out;
}
const darkBlock = /^:root \{([\s\S]*?)^\}/m.exec(css)[1];
const lightBlock = /@media \(prefers-color-scheme: light\) \{\s*:root \{([\s\S]*?)\n  \}/.exec(css)[1];
const dark = vars(darkBlock);
const light = Object.assign({}, dark, vars(lightBlock));

function lum(hex) {
  const c = [1, 3, 5].map((i) => {
    const v = parseInt(hex.slice(i, i + 2), 16) / 255;
    return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}
function ratio(a, b) {
  const x = lum(a);
  const y = lum(b);
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

const TEXT = [
  ['text', 'bg'], ['text', 'surface'], ['muted', 'bg'], ['muted', 'surface'], ['placeholder', 'bg'],
  ['link', 'bg'], ['link', 'surface'], ['primary-text', 'primary-bg'], ['primary-text', 'primary-hover'],
  ['text', 'chip-bg'], ['muted', 'chip-bg'], ['muted', 'kind-reply-bg'],
  ['muted', 'kind-signed-bg'], ['text', 'kind-reply-bg'],
  ['text', 'kind-signed-bg'], ['kind-reply-fg', 'kind-reply-bg'],
  ['kind-signed-fg', 'kind-signed-bg'], ['claim-fg', 'claim-bg'], ['link', 'chip-bg'],
  // connection status (Live / Offline / Error)
  ['ok-fg', 'ok-bg'], ['bad-fg', 'bad-bg']
];
const UI = [
  ['border', 'bg'], ['border', 'surface'], ['focus', 'bg'], ['focus', 'surface'],
  ['border', 'kind-reply-bg'], ['border', 'kind-signed-bg'],
  // status badge outline and marker on the card
  ['ok-fg', 'surface'], ['bad-fg', 'surface']
];

[['dark', dark], ['light', light]].forEach(([name, p]) => {
  test(name + ' palette: text pairs reach 4.5:1', () => {
    TEXT.forEach(([f, b]) => {
      assert.ok(ratio(p[f], p[b]) >= 4.5, name + ' ' + f + ' on ' + b + ' = ' + ratio(p[f], p[b]).toFixed(2));
    });
  });
  test(name + ' palette: UI pairs reach 3:1', () => {
    UI.forEach(([f, b]) => {
      assert.ok(ratio(p[f], p[b]) >= 3, name + ' ' + f + ' on ' + b + ' = ' + ratio(p[f], p[b]).toFixed(2));
    });
  });
});

test('primary button is white on #0369a1 at 5.93:1', () => {
  assert.strictEqual(dark['primary-text'], '#ffffff');
  assert.strictEqual(dark['primary-bg'], '#0369a1');
  assert.ok(Math.abs(ratio('#ffffff', '#0369a1') - 5.93) < 0.02);
});
