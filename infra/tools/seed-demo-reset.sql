-- Removes what `make seed-demo` (apps/api/database/seeders/DemoSeeder.php) created, and nothing else: the development seed (two companies, eight people and
-- their links) and anything a developer made by hand stay. The markers of the demonstration data are:
--   customers: e-mail at @demo.example.test (their contacts, addresses, equipment and ORDERS go with them);
--   service categories: sort_order 777 (their services go with them);
--   technicians: phone 551190000nnnn (the API keeps the country code) (the profile of technician.a and technician.b and the two new profiles per company), and the people demo.tecnico*@example.test.
-- Run as the container superuser (make seed-demo-reset): row level security does not apply to it, and `session_replication_role = replica` switches off the
-- append only triggers of audit_logs and the guards of the orders for this transaction. This is the maintenance path of infra/tools/e2e-cleanup.sql: the
-- application roles cannot delete an audit event, an order or an assignment, by design (BR-AUD-04, BR-CUS-13).
BEGIN;
SET LOCAL session_replication_role = replica;

CREATE TEMP TABLE demo_customers ON COMMIT DROP AS SELECT id FROM customers WHERE email LIKE '%@demo.example.test';
CREATE TEMP TABLE demo_orders ON COMMIT DROP AS SELECT id FROM work_orders WHERE customer_id IN (SELECT id FROM demo_customers);
CREATE TEMP TABLE demo_categories ON COMMIT DROP AS SELECT id FROM service_categories WHERE sort_order = 777;
CREATE TEMP TABLE demo_services ON COMMIT DROP AS SELECT id FROM services WHERE category_id IN (SELECT id FROM demo_categories);
CREATE TEMP TABLE demo_users ON COMMIT DROP AS SELECT id FROM users WHERE email LIKE 'demo.tecnico%@example.test';
CREATE TEMP TABLE demo_technicians ON COMMIT DROP AS SELECT id FROM technicians WHERE phone LIKE '551190000%' OR user_id IN (SELECT id FROM demo_users);

-- An order of a demonstration customer made with a service or a technician that is not the demonstration's would stop the removal of those: say so instead of leaving a half cleaned database
DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM work_orders WHERE service_id IN (SELECT id FROM demo_services) AND id NOT IN (SELECT id FROM demo_orders))
     OR EXISTS (SELECT 1 FROM work_orders WHERE technician_id IN (SELECT id FROM demo_technicians) AND id NOT IN (SELECT id FROM demo_orders)) THEN
    RAISE EXCEPTION 'an order that is not of the demonstration uses a service or a technician of the demonstration: nothing was removed';
  END IF;
END $$;

CREATE TEMP TABLE demo_audit ON COMMIT DROP AS
  SELECT id FROM audit_logs
  WHERE entity_id IN (SELECT id FROM demo_customers) OR entity_id IN (SELECT id FROM demo_orders) OR entity_id IN (SELECT id FROM demo_services)
     OR entity_id IN (SELECT id FROM demo_categories) OR entity_id IN (SELECT id FROM demo_technicians) OR entity_id IN (SELECT id FROM demo_users);

DELETE FROM audit_log_client_data WHERE audit_log_id IN (SELECT id FROM demo_audit);
DELETE FROM audit_logs WHERE id IN (SELECT id FROM demo_audit);
DELETE FROM idempotency_keys WHERE (resource_type = 'work_order' AND resource_id IN (SELECT id FROM demo_orders))
                                OR (resource_type = 'customer' AND resource_id IN (SELECT id FROM demo_customers));

DELETE FROM work_order_comments WHERE work_order_id IN (SELECT id FROM demo_orders);
DELETE FROM work_order_attachments WHERE work_order_id IN (SELECT id FROM demo_orders);
DELETE FROM work_order_materials WHERE work_order_id IN (SELECT id FROM demo_orders);
DELETE FROM work_order_status_history WHERE work_order_id IN (SELECT id FROM demo_orders);
DELETE FROM work_order_assignments WHERE work_order_id IN (SELECT id FROM demo_orders);
DELETE FROM work_orders WHERE id IN (SELECT id FROM demo_orders);

DELETE FROM customer_assets WHERE customer_id IN (SELECT id FROM demo_customers);
DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM demo_customers);
DELETE FROM customer_contacts WHERE customer_id IN (SELECT id FROM demo_customers);
DELETE FROM customers WHERE id IN (SELECT id FROM demo_customers);

DELETE FROM services WHERE id IN (SELECT id FROM demo_services);
DELETE FROM service_categories WHERE id IN (SELECT id FROM demo_categories);

DELETE FROM technician_specialties WHERE technician_id IN (SELECT id FROM demo_technicians);
DELETE FROM technicians WHERE id IN (SELECT id FROM demo_technicians);
DELETE FROM user_remember_tokens WHERE user_id IN (SELECT id FROM demo_users);
DELETE FROM company_user WHERE user_id IN (SELECT id FROM demo_users);
DELETE FROM users WHERE id IN (SELECT id FROM demo_users);

-- The numbers are given back: the counter goes to the highest number that remains (0 when none), as it was before the demonstration
UPDATE company_counters c SET last_value = COALESCE((SELECT max(w.number_seq) FROM work_orders w WHERE w.company_id = c.company_id), 0), updated_at = now()
WHERE c.name = 'work_order';

COMMIT;
