# Invoice & Payment

## Billing basis
Invoices are issued per Mitra from completed first-login sales in SQL. The invoice line amount is the sale's HPP snapshot, never the end-user selling price or margin.

Supported periods:
- `ten_day`: days 1–10, 11–20, or 21 through the last calendar day of the selected month.
- `monthly`: the full selected calendar month.

The selected date chooses its period. Only completed sales owned by the selected Mitra and sold inside that period are eligible. Each invoice line snapshots voucher username, package name, sale time, and HPP amount.

## Claims, reissue and void
`invoice_sale_claims` has a generated unique active-sale key. This prevents the same sale being included in two active invoices. Voiding an invoice releases its claims while retaining invoice, item, and claim history, so an eligible sale can be invoiced again. An invoice cannot be voided while it has net payment allocations; reverse those allocations first.

## Payments
Superadmin records confirmed receipts against a Mitra, then allocates amounts to that Mitra's invoices. Allocations lock both payment and invoice rows and check both remaining balances inside one SQL transaction. Partial payment and multiple allocations are supported. An allocation or unallocated payment is reversed by inserting a separate reversal row; accounting rows are never deleted.

Invoice status is refreshed after allocation/reversal. The due date is stored, while overdue is derived from due date and remaining balance in the presentation layer.

## Access
- Superadmin: issue/void invoices, record payments, allocate and reverse.
- Mitra: read-only access to invoices belonging to their own agent profile.
- No wallet, deposit, commission, or Mitra-side payment mutation is included.

## Migration
Apply `database/migrations/202612300010_create_billing_tables.sql` after migrations 000–009. Migrations are not run automatically by the web application. Back up the database before applying on a live environment.
