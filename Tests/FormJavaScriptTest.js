'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Element {
    constructor(properties = {}) {
        this.classList = { add() {}, toggle() {}, remove() {} };
        this.listeners = {};
        this.isConnected = true;
        this.attributes = {};
        Object.assign(this, properties);
    }

    setAttribute(key, value) { this.attributes[key] = value; }
    addEventListener(key, listener) { this.listeners[key] = listener; }
    removeAttribute(key) { delete this.attributes[key]; }
    focus() {}
    checkValidity() { return !this.required || Boolean(this.value); }
    scrollIntoView() {}
}

function createForm(token, mode = 'receipt', legacy = false) {
    const amount = new Element({ value: '' });
    const preset = new Element({ dataset: { sepaAmount: '25' } });
    const receipt = new Element({ checked: false });
    const street = new Element({ name: 'address[street]', value: '10 Example Road' });
    const email = new Element({ name: legacy ? 'address[email]' : 'email', value: 'test@example.org' });
    const emailBlock = new Element({ dataset: { sepaEmailField: mode }, querySelector: () => email });
    const address = new Element({ querySelectorAll: () => legacy ? [street, email] : [street] });
    const submit = new Element();
    const confirmation = new Element();
    const error = new Element();
    const result = new Element();
    const fields = {
        '[data-sepa-custom-amount]': amount,
        '[data-sepa-submit]': submit,
        '[data-sepa-result]': result,
        '[data-sepa-qr-code]': new Element(),
        '[data-sepa-result-purpose]': new Element(),
        '[data-sepa-result-amount]': new Element(),
        '[data-sepa-confirmation]': confirmation,
        '[data-sepa-error]': error,
        '[data-sepa-receipt-toggle]': receipt,
        '[data-sepa-receipt-address]': address,
        '[data-sepa-email-field]': legacy ? null : emailBlock,
        '[name="formToken"]': new Element({ value: token }),
    };
    return new Element({
        dataset: { sepaEndpoint: '/club/de/api/sepa-donate/qr-code' },
        querySelector: (selector) => fields[selector],
        querySelectorAll: (selector) => ({
            '[data-sepa-amount]': [preset],
            '[data-sepa-copy]': [],
            '[data-sepa-message]': [],
        })[selector],
        amount, preset, receipt, email, emailBlock, street, submit, error, confirmation, result,
    });
}

async function main() {
    const first = createForm('first');
    const second = createForm('second', 'optional');
    const legacy = createForm('legacy', 'receipt', true);
    const requests = [];
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../Resources/Public/JavaScript/sepa_donate.js'), 'utf8'), {
        document: {
            querySelectorAll: () => [first, second, legacy],
            getElementById: () => ({ textContent: JSON.stringify({
                prepared: 'Überweisungsdaten bereit',
                email_invalid: 'Ungültige E-Mail-Adresse',
            }) }),
            documentElement: { lang: 'de' },
        },
        console,
        FormData,
        fetch: async (url, options) => {
            requests.push([url, Object.fromEntries(options.body)]);
            const ok = options.body.get('formToken') !== 'second';
            return { ok, json: async () => ok
                ? { qrCode: '', purpose: 'REF', amount: '25.00' }
                : { error: 'email_invalid' } };
        },
    });
    assert.equal(first.emailBlock.hidden, true);
    assert.equal(first.email.disabled, true);
    assert.equal(first.street.disabled, true);
    assert.equal(second.emailBlock.hidden, false);
    assert.equal(second.email.required, false);

    first.preset.listeners.click();
    second.preset.listeners.click();
    legacy.preset.listeners.click();
    legacy.receipt.checked = true;
    legacy.receipt.listeners.change();
    first.submit.listeners.click();
    second.submit.listeners.click();
    legacy.submit.listeners.click();
    await new Promise((resolve) => setImmediate(resolve));

    assert.deepEqual(requests, [
        ['/club/de/api/sepa-donate/qr-code', { amount: '25', formToken: 'first', company: '' }],
        ['/club/de/api/sepa-donate/qr-code', { amount: '25', formToken: 'second', company: '', email: 'test@example.org' }],
        ['/club/de/api/sepa-donate/qr-code', {
            amount: '25', formToken: 'legacy', company: '', withReceipt: '1',
            'address[street]': '10 Example Road', 'address[email]': 'test@example.org',
        }],
    ]);
    assert.equal(first.confirmation.textContent, 'Überweisungsdaten bereit');
    assert.equal(first.submit.disabled, true);
    assert.equal(second.error.textContent, 'Ungültige E-Mail-Adresse');
    assert.equal(second.submit.disabled, false);
    console.log('Multiple form and JavaScript workflow checks passed');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
