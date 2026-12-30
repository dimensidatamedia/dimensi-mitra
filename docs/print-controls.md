# Global Print Controls and Templates

## Global access controls
Superadmin manages three database-backed switches:
- `printing_enabled`: master switch. When OFF, all report printing is blocked.
- `printing_superadmin_enabled`: permits Superadmin printing when the master switch is ON.
- `printing_mitra_enabled`: permits Mitra to print only its own published reports when the master switch is ON.

Defaults are safe: global printing OFF, Superadmin role switch ON, Mitra role switch OFF. The global switch is authoritative.

## Report template
The initial `sales_summary` template configures:
- A4 or Letter paper.
- Portrait or landscape orientation.
- Header and footer text.
- Visibility of financial summary and transaction detail sections.

The template stores configuration fields only. It does not accept arbitrary HTML, JavaScript, or PHP. All template text and report data are HTML-escaped when rendered.

## Routes and access
- `GET /print-settings`: Superadmin with `printing.manage`.
- `POST /print-settings`: save global switches; CSRF protected and audited.
- `POST /print-settings/template`: save template options; CSRF protected and audited.
- `GET /reports/print?id=<report_id>`: prints the latest published revision, only if the global and role switches permit it. Mitra ownership is enforced in SQL at retrieval time.

The print page is a read-only rendering of the immutable SQL report snapshot. It does not query or mutate MikroTik. The browser print dialog is opened by a same-origin JavaScript asset compatible with the application's Content Security Policy.

## Migration
Apply `database/migrations/202612300012_create_print_controls.sql` after migrations 000–011.
