-- Removes what the browser flows (infra/e2e/browser/flows.test.mjs) leave in the development database: the fictitious person and
-- invitation of the invitation flow (e2e.invite.*@example.test), the technician profile of that person (with its specialties and audit
-- events), the fictitious catalog of the catalog flow (category 'E2E Categoria %', service 'E2E Serviço %', with the audit events of the
-- service) and the fictitious customers of the customer flow (name 'E2E Cliente %') with their contacts, addresses, equipment, audit
-- events and idempotency keys. Run as the container superuser (make e2e-cleanup):
-- row level security does not apply to it, and `session_replication_role = replica` switches off the append only triggers
-- of audit_logs for this transaction.
BEGIN;
SET LOCAL session_replication_role = replica;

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

-- Customers of the customer flow (name 'E2E Cliente <timestamp> Ltda'), children first
CREATE TEMP TABLE e2e_customers ON COMMIT DROP AS SELECT id FROM customers WHERE name LIKE 'E2E Cliente %';
CREATE TEMP TABLE e2e_customer_audit ON COMMIT DROP AS SELECT id FROM audit_logs WHERE entity_type = 'customer' AND entity_id IN (SELECT id FROM e2e_customers);

DELETE FROM audit_log_client_data WHERE audit_log_id IN (SELECT id FROM e2e_customer_audit);
DELETE FROM audit_logs WHERE id IN (SELECT id FROM e2e_customer_audit);
DELETE FROM idempotency_keys WHERE resource_type = 'customer' AND resource_id IN (SELECT id FROM e2e_customers);
DELETE FROM customer_assets WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customer_contacts WHERE customer_id IN (SELECT id FROM e2e_customers);
DELETE FROM customers WHERE id IN (SELECT id FROM e2e_customers);

COMMIT;
