# Metric definitions

All of these are computed in `src/metrics.mjs`. Pages do not keep a second formula.

| Name | Definition | Not this |
|---|---|---|
| Ordered pieces | Sum of `days.pieces` in the staging copy for the dates that exist in the period | Delivered pieces, store-credit removed, a zero for a missing date |
| Order dollars | Sum of `days.dollars` for those same dates | An invoice, a payment, a profit |
| Door credits | Sum of `days.credits`, which ties to the sum of customer `credits` | The product named Store credit, and not a dollar amount |
| Store credit | The catalog line `Store credit` (7,716 pieces and a negative dollar amount in the copy) | Door credits |
| Standing week | Sum of the seven standing quantities for **active** stores | Inactive templates, including a large one that is flagged separately |
| Service window | August 2 through December 9, 2026. Last island of dates before the copy's today, gaps of at most 3 days, after dropping a leading month with fewer than 8 dates | The scattered 2025 dates, and December 11–17 |
| On the books ahead | Recorded dates on or after December 11. In this copy they match active standing exactly | A completed week |
| Confirmed line value | Live November export: delivered quantity times the price saved on that delivery. $29,963.54 | The staging November order dollars, $135,092.54 |
| November delivered pieces | 48,150 on those confirmed invoices, out of 68,397 ordered on the same invoices | The staging November order book, 207,363 pieces |
| Ingredient cost | Live cost page. Zero products have one | A contribution margin |
| Load score | Stops + pieces/80 + deliver-by windows/2 | Minutes, miles, or a claim that one driver is slower |

Missing dates are left out. They are not filled with zero.

The product-dollar total in the copy is $8,260.98 higher than the order-dollar total. Both numbers are shown. They are not forced to match.

Stop pieces are lower than order pieces by 154,066. A stop is an assignment. Many orders have no stop in the copy.

Customer product lists are the leading products stored on the profile (often eight). They are not the full basket. A product missing from that list is not proof the store never buys it.

Standing beat a leave-one-out weekday average on the service window: mean absolute error 1,880 pieces versus 2,127. Sunday still averages 3,233 pieces against a standing template of 2,001. Wednesday averages 6,576 against 5,088. The heavy days sit close to the template, which is why standing wins overall. The backtest uses today's template against past orders, so a template edit since the summer is inside the error.
