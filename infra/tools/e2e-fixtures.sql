-- The PEOPLE that the browser flows of the work orders need and that no screen makes without a round trip of invitations: a technician profile for
-- technician.a (so the Dispatcher can assign orders to him) and a second technician, a person who never signs in (so that "an order of another
-- technician" exists). The ORDERS, their customers and services are made by the flows themselves, through the API and the screens
-- (create, assign, schedule, start...). Everything is fictitious and marked (the phone 00000000 and 00000001, the person e2e.tecnico@example.test);
-- `make e2e-cleanup` removes it. Run as the container superuser (make test-e2e): row level security does not apply to it.
BEGIN;

INSERT INTO technicians (company_id, user_id, phone)
SELECT cu.company_id, cu.user_id, '00000000'
FROM company_user cu JOIN users u ON u.id = cu.user_id
WHERE u.email = 'technician.a@example.test'
  AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.company_id = cu.company_id AND t.user_id = cu.user_id);

INSERT INTO users (id, email, name, password)
VALUES ('0193a5c2-7b1e-7e2e-9a1b-000000000e01', 'e2e.tecnico@example.test', 'Técnico E2E Outro', 'not-a-hash-nobody-signs-in')
ON CONFLICT DO NOTHING;
INSERT INTO company_user (company_id, user_id, role_key)
SELECT c.id, '0193a5c2-7b1e-7e2e-9a1b-000000000e01', 'technician' FROM companies c WHERE c.name = 'Empresa Demo A'
ON CONFLICT DO NOTHING;
INSERT INTO technicians (id, company_id, user_id, phone)
SELECT '0193a5c2-7b1e-7e2e-9a1b-000000000e02', c.id, '0193a5c2-7b1e-7e2e-9a1b-000000000e01', '00000001' FROM companies c WHERE c.name = 'Empresa Demo A'
ON CONFLICT DO NOTHING;

COMMIT;
