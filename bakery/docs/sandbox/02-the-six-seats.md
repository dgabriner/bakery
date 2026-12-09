# The six seats

Open the Sandbox after the Jasmine code. Each card links to a screen that already runs the bakery. Read this beside the screen. The date at the top of a screen is the delivery date you are talking about. If it is the wrong date, change the date before you trust what you see.

## 1. Driver

**Code:** Driver. **Screen:** My Route (`driver.php`).

This is the phone on the van. You should not see Production, Daily Orders, or the manager menu. The Sandbox Driver login is tied to one existing driver, so the route you see is that driver's stops.

A stop is one store. The useful path on a stop is photo, then pieces and credits, then cash, then confirm. Confirming is the moment the bill is written. The price stays the price from that moment.

**Leave it alone the first time:** do not confirm a stop.

## 2. Driver Manager

**Code:** Jasmine. **Screens:** Driver Assignment (`driver_assignment.php`), then Driver Management (`drivers.php`).

Driver Assignment is one date: which driver has which stops. Driver Management is the people and their usual routes. Those are different jobs. A missing driver on today's list is not the same problem as a driver record that is wrong every week.

**Leave it alone the first time:** do not move a stop to another driver.

## 3. Customer Orders

**Code:** Jasmine. **Screen:** Daily Orders (`daily_orders.php`).

This is the order book for one delivery date. You should be able to see the standing habit and the dated order for a store. If they differ, the dated order is what that store gets that day. The habit is still there for next week.

**Leave it alone the first time:** do not clear the day, and do not generate the week.

## 4. Production Planning

**Code:** Jasmine. **Screens:** Production Center (`production_center.php`), then Production Manager (`production_manager.php`).

Production Center is where a manager plans one delivery date and can commit that plan for the bakers. Until it is committed, the bake list should say it is not committed. Production Manager is the board next to that plan: dough, volume, and whether the route matches what was ordered.

The screen is labeled by delivery date. The kitchen may be baking the day before.

**Leave it alone the first time:** do not commit a plan.

## 5. Sales

**Code:** Sales. **Screen:** Sales Home (`sales_home.php`).

This is the salesperson's phone. The menu is Sales Home, Leads, and Customers. Leads is one pipeline. You should not be able to open Production Center or Driver Assignment. Customers here is a lookup.

A lead is not a store order yet. Moving a lead along the pipeline is not, by itself, a dated order.

**Leave it alone the first time:** do not change a lead's stage.

## 6. Sales Manager

**Code:** Jasmine. **Screens:** Sales Home and Sales Leads (`leads.php`).

There is no role named Sales Manager. Managers and administrators can open the same sales screens, and they can also open orders, production, and drivers. That wider seat is the sales manager for this sandbox. Use it when a sales question needs the order book. Use the Sales code when you need to see what the salesperson is allowed to see.

**Leave it alone the first time:** do not mark a lead won, and do not create a customer.

## What you are improving

After you have walked a seat, write what was confusing in `03-test-templates.md`. A good note names the screen, the date you had open, what you expected, and what the screen did. "Make it nicer" is not enough to change the code.
