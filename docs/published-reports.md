# Published Reports

## Scope
The first report type is a sales summary for one Mitra and a selected date range. It snapshots completed SQL sales and records the voucher username, package, sale timestamp, HPP, end-user selling price, and margin for each line.

## Publication and revisions
- Only Superadmin with `reports.publish` may publish or withdraw reports.
- A unique report scope is one Mitra + report type + period start + period end.
- Publishing an existing scope creates a new numbered revision. Earlier JSON snapshots remain unchanged.
- Withdrawing a report hides it from Mitra but retains the report and revision history for Superadmin.
- The snapshot is generated from SQL sales; it does not query or mutate MikroTik.

## Access
- Superadmin can view all published and withdrawn reports.
- Mitra with `reports.view` can only view reports for its own active agent profile, and only while published.
- Mitra has no report publish, edit, or withdrawal actions.
- All publish/withdraw web actions require CSRF validation and write an audit event.

## Migration
Apply `database/migrations/202612300011_create_published_reports.sql` after migrations 000–010 (before the print-controls migration 012). The migration seeds the report permissions and assigns read access to the Mitra role.
