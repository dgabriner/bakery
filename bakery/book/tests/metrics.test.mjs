import assert from "node:assert/strict";
import test from "node:test";
import {
  addDays,
  backtest,
  balanceStops,
  briefingFacts,
  createModel,
  datesInRange,
  findings,
  forecastWeek,
  horizonCheck,
  leadingPairs,
  measurePeriod,
  parkDriver,
  peerSuggestions,
  priceFlags,
  reconcile,
  scenarioImpact,
  serviceWindow,
  sumDays,
  weekdayIndex,
  workloadScore,
  zipOf,
} from "../src/metrics.mjs";

function day(date, pieces, dollars, extra = {}) {
  return {
    date,
    orders: extra.orders ?? (pieces ? 1 : 0),
    dollars,
    credits: extra.credits ?? 0,
    pieces,
    delivered: extra.delivered ?? 0,
    pending: extra.pending ?? 0,
    failed: extra.failed ?? 0,
  };
}

function serviceDates() {
  const dates = ["2026-07-30"];
  for (let t = Date.parse("2026-08-02T00:00:00Z"); t <= Date.parse("2026-12-09T00:00:00Z"); t += 86400000) {
    const iso = new Date(t).toISOString().slice(0, 10);
    if (iso === "2026-11-08" || iso === "2026-11-16") continue;
    dates.push(iso);
  }
  return dates;
}

test("service window drops a thin leading month and stops before today", () => {
  const window = serviceWindow(serviceDates(), "2026-12-11");
  assert.equal(window.from, "2026-08-02");
  assert.equal(window.through, "2026-12-09");
  assert.equal(window.dates.includes("2026-07-30"), false);
  assert.equal(window.dates.includes("2026-11-08"), false);
  assert.equal(window.dates.includes("2026-12-11"), false);
});

test("a gap longer than three days starts a new island", () => {
  const window = serviceWindow(["2026-08-01", "2026-08-10", "2026-08-12"], "2026-09-01");
  assert.equal(window.from, "2026-08-10");
  assert.equal(window.through, "2026-08-12");
});

test("missing dates are not treated as zero", () => {
  const model = createModel({
    today: "2026-12-11",
    customers: [customer({ id: 1, pieces: 30, dollars: 12, orders: 2, months: [{ m: "2026-10", orders: 2, dollars: 12, pieces: 30 }] })],
    days: [
      day("2026-10-05", 10, 4),
      day("2026-10-12", 20, 8),
    ],
    products: [{ name: "Conchas", pieces: 30, dollars: 12, stores: 1 }],
  });
  const rows = datesInRange(model.days, "2026-10-01", "2026-10-31");
  const total = sumDays(rows);
  assert.equal(total.dates, 2);
  assert.equal(total.pieces, 30);
  assert.equal(measurePeriod(model, "october").missingDates, 29);
});

test("recent period ends on the last completed date and excludes the horizon", () => {
  const model = denseModel();
  const recent = measurePeriod(model, "recent");
  assert.equal(recent.to, "2026-12-09");
  assert.equal(recent.from, addDays("2026-12-09", -27));
  const ahead = measurePeriod(model, "ahead");
  assert.equal(ahead.from, "2026-12-11");
  assert.ok(recent.to < ahead.from);
  assert.equal(ahead.pieces, model.standing.pieces[weekdayIndex("2026-12-11")] + model.standing.pieces[weekdayIndex("2026-12-12")]);
});

test("horizon dated pieces are compared with active standing, not inactive templates", () => {
  const model = denseModel();
  const horizon = horizonCheck(model);
  assert.equal(horizon.matchesStanding, true);
  assert.equal(model.standing.week, 50);
  assert.ok(model.segments.get(3).includes("stale_standing"));
});

test("weekday index follows Monday-first standing arrays", () => {
  assert.equal(weekdayIndex("2026-12-11"), 4);
  assert.equal(weekdayIndex("2026-12-13"), 6);
  assert.equal(weekdayIndex("2026-12-14"), 0);
});

test("declining, credit, quiet, and dated-only tags follow explicit thresholds", () => {
  const model = denseModel();
  assert.ok(model.segments.get(1).includes("declining"));
  assert.ok(model.segments.get(1).includes("high_credit"));
  assert.ok(model.segments.get(2).includes("growing"));
  assert.ok(model.segments.get(4).includes("dated_only"));
  assert.equal(model.segments.get(2).includes("declining"), false);
  const stale = findings(model).find((f) => f.id === "stale_3");
  assert.equal(stale.category, "ops");
  assert.equal(stale.evidence.standing, 200);
});

test("peer suggestions stay inside leading lists and require a zone sample", () => {
  const model = denseModel();
  const suggestions = peerSuggestions(model, 1);
  assert.equal(suggestions.status, "ok");
  assert.ok(suggestions.suggestions.some((s) => s.name === "Budín"));
  assert.equal(suggestions.suggestions.some((s) => s.name === "Conchas"), false);
  const unzoned = peerSuggestions(model, 3);
  assert.equal(unzoned.status, "no_zone");
});

test("a listed unit far from the product median is flagged", () => {
  const model = denseModel();
  const north = priceFlags(model).find((f) => f.customerId === 1 && f.product === "Conchas");
  assert.ok(north);
  assert.ok(north.unit < north.median);
});

test("leading pairs count co-occurrence, not proven non-buyers", () => {
  const model = denseModel();
  const pairs = leadingPairs(model, 2);
  assert.ok(pairs.some((p) => p.a === "Budín" && p.b === "Conchas"));
});

test("balance simulation conserves pieces and ignores geography", () => {
  const result = balanceStops([
    { customerId: 1, pieces: 30 },
    { customerId: 2, pieces: 10 },
    { customerId: 3, pieces: 20 },
  ], 2, ["Ada", "Bea"]);
  assert.equal(result.pieces, 60);
  assert.equal(result.stops, 3);
  assert.ok(result.maxPieces < 60);
  const parked = parkDriver([
    { driver: "Ada", stops: [{ pieces: 30 }, { pieces: 10 }], pieces: 40 },
    { driver: "Bea", stops: [{ pieces: 5 }], pieces: 5 },
  ], "Ada");
  assert.equal(parked.movedPieces, 40);
  assert.equal(parked.bins[0].pieces, 45);
});

test("workload rises with pieces and windows when the stop count stays put", () => {
  assert.ok(workloadScore(10, 800, 4) > workloadScore(10, 100, 0));
});

test("scenarios do not rewrite the measured period", () => {
  const model = denseModel();
  const before = measurePeriod(model, "october").dollars;
  const price = scenarioImpact(model, { type: "price", percent: 10, period: "october" });
  assert.equal(price.deltaDollars, Math.round(before * 0.1 * 100) / 100);
  assert.equal(price.deltaPieces, 0);
  assert.equal(measurePeriod(model, "october").dollars, before);
  const lost = scenarioImpact(model, { type: "lose_customer", customerId: 1 });
  assert.equal(lost.weeklyPieces, 30);
  assert.equal(lost.customer, "North Store");
  const cost = scenarioImpact(model, { type: "piece_cost", cost: 0.5, period: "october" });
  assert.equal(cost.orderedDollars, before);
  assert.ok(cost.noteKey);
});

test("unknown scenario throws", () => {
  assert.throws(() => scenarioImpact(denseModel(), { type: "magic" }), /Unknown scenario/);
});

test("reconciliation keeps the dollar gap visible", () => {
  const report = reconcile(denseModel());
  assert.equal(report.checks.every((c) => c.ok), true);
  assert.equal(report.productDollarGap, 0);
  assert.equal(report.storeCreditPieces, 10);
  assert.ok(report.stopGap > 0);
  assert.ok(report.listedGap > 0);
});

test("forecast shows standing, a weekday typical, and pieces already on the books", () => {
  const model = denseModel();
  const days = forecastWeek(model);
  assert.equal(days[0].date, "2026-12-11");
  assert.equal(days[0].onBooks, days[0].standing);
  assert.ok(days[0].sampleDates > 1);
});

test("backtest scores both models on service-window dates only", () => {
  const result = backtest(denseModel());
  assert.ok(result.dates > 20);
  assert.ok(result.standingMae != null);
  assert.ok(result.averageMae != null);
  assert.equal(result.byDay.length, 7);
});

test("zip parser uses the last ZIP in the address", () => {
  assert.equal(zipOf("1 Market St, San Francisco, CA 94110"), "94110");
  assert.equal(zipOf("94103 then 94110"), "94110");
  assert.equal(zipOf("no zip here"), "");
});

test("briefing store count comes from the active standing profile", () => {
  const model = denseModel();
  const facts = briefingFacts(model);
  assert.equal(facts.activeStores, 6);
  assert.equal(facts.serviceFrom, "2026-08-02");
  assert.equal(facts.serviceThrough, "2026-12-09");
  assert.equal(facts.horizon.matchesStanding, true);
});

function customer(overrides) {
  return {
    id: 1,
    name: "Store",
    active: true,
    phone: "",
    address: "",
    zone: "Mission",
    by: "",
    after: "",
    inactive_reason: "",
    terms: "invoice",
    standing: [0, 0, 0, 0, 0, 0, 0],
    route_driver: ["", "", "", "", "", "", ""],
    usual: "",
    orders: 0,
    delivered: 0,
    pending: 0,
    failed: 0,
    dollars: 0,
    pieces: 0,
    credits: 0,
    first: "2026-08-02",
    last: "2026-11-20",
    months: [],
    products: [],
    ...overrides,
  };
}

function denseModel() {
  const dates = serviceDates().filter((d) => d >= "2026-08-02");
  const days = dates.map((date) => {
    const dow = weekdayIndex(date);
    const pieces = dow === 0 ? 20 : dow === 5 ? 10 : 0;
    return day(date, pieces, pieces * 0.5, { credits: dow === 0 ? 1 : 0, orders: 0, pending: 0 });
  });
  days.push(day("2026-07-30", 0, 0));
  days.push(day("2026-12-11", 0, 0, { pending: 1, orders: 1 }));
  days.push(day("2026-12-12", 10, 5, { pending: 1, orders: 1 }));
  const company = sumDays(days);
  const products = [
    { name: "Conchas", pieces: 0, dollars: 0, stores: 4 },
    { name: "Elotes", pieces: 10, dollars: 10, stores: 2 },
    { name: "Budín", pieces: 10, dollars: 10, stores: 3 },
    { name: "Store credit", pieces: 10, dollars: -5, stores: 1 },
  ];
  const customers = [
    customer({
      id: 1,
      name: "North Store",
      address: "1 Market St, San Francisco, CA 94110",
      by: "09:00",
      standing: [10, 0, 12, 0, 0, 8, 0],
      route_driver: ["Ada", "", "Ada", "", "", "Ada", ""],
      usual: "Ada",
      pieces: 3000,
      dollars: 1200,
      credits: 200,
      orders: 10,
      months: [
        { m: "2026-10", orders: 4, dollars: 800, pieces: 2000 },
        { m: "2026-11", orders: 4, dollars: 400, pieces: 1000 },
      ],
      products: [
        { name: "Conchas", pieces: 100, dollars: 40 },
        { name: "Elotes", pieces: 80, dollars: 48 },
      ],
      last: "2026-11-20",
    }),
    customer({
      id: 2,
      name: "South Store",
      standing: [10, 0, 0, 0, 0, 2, 0],
      route_driver: ["Ada", "", "", "", "", "Ada", ""],
      usual: "Ada",
      terms: "cod",
      pieces: 920,
      dollars: 520,
      orders: 4,
      months: [
        { m: "2026-10", orders: 2, dollars: 200, pieces: 400 },
        { m: "2026-11", orders: 2, dollars: 320, pieces: 520 },
      ],
      products: [
        { name: "Conchas", pieces: 90, dollars: 60 },
        { name: "Budín", pieces: 80, dollars: 52 },
      ],
    }),
    customer({
      id: 3,
      name: "Closed Market",
      active: false,
      zone: "",
      standing: [200, 0, 0, 0, 0, 0, 0],
      pieces: 10,
      dollars: 5,
      orders: 1,
      months: [{ m: "2026-08", orders: 1, dollars: 5, pieces: 10 }],
      last: "2026-08-08",
    }),
    customer({
      id: 4,
      name: "East Store",
      standing: [0, 0, 0, 0, 0, 0, 0],
      pieces: 10,
      dollars: 6,
      orders: 1,
      first: "2026-10-05",
      last: "2026-10-05",
      months: [{ m: "2026-10", orders: 1, dollars: 6, pieces: 10 }],
      products: [{ name: "Conchas", pieces: 10, dollars: 6 }],
    }),
    customer({
      id: 5,
      name: "West Store",
      standing: [0, 0, 8, 0, 0, 0, 0],
      route_driver: ["", "", "Ada", "", "", "", ""],
      usual: "Ada",
      pieces: 8,
      dollars: 4,
      credits: 1,
      orders: 1,
      months: [
        { m: "2026-10", orders: 1, dollars: 2, pieces: 4 },
        { m: "2026-11", orders: 1, dollars: 2, pieces: 4 },
      ],
      products: [{ name: "Elotes", pieces: 8, dollars: 4 }],
    }),
    customer({
      id: 6,
      name: "Peer A",
      pieces: 8,
      dollars: 4,
      orders: 1,
      months: [{ m: "2026-10", orders: 1, dollars: 4, pieces: 8 }],
      products: [{ name: "Conchas", pieces: 80, dollars: 52 }, { name: "Budín", pieces: 80, dollars: 52 }],
    }),
    customer({
      id: 7,
      name: "Peer B",
      pieces: 8,
      dollars: 4,
      orders: 1,
      months: [{ m: "2026-10", orders: 1, dollars: 4, pieces: 8 }],
      products: [{ name: "Conchas", pieces: 80, dollars: 52 }, { name: "Budín", pieces: 80, dollars: 52 }],
    }),
  ];
  const pieceTarget = sumBy(customers, "pieces");
  const dollarTarget = sumBy(customers, "dollars");
  const orderTarget = sumBy(customers, "orders");
  const creditTarget = sumBy(customers, "credits");
  const monthPieces = customers.reduce((n, c) => n + c.months.reduce((m, row) => m + row.pieces, 0), 0);
  const monthDollars = customers.reduce((n, c) => n + c.months.reduce((m, row) => m + row.dollars, 0), 0);
  assert.equal(pieceTarget, monthPieces);
  assert.equal(dollarTarget, monthDollars);
  days.push(day("2026-08-02", pieceTarget - company.pieces, dollarTarget - company.dollars, {
    orders: orderTarget - company.orders,
    credits: creditTarget - company.credits,
  }));
  const otherPieces = products.slice(1).reduce((n, p) => n + p.pieces, 0);
  const otherDollars = products.slice(1).reduce((n, p) => n + p.dollars, 0);
  products[0].pieces = pieceTarget - otherPieces;
  products[0].dollars = dollarTarget - otherDollars;
  return createModel({
    source: "Fixture",
    read_on: "2026-12-11",
    today: "2026-12-11",
    from: "2026-07-30",
    through: "2026-12-12",
    zones: [{ id: 1, name: "Mission" }],
    drivers: [{
      id: 1, name: "Ada", archived: false,
      standing: [2, 0, 1, 0, 0, 1, 0],
      standing_pieces: [20, 0, 20, 0, 0, 10, 0],
      customers: 4, delivered: 3, pending: 40, failed: 0, cancelled: 0, last: "2026-12-09", months: [],
    }],
    customers,
    routes: [{
      day: 1,
      name: "Mon",
      stops: [
        { driver_id: 1, driver: "Ada", customer_id: 1, customer: "North Store", zone: "Mission", order: 1, pieces: 10, by: "09:00", active: true },
        { driver_id: 1, driver: "Ada", customer_id: 2, customer: "South Store", zone: "Mission", order: 2, pieces: 10, by: "", active: true },
      ],
    }],
    days,
    stops: [{ date: "2026-10-05", customer_id: 1, driver_id: 1, status: "pending", order: 1, pieces: 8, dollars: 4, time: "" }],
    products,
  });
}

function sumBy(rows, key) {
  return rows.reduce((n, row) => n + Number(row[key] || 0), 0);
}
