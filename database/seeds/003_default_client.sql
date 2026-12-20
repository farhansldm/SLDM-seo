INSERT IGNORE INTO clients (id, workspace_id, company_name, status, retainer_amount, retainer_cycle, created_at)
VALUES (
    '00000000-0000-4000-8000-000000000201',
    '00000000-0000-4000-8000-000000000001',
    'RR Car Wash Parramatta',
    'active',
    NULL,
    'monthly',
    UTC_TIMESTAMP()
);

UPDATE projects
SET client_id = '00000000-0000-4000-8000-000000000201'
WHERE id = '00000000-0000-4000-8000-000000000101'
  AND (client_id IS NULL OR client_id = '');
