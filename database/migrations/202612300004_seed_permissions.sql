-- Permission catalog seed. Re-runnable by slug.
INSERT INTO permissions (name, slug, module, description) VALUES
('View dashboard', 'dashboard.view', 'dashboard', 'View the application dashboard.'),
('View users', 'users.view', 'users', 'View user accounts.'),
('Create users', 'users.create', 'users', 'Create Superadmin or Mitra accounts.'),
('Update users', 'users.update', 'users', 'Update user account details.'),
('Suspend users', 'users.suspend', 'users', 'Suspend or reactivate user accounts.'),
('View agents', 'agents.view', 'agents', 'View Mitra profiles.'),
('Create agents', 'agents.create', 'agents', 'Create Mitra profiles.'),
('Update agents', 'agents.update', 'agents', 'Update Mitra profiles.'),
('Manage roles', 'access.roles.manage', 'access', 'Assign platform roles.'),
('Manage permissions', 'access.permissions.manage', 'access', 'Manage permission catalog.'),
('View audit logs', 'audit.view', 'audit', 'View security audit logs.'),
('View assigned routers', 'routers.view', 'routers', 'View routers assigned to the authenticated Mitra.'),
('Manage routers', 'routers.manage', 'routers', 'Manage MikroTik router connections and assignments.'),
('Manage packages', 'packages.manage', 'packages', 'Manage hotspot packages and pricing.'),
('Manage vouchers', 'vouchers.manage', 'vouchers', 'Manage hotspot vouchers.'),
('View sales', 'sales.view', 'sales', 'View sales records.'),
('Manage invoices', 'invoices.manage', 'billing', 'Issue and manage invoices.'),
('Manage payments', 'payments.manage', 'billing', 'Record and allocate payments.'),
('Run synchronization', 'sync.run', 'sync', 'Run router synchronization.'),
('Manage cleanup', 'cleanup.manage', 'sync', 'Manage cleanup jobs.'),
('Publish reports', 'reports.publish', 'reports', 'Publish read-only reports to Mitra.')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);

-- Superadmin receives all current permissions; Mitra receives only safe baseline permissions.
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.slug = 'superadmin';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r
JOIN permissions p ON p.slug IN ('dashboard.view', 'sales.view', 'routers.view', 'vouchers.manage')
WHERE r.slug = 'mitra';

-- Keep the Mitra role limited to its own operational screens; agent directory
-- access is reserved for platform administrators.
DELETE rp FROM role_permissions rp
INNER JOIN roles r ON r.id = rp.role_id
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE r.slug = 'mitra' AND p.slug = 'agents.view';
