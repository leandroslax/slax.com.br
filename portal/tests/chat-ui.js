// Exercise the shipped JS on a minimal DOM. No HTTP or browser required.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const elements = [], keys = [], reads = [], handlers = {};
let output, poll, hidden = true, delivered = false;
const textarea = {value: 'Hello', focus() {}};
const button = {};
const form = {
  dataset: {apiUrl: '/local'},
  addEventListener(name, fn) { handlers[name] = fn; },
  append(el) { output = el; },
  querySelector(selector) {
    if (selector.includes('_csrf')) return {value:'synthetic'};
    if (selector.startsWith('textarea')) return textarea;
    if (selector.startsWith('button')) return button;
    return null;
  }
};
const feed = {
  dataset:{ticketId:'9'},
  getClientRects: () => [1],
  closest: () => hidden,
  appendChild(el) { elements.push(el); },
  querySelector(selector) {
    return selector.endsWith(':last-child') ? elements.at(-1) : elements.find(el => selector.includes('"' + el.id + '"'));
  }
};
const widget = {querySelector: selector => selector.includes('feed') ? feed : form};
const document = {
  querySelectorAll: selector => selector.includes('chat-widget') ? [widget] : [],
  querySelector: () => null,
  createElement: () => ({setAttribute(_, value) { this.id = value; }, getAttribute() { return this.id; }})
};
const window = {addEventListener() {}, setInterval(fn) { poll = fn; }};
const fetch = async (url, options) => {
  const data = options.body;
  if (data?.get('action') === 'send') {
    keys.push(data.get('request_key'));
    delivered = true;
    if (keys.length === 1) throw new TypeError('lost response');
  }
  if (data?.get('action') === 'read') reads.push(data.get('message_id'));
  const messages = delivered ? [1,2].map(id => ({
    id, sender_name:'<b>', body:'<img src=x>', created_label:'12:00', is_self:id===2
  })) : [];
  return {ok:true,json:async () => ({ok:true,messages})};
};
vm.runInNewContext(fs.readFileSync(__dirname + '/../portal.js','utf8'), {
  window, document, fetch, crypto:require('node:crypto').webcrypto, TypeError, FormData:MapForm
});
function MapForm() { return new Map(); }

(async () => {
  const submit = () => handlers.submit({preventDefault() {}});
  await Promise.all([submit(),submit()]);
  assert.equal(keys.length,1);
  assert.equal(textarea.value,'Hello');
  assert.match(output.value,/Tente novamente/);
  await submit();
  assert.match(keys[0],/^[a-f0-9]{32}$/);
  assert.equal(keys[0], keys[1]);
  assert.equal(textarea.value,'');
  assert.deepEqual(reads,[]);
  hidden = false;
  await poll();
  await poll();
  assert.deepEqual(reads,[2]);
  assert.deepEqual(elements.map(el=>el.id),['1','2']);
  assert.match(elements[0].innerHTML,/&lt;img/);
  assert.ok(!elements[0].innerHTML.includes('<b>'));
  await submit();
  assert.equal(keys.length,2);
  textarea.value='Hello';
  await submit();
  assert.notEqual(keys[1],keys[2]);
  console.log('PASS chat UI retry, overlap, escaping, hidden/read and fresh key');
})();
