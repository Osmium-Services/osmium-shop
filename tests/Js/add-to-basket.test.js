// Run from this repo's root with:  node --test tests/Js/add-to-basket.test.js
// Node's built-in runner, no npm. Loads the real public/add-to-basket.js into a fake browser (DOM, fetch, events,
// location, alert) so the add-to-basket click can be driven without a browser.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SCRIPT = fs.readFileSync(path.join(__dirname, '../../public/add-to-basket.js'), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

class FakeEvent {
    constructor(type, init = {}) {
        this.type = type;
        this.detail = init.detail;
        this.cancelable = init.cancelable === true;
        this.defaultPrevented = false;
    }

    preventDefault() {
        if (this.cancelable) this.defaultPrevented = true;
    }
}

/** An element with attributes and event listeners; dispatchEvent returns false when a listener prevented the default. */
function element(attributes = {}) {
    const el = { attributes: { ...attributes }, listeners: {}, value: '' };
    el.getAttribute = (name) => (name in el.attributes ? el.attributes[name] : null);
    el.setAttribute = (name, value) => { el.attributes[name] = String(value); };
    el.removeAttribute = (name) => { delete el.attributes[name]; };
    el.addEventListener = (type, fn) => { (el.listeners[type] ||= []).push(fn); };
    el.dispatchEvent = (event) => {
        (el.listeners[event.type] || []).forEach((fn) => fn(event));
        return !event.defaultPrevented;
    };
    return el;
}

function select(valueIds) {
    const options = valueIds.map((id) => element(id === null ? {} : { 'data-value-id': id }));
    const el = element();
    el.options = options;
    el.selectedIndex = options.length ? 0 : -1;
    return el;
}

/**
 * A product page with the markup contract from the script's header. `answer` is what the fake basket endpoint
 * returns; a function lets a test throw to simulate the network failing.
 */
function page({ token = 'tok-123', qty = '1', productpr = null, selects = [], productId = '34', basketUrl = null, answer = { success: true } } = {}) {
    const g = {};
    g.window = g;
    g.requests = [];
    g.alerts = [];
    g.location = { href: '' };
    g.alert = (message) => { g.alerts.push(message); };
    g.CustomEvent = FakeEvent;
    g.document = { listeners: {}, addEventListener: (type, fn) => { (g.document.listeners[type] ||= []).push(fn); } };

    const form = element({ 'data-native-basket-token': token });
    const qtyField = qty === null ? null : Object.assign(element(), { value: qty });
    const optionsField = productpr === null ? null : Object.assign(element(), { value: productpr });
    const selectEls = selects.map(select);
    form.querySelector = (sel) => (sel === '#qty' ? qtyField : sel === '#productpr' ? optionsField : null);
    form.querySelectorAll = (sel) => (sel === '.product-option-select' ? selectEls : []);

    const linkAttributes = { 'data-product-id': productId };
    if (basketUrl !== null) linkAttributes['data-basket-url'] = basketUrl;
    g.link = element(linkAttributes);
    g.link.closest = (sel) => (sel === 'form' ? form : null);

    g.fetch = async (url, options) => {
        g.requests.push({ url, options, body: JSON.parse(options.body) });
        const data = typeof answer === 'function' ? answer() : answer;
        return { json: async () => data };
    };

    vm.runInNewContext(SCRIPT, g);

    g.click = (target = g.link) => {
        const event = new FakeEvent('click', { cancelable: true });
        event.target = { closest: (sel) => (sel === '.native-add-to-cart' ? target : null) };
        g.document.listeners.click.forEach((fn) => fn(event));
        return event;
    };

    return g;
}

test('a click sends the product, quantity, options and the form token to the basket endpoint', async () => {
    const p = page({ qty: '3', productpr: ':0,12.50', selects: [['12'], ['40']] });

    p.click();
    await flush();

    assert.equal(p.requests.length, 1);
    assert.equal(p.requests[0].url, '/api/checkout-basket/');
    assert.equal(p.requests[0].options.method, 'POST');
    assert.equal(p.requests[0].options.credentials, 'same-origin');
    assert.equal(p.requests[0].options.headers['Content-Type'], 'application/json');
    assert.deepEqual(p.requests[0].body, {
        action: 'add',
        product_id: '34',
        quantity: 3,
        product_options: ':0,12.50',
        option_value_ids: [12, 40],
        csrf_token: 'tok-123',
    });
});

test('the click is taken over so the link does not navigate', () => {
    const p = page();

    assert.equal(p.click().defaultPrevented, true);
});

test('quantity defaults to 1 when the field is missing, empty, zero or not a number', async () => {
    for (const qty of [null, '', '0', 'abc']) {
        const p = page({ qty });
        p.click();
        await flush();

        assert.equal(p.requests[0].body.quantity, 1, `qty ${JSON.stringify(qty)}`);
    }
});

test('without an options field or selects, options are null and the id list is empty', async () => {
    const p = page({ productpr: null, selects: [] });

    p.click();
    await flush();

    assert.equal(p.requests[0].body.product_options, null);
    assert.deepEqual(p.requests[0].body.option_value_ids, []);
});

test('a select whose chosen option has no value id adds nothing', async () => {
    const p = page({ selects: [[null], ['7']] });

    p.click();
    await flush();

    assert.deepEqual(p.requests[0].body.option_value_ids, [7]);
});

test('a click that is not on an add-to-cart link does nothing', async () => {
    const p = page();

    const event = p.click(null);
    await flush();

    assert.equal(event.defaultPrevented, false);
    assert.equal(p.requests.length, 0);
});

test('a link outside a form sends nothing', async () => {
    const p = page();
    p.link.closest = () => null;

    p.click();
    await flush();

    assert.equal(p.requests.length, 0);
});

test('a second click while the first is in flight is ignored, and the link is marked busy then freed', async () => {
    const p = page();

    p.click();
    assert.equal(p.link.getAttribute('aria-disabled'), 'true');
    p.click();
    await flush();

    assert.equal(p.requests.length, 1);
    assert.equal(p.link.getAttribute('aria-disabled'), null);
});

test('success sends the visitor to the basket, or to the link\'s own basket url', async () => {
    const plain = page();
    plain.click();
    await flush();
    assert.equal(plain.location.href, '/basket/');

    const custom = page({ basketUrl: '/cart/' });
    custom.click();
    await flush();
    assert.equal(custom.location.href, '/cart/');
});

test('success fires osmium:basket-added with the response, and preventDefault stops the redirect', async () => {
    const seen = [];
    const answer = { success: true, count: 2 };
    const p = page({ answer });
    p.link.addEventListener('osmium:basket-added', (event) => { seen.push(event.detail); event.preventDefault(); });

    p.click();
    await flush();

    assert.deepEqual(seen, [answer]);
    assert.equal(p.location.href, '');
});

test('a refusal shows the server\'s message, or a generic one when it gives none', async () => {
    const refused = page({ answer: { success: false, error: 'Out of stock' } });
    refused.click();
    await flush();
    assert.deepEqual(refused.alerts, ['Out of stock']);
    assert.equal(refused.location.href, '');

    const silent = page({ answer: { success: false } });
    silent.click();
    await flush();
    assert.deepEqual(silent.alerts, ['Could not add this to your basket.']);
});

test('osmium:basket-error carries the message, and preventDefault stops the alert', async () => {
    const messages = [];
    const p = page({ answer: { success: false, error: 'Out of stock' } });
    p.link.addEventListener('osmium:basket-error', (event) => { messages.push(event.detail.message); event.preventDefault(); });

    p.click();
    await flush();

    assert.deepEqual(messages, ['Out of stock']);
    assert.deepEqual(p.alerts, []);
});

test('a network failure alerts a generic message and frees the link to try again', async () => {
    const p = page({ answer: () => { throw new Error('offline'); } });

    p.click();
    await flush();

    assert.deepEqual(p.alerts, ['Could not add this to your basket. Please try again.']);
    assert.equal(p.link.getAttribute('aria-disabled'), null);
    p.click();
    await flush();
    assert.equal(p.requests.length, 2);
});
