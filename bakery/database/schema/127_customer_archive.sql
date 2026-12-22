-- owner-approved-core-column
-- Archive a customer who no longer exists (closed, replaced, moved away).
-- NULL: not archived. A timestamp: archived at that moment.
-- An archived customer is always inactive (is_active = 0). Archiving goes
-- through bakery_customer_set_archived(), which makes the customer inactive
-- first, so future demand is retired the same way as "Make inactive".
-- Order, delivery, invoice and billing history are not touched.
-- Plain ADD COLUMN so MySQL on Staging and Live accepts the file.

ALTER TABLE customers
  ADD COLUMN archived_at TIMESTAMP NULL DEFAULT NULL;
