'use strict';
// Dev-only: style.css uses design tokens for every margin, padding, gap, font-size and
// border-radius outside the :root blocks (spec: web-inspector "Design tokens").
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '../../public_html/agentntfy/assets/style.css'), 'utf8');

const PROPS = /(?:^|[{;\s])((?:margin|padding)(?:-(?:top|right|bottom|left|inline|block)(?:-start|-end)?)?|(?:row-|column-)?gap|font-size|border(?:-(?:top|bottom)-(?:left|right))?-radius)\s*:\s*([^;}]+)/g;
const KEYWORDS = ['0', 'auto', 'inherit'];
const ALLOWED = ['-1px']; // .sr-only margin

// Strip comments and every `:root { ... }` block (the token and colour definitions).
function outsideRoot(source) {
  return source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/:root\s*\{[^}]*\}/g, '');
}

function rawValues(source) {
  const bad = [];
  let m;
  PROPS.lastIndex = 0;
  const text = outsideRoot(source);
  while ((m = PROPS.exec(text))) {
    m[2].trim().split(/\s+/).forEach((part) => {
      const ok = /^var\(--(?:space|text|radius)-[a-z0-9]+\)$/.test(part) ||
        KEYWORDS.indexOf(part) >= 0 || ALLOWED.indexOf(part) >= 0;
      if (!ok) {
        bad.push(m[1] + ': ' + part);
      }
    });
  }
  return bad;
}

function tokens() {
  const root = /^:root \{([\s\S]*?)^\}/m.exec(css)[1];
  const out = {};
  const re = /--((?:space|text|radius)-[a-z0-9]+):\s*([^;]+);/g;
  let m;
  while ((m = re.exec(root))) {
    out[m[1]] = m[2].trim();
  }
  return out;
}

function px(value) {
  const m = /^([\d.]+)(rem|px)$/.exec(value);
  assert.ok(m, 'unexpected token value ' + value);
  return m[2] === 'rem' ? parseFloat(m[1]) * 16 : parseFloat(m[1]);
}

test('the checker catches raw values and accepts tokens', () => {
  assert.deepStrictEqual(rawValues('.a { padding: 0.6rem 1rem; }'), ['padding: 0.6rem', 'padding: 1rem']);
  assert.deepStrictEqual(rawValues('.a { font-size: 13px; border-radius: 6px; gap: .5em }'),
    ['font-size: 13px', 'border-radius: 6px', 'gap: .5em']);
  assert.deepStrictEqual(rawValues(':root { --space-1: 0.25rem; }\n.a { margin: 0 var(--space-1) auto; }'), []);
});

test('style.css uses tokens for spacing, font sizes and radii', () => {
  assert.deepStrictEqual(rawValues(css), []);
});

test('spacing, type and radius tokens have the specified sizes', () => {
  const t = tokens();
  assert.deepStrictEqual(['space-1', 'space-2', 'space-3', 'space-4', 'space-5', 'space-6'].map((k) => px(t[k])),
    [4, 8, 12, 16, 24, 32]);
  assert.deepStrictEqual(['text-xs', 'text-sm', 'text-base', 'text-lg', 'text-xl'].map((k) => px(t[k])),
    [12, 14, 16, 20, 24]);
  assert.ok(t['radius-sm'] && t['radius-md'] && t['radius-full']);
});

test('h1 is larger than h2', () => {
  const t = tokens();
  const size = (sel) => {
    const m = new RegExp('(?:^|\\n)' + sel + ' \\{ font-size: var\\(--([a-z0-9-]+)\\); \\}').exec(css);
    assert.ok(m, sel + ' font-size rule');
    return px(t[m[1]]);
  };
  assert.strictEqual(size('h1'), 24);
  assert.strictEqual(size('h2'), 20);
});
