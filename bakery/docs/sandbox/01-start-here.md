# Sandbox — start here

This packet is for Jasmine. It is the short way into Sour Flour OS. The longer manuals can wait.

Sour Flour is a wholesale bakery in San Francisco. The software runs one delivery date: what stores ordered, what the kitchen should bake, who drives which stops, and what the salesperson is following up.

You will practice on **Staging**.

| | |
| --- | --- |
| Sign in | https://staging.sourflour.org/login.php |
| Your first page | Sandbox, after the Jasmine code |
| Live bakery | `bakery.sourflour.org/bake/` — do not use this |

After you sign in, look for the word **Staging**. If you do not see it, close the tab.

Danny will give you three 4-digit codes. They are not written in this repository. Do not put them in Git, email, or a screenshot.

| Code | Who you are | Where you land |
| --- | --- | --- |
| Jasmine | Manager. On Staging this login is the existing Jasmine administrator, and it opens the Sandbox first. | Sandbox |
| Sales | Salesperson | Sales Home |
| Driver | Driver | My Route |

The same sign-in page is used for all three. Type one code, look around, then log out before you try the next code.

## The six seats

Start here, in this order. Each one already exists. You are improving them, not replacing them.

1. **Driver** — the van phone. Use the Driver code.
2. **Driver Manager** — who drives which stops, and the driver records. Use the Jasmine code.
3. **Customer Orders** — Daily Orders for one date. Jasmine code.
4. **Production Planning** — Production Center for one delivery date. Jasmine code.
5. **Sales** — the salesperson phone. Sales code.
6. **Sales Manager** — the same sales screens, from the Jasmine code. There is no separate sales-manager role. The manager seat is that job.

Details and the first checks are in `02-the-six-seats.md`. The sheets you will mark up are in `03-test-templates.md`.

## One rule before you edit anything

A **dated** order is one store on one calendar date. A **standing** order is the weekly habit. Changing Wednesday for one store does not change their usual Wednesday, and it does not change any other store. People say: dated beats standing, per customer.

Do not clear a day, commit a bake plan, or confirm a delivery on your first visit. Confirming a stop writes the bill.

## How a change gets to the bakery

1. You change the code in Git and push the branch.
2. Someone syncs those files to Staging (`staging.sourflour.org`). A Git push does not do that by itself.
3. You check the change on Staging, on your phone, with the right code.
4. When Danny says it is ready, he sends Staging to Live. You do not upload files to the live bakery.

Your first job is to walk the six seats and fill in the test sheets. The sheets are allowed to be wrong. Fixing them is part of the work.
