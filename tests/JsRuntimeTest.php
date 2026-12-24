<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;

final class JsRuntimeTest
{
    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            return;
        }

        $rootDir = dirname(__DIR__);
        $distDir = sys_get_temp_dir() . '/lyn_js_rt_' . getmypid();
        Lyn::build($rootDir . '/examples/app.lyn', $distDir, 'App', [], 'Test');

        $script = <<<'JS'
const fs = require('fs');
const assert = require('assert');

// Minimal DOM implementation to exercise lyn.js + compiled app.js end-to-end
class FakeNode {
  constructor(nodeType) {
    this.nodeType = nodeType;
    this.parentNode = null;
    this.childNodes = [];
  }
  get nextSibling() {
    if (!this.parentNode) return null;
    const idx = this.parentNode.childNodes.indexOf(this);
    return idx >= 0 && idx + 1 < this.parentNode.childNodes.length ? this.parentNode.childNodes[idx + 1] : null;
  }
  get parentElement() {
    return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null;
  }
  appendChild(node) {
    if (node.nodeType === 11) { // DocumentFragment
      const items = [...node.childNodes];
      for (const c of items) this.appendChild(c);
      return node;
    }
    if (node.parentNode) node.parentNode.removeChild(node);
    node.parentNode = this;
    this.childNodes.push(node);
    return node;
  }
  insertBefore(newNode, refNode) {
    if (!refNode) return this.appendChild(newNode);
    if (newNode.nodeType === 11) {
      const items = [...newNode.childNodes];
      for (const c of items) this.insertBefore(c, refNode);
      return newNode;
    }
    if (newNode.parentNode) newNode.parentNode.removeChild(newNode);
    const idx = this.childNodes.indexOf(refNode);
    newNode.parentNode = this;
    this.childNodes.splice(idx, 0, newNode);
    return newNode;
  }
  removeChild(node) {
    const idx = this.childNodes.indexOf(node);
    if (idx >= 0) {
      this.childNodes.splice(idx, 1);
      node.parentNode = null;
    }
    return node;
  }
  replaceChild(newNode, oldNode) {
    this.insertBefore(newNode, oldNode);
    return this.removeChild(oldNode);
  }
  get firstChild() { return this.childNodes[0] || null; }
  cloneNode(deep) {
    let copy;
    if (this.nodeType === 3) copy = new FakeText(this.nodeValue);
    else if (this.nodeType === 8) copy = new FakeComment(this.nodeValue);
    else if (this.nodeType === 11) copy = new FakeFrag();
    else {
      copy = new FakeElement(this.tagName);
      for (const [k, v] of this.attrs) copy.attrs.set(k, v);
      copy.value = this.value;
      copy.disabled = this.disabled;
      copy.checked = this.checked;
    }
    if (deep) for (const c of this.childNodes) copy.appendChild(c.cloneNode(true));
    return copy;
  }
}

class FakeElement extends FakeNode {
  constructor(tagName) {
    super(1);
    this.tagName = tagName.toUpperCase();
    this.attrs = new Map();
    this.listeners = new Map();
    this.style = {};
    this.value = '';
    this.disabled = false;
    this.checked = false;
  }
  setAttribute(k, v) {
    this.attrs.set(k, String(v));
    if (k === 'value') this.value = String(v);
    if (k === 'disabled') this.disabled = true;
  }
  getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
  get attributes() { return [...this.attrs].map(([name, value]) => ({ name, value })); }
  hasAttribute(k) { return this.attrs.has(k); }
  removeAttribute(k) {
    this.attrs.delete(k);
    if (k === 'disabled') this.disabled = false;
  }
  set className(v) { this.attrs.set('class', v); }
  get className() { return this.attrs.get('class') || ''; }
  addEventListener(ev, fn) {
    if (!this.listeners.has(ev)) this.listeners.set(ev, []);
    this.listeners.get(ev).push(fn);
  }
  dispatchEvent(evObj) {
    evObj.target = evObj.target || this;
    evObj.currentTarget = this;
    evObj.preventDefault = evObj.preventDefault || (() => {});
    for (const fn of (this.listeners.get(evObj.type) || [])) {
      fn(evObj);
    }
  }
  closest(selector) {
    if (selector === '[data-pe-id]') {
      let cur = this;
      while (cur) {
        if (cur.nodeType === 1 && cur.hasAttribute('data-pe-id')) return cur;
        cur = cur.parentNode;
      }
    }
    return null;
  }
  querySelectorAll(selector) {
    const res = [];
    const walk = (n) => {
      for (const c of n.childNodes) {
        if (c.nodeType === 1) {
          if (selector === '[data-pe-id]' && c.hasAttribute('data-pe-id')) res.push(c);
          if (selector === '[data-pe-e]' && c.hasAttribute('data-pe-e')) res.push(c);
          walk(c);
        }
      }
    };
    walk(this);
    return res;
  }
  get textContent() {
    return this.childNodes.map(c => c.nodeType === 3 ? c.nodeValue : (c.nodeType === 1 ? c.textContent : '')).join('');
  }
}

class FakeText extends FakeNode { constructor(v) { super(3); this.nodeValue = v; } }
class FakeComment extends FakeNode { constructor(v) { super(8); this.nodeValue = v; } }
class FakeFrag extends FakeNode { constructor() { super(11); } }

// Build a DOM tree matching Counter & TodoList SSR structure from index.html
const html = fs.readFileSync(process.argv[2] + '/index.html', 'utf8');
const stateMatches = [...html.matchAll(/<script type="application\/json" data-pe-state="([^"]+)">([\s\S]*?)<\/script>/g)];
const stateScripts = new Map(stateMatches.map(m => [m[1], m[2]]));
const idByComp = new Map(stateMatches.map(m => [JSON.parse(m[2]).component, m[1]]));

const docRoot = new FakeElement('body');

// Construct Counter DOM
const counterEl = new FakeElement('div');
counterEl.setAttribute('data-pe-id', idByComp.get('Counter'));
counterEl.setAttribute('data-pe-comp', 'Counter');
const pMetric = new FakeElement('p');
const strong = new FakeElement('strong');
strong.appendChild(new FakeComment('pe:t:0'));
strong.appendChild(new FakeText('3'));
strong.appendChild(new FakeComment('/pe:t:0'));
pMetric.appendChild(strong);
pMetric.appendChild(new FakeComment('pe:t:1'));
pMetric.appendChild(new FakeText('6'));
pMetric.appendChild(new FakeComment('/pe:t:1'));
const btnInc = new FakeElement('button'); btnInc.setAttribute('data-pe-e', '0');
const btnDec = new FakeElement('button'); btnDec.setAttribute('data-pe-e', '1');
const btnReset = new FakeElement('button'); btnReset.setAttribute('data-pe-e', '2');
counterEl.appendChild(pMetric);
counterEl.appendChild(btnInc);
counterEl.appendChild(btnDec);
counterEl.appendChild(btnReset);
docRoot.appendChild(counterEl);

// Construct TodoList DOM
const todoEl = new FakeElement('div');
todoEl.setAttribute('data-pe-id', idByComp.get('TodoList'));
todoEl.setAttribute('data-pe-comp', 'TodoList');
const form = new FakeElement('form'); form.setAttribute('data-pe-e', '0');
const input = new FakeElement('input'); input.setAttribute('data-pe-e', '1');
const submitBtn = new FakeElement('button'); submitBtn.setAttribute('data-pe-e', '2'); submitBtn.disabled = true;
form.appendChild(input); form.appendChild(submitBtn);
const pSummary = new FakeElement('p');
pSummary.appendChild(new FakeComment('pe:t:0'));
pSummary.appendChild(new FakeText('2'));
pSummary.appendChild(new FakeComment('/pe:t:0'));
const ul = new FakeElement('ul');
ul.appendChild(new FakeComment('pe:b:0'));
ul.appendChild(new FakeComment('/pe:b:0'));
todoEl.appendChild(form);
todoEl.appendChild(pSummary);
todoEl.appendChild(ul);
docRoot.appendChild(todoEl);

global.window = global;
FakeNode.ELEMENT_NODE = 1;
FakeNode.TEXT_NODE = 3;
FakeNode.COMMENT_NODE = 8;
FakeNode.DOCUMENT_FRAGMENT_NODE = 11;
global.Node = FakeNode;
global.NodeFilter = { SHOW_COMMENT: 128 };
global.CSS = { escape: (s) => s };
global.document = {
  readyState: 'complete',
  createElement: (t) => new FakeElement(t),
  createTextNode: (v) => new FakeText(v),
  createDocumentFragment: () => new FakeFrag(),
  querySelectorAll: (sel) => docRoot.querySelectorAll(sel),
  querySelector: (sel) => {
    const m = sel.match(/data-pe-state="([^"]+)"/);
    if (m && stateScripts.has(m[1])) {
      return { textContent: stateScripts.get(m[1]) };
    }
    return null;
  },
  createTreeWalker: (root) => {
    const comments = [];
    const walk = (n) => {
      for (const c of n.childNodes) {
        if (c.nodeType === 8) comments.push(c);
        if (c.nodeType === 1) walk(c);
      }
    };
    walk(root);
    let idx = 0;
    return { nextNode: () => (idx < comments.length ? comments[idx++] : null) };
  }
};

require(process.argv[2] + '/lyn.js');
require(process.argv[2] + '/app.js');

async function run() {
  // 1. Test Counter reactivity
  assert.strictEqual(strong.textContent, '3');
  btnInc.dispatchEvent({ type: 'click' });
  await Promise.resolve();
  assert.strictEqual(strong.textContent, '4');
  assert.strictEqual(pMetric.textContent, '48'); // 4 and doubled 8

  btnReset.dispatchEvent({ type: 'click' });
  await Promise.resolve();
  assert.strictEqual(strong.textContent, '3');

  // Decrement to 0 and check disabled attribute reactivity
  btnDec.dispatchEvent({ type: 'click' });
  btnDec.dispatchEvent({ type: 'click' });
  btnDec.dispatchEvent({ type: 'click' });
  await Promise.resolve();
  assert.strictEqual(strong.textContent, '0');
  assert.strictEqual(btnDec.disabled, true);

  // 2. Test TodoList initial block mount, input, submit, and item remove
  const initialLis = ul.childNodes.filter(n => n.nodeType === 1 && n.tagName === 'LI');
  assert.strictEqual(initialLis.length, 2);

  input.value = 'Ship Lyn';
  input.dispatchEvent({ type: 'input', target: input });
  await Promise.resolve();
  assert.strictEqual(submitBtn.disabled, false);

  form.dispatchEvent({ type: 'submit' });
  await Promise.resolve();
  assert.strictEqual(pSummary.textContent, '3');
  assert.strictEqual(input.value, '');

  const updatedLis = ul.childNodes.filter(n => n.nodeType === 1 && n.tagName === 'LI');
  assert.strictEqual(updatedLis.length, 3);
  assert.ok(updatedLis[2].textContent.includes('Ship Lyn'));

  // Click Remove button on the first todo item
  const firstRemoveBtn = updatedLis[0].childNodes.find(n => n.nodeType === 1 && n.tagName === 'BUTTON');
  firstRemoveBtn.dispatchEvent({ type: 'click' });
  await Promise.resolve();
  assert.strictEqual(pSummary.textContent, '2');
  const afterRemoveLis = ul.childNodes.filter(n => n.nodeType === 1 && n.tagName === 'LI');
  assert.strictEqual(afterRemoveLis.length, 2);
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
JS;

        $jsTestFile = $distDir . '/dom_test.js';
        file_put_contents($jsTestFile, $script);

        try {
            exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($jsTestFile) . ' ' . escapeshellarg($distDir) . ' 2>&1', $out, $rc);
            Assert::same(0, $rc, "JS DOM reactivity test failed:\n" . implode("\n", $out));
        } finally {
            @unlink($jsTestFile);
            @unlink($distDir . '/index.html');
            @unlink($distDir . '/app.js');
            @unlink($distDir . '/lyn.js');
            @rmdir($distDir);
        }
    }
}
