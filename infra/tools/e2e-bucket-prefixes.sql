-- The prefixes of the bucket that belong to the orders of the browser flows (customers named 'E2E Cliente %'), one per line, for e2e-bucket-cleanup.php.
-- Run as the container superuser (make e2e-cleanup), before e2e-cleanup.sql removes the orders.
SELECT 'companies/' || company_id || '/work-orders/' || id || '/'
FROM work_orders
WHERE customer_id IN (SELECT id FROM customers WHERE name LIKE 'E2E Cliente %');
