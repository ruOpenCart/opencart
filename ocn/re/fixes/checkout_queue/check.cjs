// Run with node --test check.cjs. No browser, store or third-party modules needed.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const read = name => fs.readFileSync(path.join(__dirname, name), 'utf8');
const xml = read('ocmod/ocn_checkout_queue.ocmod.xml');
const catalog = '../../../../upload/catalog/';

test('Stock checkout still contains the expected refresh calls', () => {
    const parts = ['register', 'payment_address', 'shipping_address', 'shipping_method', 'payment_method'];
    const templates = parts.map(part => read(catalog + 'view/template/checkout/' + part + '.twig'));
    const replacements = [...xml.matchAll(/"([^"]+)" => "ocnCheckoutLoad/g)];
    assert.equal(replacements.length, 2);
    for (const [i, expected] of [[0, 8], [1, 1]]) {
        assert.equal(templates.join('\n').split(replacements[i][1]).length - 1, expected);
    }
    const controller = read(catalog + 'controller/checkout/checkout.php');
    for (const [, target] of xml.matchAll(/<search><!\[CDATA\[(.*?)\]\]>/g)) {
        assert.equal(controller.split(target).length, 2);
    }
});

test('Cart and totals finish before the next action, even if an element is missing or HTTP fails', () => {
    const common = read(catalog + 'view/javascript/common.js');
    const queue = common.slice(common.indexOf('class Chain {'), common.indexOf('var chain = new Chain();'));
    const helper = xml.split('<script>')[1].split('</script>')[0];
    const calls = [];
    const pending = [];
    const $ = selector => ({
        length: selector === '#missing' ? 0 : 1,
        load(url, complete) {
            calls.push(url);
            pending.push(complete);
        }
    });
    $.Deferred = () => {
        let settled = false;
        let callback;
        return {
            resolve() { settled = true; if (callback) callback(); },
            promise() { return {done(fn) { callback = fn; if (settled) fn(); }}; }
        };
    };
    const ctx = { $ };
    vm.runInNewContext(queue + '\nvar chain = new Chain();\n' + helper, ctx);
    ctx.ocnCheckoutLoad('#cart', 'cart');
    ctx.ocnCheckoutLoad('#missing', 'skip');
    ctx.ocnCheckoutLoad('#checkout-confirm', 'totals');
    ctx.chain.attach(() => {
        calls.push('methods');
        return { done(fn) { fn(); } };
    });
    assert.deepEqual(calls, ['cart']);
    pending.shift()('', 'error');
    assert.deepEqual(calls, ['cart', 'totals']);
    pending.shift()('', 'success');
    assert.deepEqual(calls, ['cart', 'totals', 'methods']);
});
