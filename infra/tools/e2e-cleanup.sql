-- Removes what the browser flows (infra/e2e/browser/flows.test.mjs) leave in the development database: the fictitious person and
-- invitation of the invitation flow (e2e.invite.*@example.test), the technician profile of that person (with its specialties and audit
-- events), the fictitious catalog of the catalog flow (category 'E2E Categoria %', service 'E2E Serviço %', with the audit events of the
-- service) and the fictitious customers of the customer flow (name 'E2E Cliente %') with their contacts, addresses, equipment, audit
-- events and idempotency keys, then the work orders of those customers (the ones the order flows created and took through the workflow,
-- by the screens and the API: their assignments, the rows of the status history, the audit events and the idempotency keys), the technician
-- profile and the person of the fixtures (`e2e-fixtures.sql`: the people only, no orders any more),
-- and the counter of the numbers, put back to the highest number that is left. Run as the container superuser (make e2e-cleanup):
-- row level security does not apply to it, and `session_replication_role = replica` switches off the append only triggers
-- of audit_logs for this transaction.
BEGIN;
SET LOCAL session_replication_role = replica;

-- The customers of the flows (name 'E2E Cliente <timestamp> Ltda', and the one of the fixtures) and the work orders that point at them go FIRST:
CREATE TEMP TABLE e2e_customers ON COMMIT DROP AS SELECT id FROM customers WHERE name LIKE 'E2E Cliente %';
CREATE TEMP TABLE e2e_orders ON COMMIT DROP AS SELECT id FROM work_orders WHERE customer_id IN (SELECT id FROM e2e_customers);
CREATE TEMP TABLE e2e_customer_audit ON COMMIT DROP AS
  SELECT id FROM audit_logs
  WHERE (entity_type = 'customer' AND entity_id IN (SELECT id FROM e2e_customers))
     OR (entity_type = 'work_order' AND entity_id IN (SELECT id FROM e2e_orders));

DELETE FROM audit_log_client_data WHERE audit_log_id IN (SELECT id FROM e2e_customer_audit);
DELETE FROM audit_logs WHERE id IN (SELECT id FROM e2e_customer_audit);
DELETE FROM idempotency_keys WHERE (resource_type = 'customer' AND resource_id IN (SELECT id FROM e2e_customers))
                                OR (resource_type = 'work_order' AND resource_id IN (SELECT id FROM e2e_orders));
DELETE FROM idempotency_keys WHERE resource_type = 'work_order_attachment'
                               AND resource_id IN (SELECT id FROM work_order_attachments WHERE work_order_id IN (SELECT id FROM e2e_orders));
DELETE FROM work_order_comments WHERE work_order_id IN (SELECT id FROM e2e_orders);
DELETE FROM work_order_attachments WHERE work_order_id IN (SELECT id FROM e2e_orders);
DELETE FROM work_order_materials WHERE work_order_id IN (SELECT id FROM e2e_orders);
DELETE FROM work_order_status_history WHERE work_order_id IN (SELECT id FROM e2e_orders);
DELETE FROM work_order_assignments WHERE work_order_id IN (SELECT id FROM e2e_orders);
DELETE FROM work_orders WHERE id IN (SELECT id FROM e2e_orders);
DELETE FROM customer_assets WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customer_contacts WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customers WHERE id IN (SELECT id FROM e2e_customers);

CREATE TEMP TABLE e2e_invitations ON COMMIT DROP AS SELECT id FROM invitations WHERE email LIKE 'e2e.invite.%@example.test';
CREATE TEMP TABLE e2e_users ON COMMIT DROP AS SELECT id FROM users WHERE email LIKE 'e2e.invite.%@example.test';
CREATE TEMP TABLE e2e_technicians ON COMMIT DROP AS SELECT id FROM technicians WHERE user_id IN (SELECT id FROM e2e_users);
CREATE TEMP TABLE e2e_services ON COMMIT DROP AS SELECT id FROM services WHERE name LIKE 'E2E Serviço %';
CREATE TEMP TABLE e2e_audit ON COMMIT DROP AS
  SELECT id FROM audit_logs
  WHERE entity_id IN (SELECT id FROM e2e_invitations) OR entity_id IN (SELECT id FROM e2e_users) OR actor_user_id IN (SELECT id FROM e2e_users)
    OR entity_id IN (SELECT id FROM e2e_technicians) OR entity_id IN (SELECT id FROM e2e_services);

DELETE FROM audit_log_client_data WHERE audit_log_id IN (SELECT id FROM e2e_audit);
DELETE FROM audit_logs WHERE id IN (SELECT id FROM e2e_audit);
DELETE FROM notification_attempts WHERE notification_id IN (SELECT id FROM notifications WHERE recipient_email LIKE 'e2e.invite.%@example.test');
DELETE FROM notifications WHERE recipient_email LIKE 'e2e.invite.%@example.test';
DELETE FROM invitations WHERE id IN (SELECT id FROM e2e_invitations);
DELETE FROM technician_specialties WHERE technician_id IN (SELECT id FROM e2e_technicians);
DELETE FROM technicians WHERE id IN (SELECT id FROM e2e_technicians);
DELETE FROM user_remember_tokens WHERE user_id IN (SELECT id FROM e2e_users);
DELETE FROM company_user WHERE user_id IN (SELECT id FROM e2e_users);
DELETE FROM users WHERE id IN (SELECT id FROM e2e_users);

-- The catalog of the catalog flow: the service first (it points at the category), then the category
DELETE FROM services WHERE id IN (SELECT id FROM e2e_services);
DELETE FROM service_categories WHERE name LIKE 'E2E Categoria %';

-- The services and the category of the fixtures (the services of the catalog flow went above, `E2E Serviço %`); any order that used them is gone
DELETE FROM services WHERE name LIKE 'E2E Serviço %';
DELETE FROM service_categories WHERE name LIKE 'E2E Categoria %';

-- The technician profile that the fixtures gave to technician.a (the marker is the phone 00000000) and the second technician of the fixtures
DELETE FROM technicians WHERE phone IN ('00000000', '00000001');
DELETE FROM company_user WHERE user_id IN (SELECT id FROM users WHERE email = 'e2e.tecnico@example.test');
DELETE FROM users WHERE email = 'e2e.tecnico@example.test';

-- A material with a cost locks the currency of the company (BR-TEN-13): with the materials of the flows gone and none with a cost left, the lock is as it was
UPDATE companies SET currency_locked_at = NULL
WHERE currency_locked_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM work_order_materials m WHERE m.company_id = companies.id AND m.unit_cost IS NOT NULL);

-- The numbers are given back: the counter goes to the highest number that remains (0 when none), as it was before the flows
UPDATE company_counters c SET last_value = COALESCE((SELECT max(w.number_seq) FROM work_orders w WHERE w.company_id = c.company_id AND w.number_seq < 900000), 0), updated_at = now()
WHERE c.name = 'work_order';

COMMIT;
