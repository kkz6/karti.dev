import assert from 'node:assert/strict';
import test from 'node:test';
import { invoicePreviewBody } from '../../resources/js/lib/invoice-preview.ts';

const invoice = {
    customer_id: '1',
    currency: 'USD',
    items: [{ description: 'Development', quantity: '40', rate: '25.50', taxes: [] }],
    discount_mode: 'none',
    discount_value: '0',
};

test('note and billing edits leave the preview request unchanged across form clones', () => {
    const changed = { ...structuredClone(invoice), internal_note: 'Private', terms: 'Net 30', billing_details: { customer: {} } };
    assert.equal(invoicePreviewBody(changed), invoicePreviewBody(invoice));
    assert.equal('internal_note' in JSON.parse(invoicePreviewBody(changed)), false);
});

test('totals refresh for changed lines and wait for complete amounts', () => {
    const withRate = (rate) => ({ ...invoice, items: [{ ...invoice.items[0], rate }] });
    assert.notEqual(invoicePreviewBody(withRate('30')), invoicePreviewBody(invoice));
    assert.equal(invoicePreviewBody(withRate('')), null);
    assert.equal(invoicePreviewBody({ ...invoice, items: [] }), null);
});
