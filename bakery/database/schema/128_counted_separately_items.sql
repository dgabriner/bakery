-- Items the driver counts apart from the pan dulce total (claim #213).
--
-- A stop's pan dulce is one count of $0.69-style pieces. Barras ($5) and
-- bolillos (a price per store) are not pieces: counted inside that total they
-- change the stop's average piece price. A product with counted_separately = 1
-- stays out of the piece total, the piece price, the product split and door
-- credits. The driver is asked for its count on its own, and it is billed on
-- its own line at its own price.
--
-- Owner's prices (2026-12-20):
--   Barras  $5.00 catalog, and the store item for Casa latina, Casa Guadalupe
--           and Mi Reyna (the driver is asked for barras there).
--   Bolillo $0.50 at Mi Reyna, Conveniencie and Cordova; $0.69 at Casa latina
--           and Sutter.
-- Stores are matched by id and name together, so a database where either
-- differs is left alone and the office sets the price on Customer pricing.
--
-- Open future orders that already carry a Barras line move to $5, under the
-- same rule the Products page uses to reprice: not delivered, not invoiced,
-- not out for delivery or in transit, not before today, and not a stop with
-- an open special order. Their open order total follows. Delivered and
-- invoiced history keeps the price it was booked at.
--
-- Plain ALTER: the hosted database is MySQL, which has no ADD COLUMN IF NOT
-- EXISTS. schema_migrations records this id once. Do not re-run it.

ALTER TABLE products
  ADD COLUMN counted_separately TINYINT(1) NOT NULL DEFAULT 0;

UPDATE products SET counted_separately = 1, price = 5.00 WHERE name = 'Barras';

UPDATE products SET counted_separately = 1 WHERE name = 'Bolillo';

INSERT IGNORE INTO customer_product_prices (customer_id, product_id, unit_price)
SELECT c.id, p.id, 5.00
FROM customers c
JOIN products p ON p.name = 'Barras'
WHERE (c.id, c.name) IN ((70, 'Casa latina'), (69, 'Casa Guadalupe'), (88, 'Mi Reyna'));

INSERT IGNORE INTO customer_product_prices (customer_id, product_id, unit_price)
SELECT c.id, p.id, 0.50
FROM customers c
JOIN products p ON p.name = 'Bolillo'
WHERE (c.id, c.name) IN ((88, 'Mi Reyna'), (75, 'Conveniencie'), (76, 'Cordova'));

INSERT IGNORE INTO customer_product_prices (customer_id, product_id, unit_price)
SELECT c.id, p.id, 0.69
FROM customers c
JOIN products p ON p.name = 'Bolillo'
WHERE (c.id, c.name) IN ((70, 'Casa latina'), (95, 'Sutter'));

UPDATE daily_order_items doi
JOIN daily_orders d ON d.id = doi.daily_order_id
JOIN products p ON p.id = doi.product_id AND p.name = 'Barras'
SET doi.unit_price = 5.00,
    doi.line_total = ROUND(doi.quantity * 5.00, 2)
WHERE d.order_date >= CURDATE()
  AND d.status IN ('pending', 'confirmed', 'in_production', 'ready')
  AND d.delivery_confirmed_at IS NULL
  AND (d.square_invoice_id IS NULL OR d.square_invoice_id = '')
  AND COALESCE(doi.is_no_charge, 0) = 0
  AND COALESCE(doi.is_store_credit, 0) = 0
  AND doi.unit_price <> 5.00
  AND NOT EXISTS (
      SELECT 1 FROM daily_order_assignments doa
      WHERE doa.daily_order_id = d.id
        AND doa.delivery_status IN ('in_transit', 'delivered', 'failed', 'cancelled')
  )
  AND NOT EXISTS (
      SELECT 1 FROM billing_invoice_sends bis WHERE bis.daily_order_id = d.id
  )
  AND NOT EXISTS (
      SELECT 1 FROM special_orders so WHERE so.daily_order_id = d.id AND so.status = 'open'
  );

UPDATE daily_orders d
JOIN (
    SELECT doi.daily_order_id,
           SUM(CASE WHEN COALESCE(doi.is_no_charge, 0) = 1 THEN 0 ELSE doi.line_total END) AS chargeable
    FROM daily_order_items doi
    GROUP BY doi.daily_order_id
) t ON t.daily_order_id = d.id
SET d.total_amount = t.chargeable
WHERE d.order_date >= CURDATE()
  AND d.status IN ('pending', 'confirmed', 'in_production', 'ready')
  AND d.delivery_confirmed_at IS NULL
  AND (d.square_invoice_id IS NULL OR d.square_invoice_id = '')
  AND EXISTS (
      SELECT 1 FROM daily_order_items bdoi
      JOIN products bp ON bp.id = bdoi.product_id AND bp.name = 'Barras'
      WHERE bdoi.daily_order_id = d.id AND bdoi.unit_price = 5.00
  )
  AND NOT EXISTS (
      SELECT 1 FROM daily_order_assignments doa
      WHERE doa.daily_order_id = d.id
        AND doa.delivery_status IN ('in_transit', 'delivered', 'failed', 'cancelled')
  )
  AND NOT EXISTS (
      SELECT 1 FROM billing_invoice_sends bis WHERE bis.daily_order_id = d.id
  )
  AND NOT EXISTS (
      SELECT 1 FROM special_orders so WHERE so.daily_order_id = d.id AND so.status = 'open'
  );
