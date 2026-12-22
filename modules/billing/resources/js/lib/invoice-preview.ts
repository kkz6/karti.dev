import type { InvoiceFormData } from '../invoice-types';

// Inertia can clone line items on unrelated changes. Compare the actual request body.
export function invoicePreviewBody(data: InvoiceFormData): string | null {
    const { customer_id, version, invoice_date, due_date, currency, items, discount_mode, discount_value } = data;
    if (!customer_id || !currency || !items.length || items.some((line) => !line.description.trim() || !line.rate || !line.quantity)) {
        return null;
    }
    return JSON.stringify({ customer_id, version, invoice_date, due_date, currency, items, discount_mode, discount_value });
}
