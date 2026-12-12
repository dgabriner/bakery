/**
 * Sour Flour Book — metric definitions.
 *
 * Every number the Book shows comes from here. Pages do not reimplement totals.
 * Inputs are a staging snapshot, not Live, and not a complete ledger.
 *
 * Ordered units and ordered dollars are dated-order totals. They are not
 * delivered quantity, invoiced amount, cash collected, or profit.
 * A pending stop means this copy has no delivery confirmation. It does not
 * mean the stop was missed.
 * Missing dates are absent. They are never filled with zero.
 */

export const WEEKDAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

/** Bakery standing routes use Sunday = 7. Customer standing arrays are Mon=0 … Sun=6. */
export const ROUTE_DAY_TO_INDEX = { 1: 0, 2: 1, 3: 2, 4: 3, 5: 4, 6: 5, 7: 6 };

/**
 * Name groups for reading demand. Not doughs, recipes, or the catalog's
 * product_lines table — that table is not in this snapshot.
 */
export const PRODUCT_FAMILIES = [
  {
    id: "pan_dulce",
    names: [
      "Conchas", "Quequitos", "Cuerno Azucar", "Elotes", "Budín", "Cortadillos", "Colchón",
      "Chocolate Chip", "Polvoron Rosada", "Polvoron Amarilla", "Grajea", "Puerco", "Nuez",
      "Taco", "Guayaba", "Liso", "Cocol", "Tostado", "Nopal", "Chamuco", "Pinguino", "Mariana",
      "Yo-yo", "Pastel", "Quesadilla", "Gusano", "Tortuga", "Roles de Canela",
    ],
  },
  {
    id: "pan_salado",
    names: ["Barra (Rebanada)", "Barras", "Barra de Mantequia", "Dinner Roll"],
  },
  {
    id: "sourflour",
    names: [
      "Sourdough Loaf", "Everything Bagel", "Plain Bagel", "Sesame Seed Bagel", "Poppy Seed Bagel",
      "Salt Bagel", "Baguette", "Sourdough Baguette", "Pretzel Roll", "Pretzel", "Sourdough Roll",
      "Sliced Mondo", "Mondo Loaf", "Pretzel Baguette", "Pan de Mie", "Pan de Mie Mini",
      "Pan de Mie Medium", "Whole Wheat", "Classic White Loaf",
    ],
  },
];

export const STORE_CREDIT_NAME = "Store credit";

/** Public ZIP centroids for the handful of codes that appear on addresses. Not a geocode of the street. */
export const ZIP_PLACES = {
  94102: { city: "San Francisco", area: "Tenderloin / Civic Center" },
  94103: { city: "San Francisco", area: "South of Market" },
  94109: { city: "San Francisco", area: "Polk / Nob Hill" },
  94110: { city: "San Francisco", area: "Mission" },
  94114: { city: "San Francisco", area: "Castro" },
  94117: { city: "San Francisco", area: "Haight" },
  94131: { city: "San Francisco", area: "Glen Park" },
  94134: { city: "San Francisco", area: "Visitacion Valley" },
  94590: { city: "Vallejo", area: "Vallejo" },
  94806: { city: "San Pablo", area: "San Pablo" },
  94402: { city: "San Mateo", area: "San Mateo" },
  94080: { city: "South San Francisco", area: "South San Francisco" },
  94503: { city: "American Canyon", area: "American Canyon" },
};

const FAMILY_BY_PRODUCT = new Map();
for (const family of PRODUCT_FAMILIES) {
  for (const name of family.names) FAMILY_BY_PRODUCT.set(name, family.id);
}

export function daysBetween(earlier, later) {
  const a = Date.parse(`${earlier}T00:00:00Z`);
  const b = Date.parse(`${later}T00:00:00Z`);
  return Math.round((b - a) / 86400000);
}

export function addDays(iso, days) {
  const t = Date.parse(`${iso}T00:00:00Z`) + days * 86400000;
  return new Date(t).toISOString().slice(0, 10);
}

export function weekdayIndex(iso) {
  const day = new Date(`${iso}T00:00:00Z`).getUTCDay();
  return day === 0 ? 6 : day - 1;
}

export function sumBy(rows, key) {
  let n = 0;
  for (const row of rows) n += Number(row[key] || 0);
  return n;
}

export function roundMoney(n) {
  return Math.round((Number(n) || 0) * 100) / 100;
}

export function familyOf(productName) {
  if (productName === STORE_CREDIT_NAME) return "store_credit";
  return FAMILY_BY_PRODUCT.get(productName) || "other";
}

/**
 * Latest run of recorded dates strictly before `today`, keeping internal gaps of
 * at most 3 days. A leading calendar month with fewer than 8 recorded dates is
 * dropped so one stray imported day does not become "history."
 */
export function serviceWindow(dates, today) {
  const past = [...new Set(dates)].filter((d) => d < today).sort();
  if (past.length === 0) return null;
  let start = 0;
  for (let i = past.length - 1; i > 0; i -= 1) {
    if (daysBetween(past[i - 1], past[i]) > 3) {
      start = i;
      break;
    }
  }
  const island = past.slice(start);
  const monthCounts = new Map();
  for (const d of island) {
    const m = d.slice(0, 7);
    monthCounts.set(m, (monthCounts.get(m) || 0) + 1);
  }
  let from = island[0];
  for (const d of island) {
    if ((monthCounts.get(d.slice(0, 7)) || 0) >= 8) {
      from = d;
      break;
    }
  }
  const kept = island.filter((d) => d >= from);
  return {
    from,
    through: kept[kept.length - 1],
    dates: kept,
  };
}

export function createModel(raw) {
  if (!raw || !Array.isArray(raw.customers) || !Array.isArray(raw.days)) {
    throw new Error("Book snapshot is missing customers or days.");
  }
  const today = raw.today;
  const customers = raw.customers.map((c) => normalizeCustomer(c));
  const days = raw.days.map((d) => ({
    date: d.date,
    orders: Number(d.orders || 0),
    dollars: Number(d.dollars || 0),
    credits: Number(d.credits || 0),
    pieces: Number(d.pieces || 0),
    delivered: Number(d.delivered || 0),
    pending: Number(d.pending || 0),
    failed: Number(d.failed || 0),
  })).sort((a, b) => (a.date < b.date ? -1 : 1));
  const products = (raw.products || []).map((p) => ({
    name: p.name,
    pieces: Number(p.pieces || 0),
    dollars: Number(p.dollars || 0),
    stores: Number(p.stores || 0),
    family: familyOf(p.name),
    unit: p.pieces ? p.dollars / p.pieces : null,
  }));
  const stops = (raw.stops || []).map((s) => ({
    date: s.date,
    customerId: s.customer_id,
    driverId: s.driver_id,
    status: s.status,
    order: Number(s.order || 0),
    pieces: Number(s.pieces || 0),
    dollars: Number(s.dollars || 0),
    time: s.time || "",
  }));
  const drivers = (raw.drivers || []).map((d) => ({
    id: d.id,
    name: d.name,
    archived: Boolean(d.archived),
    standing: d.standing || [0, 0, 0, 0, 0, 0, 0],
    standingPieces: d.standing_pieces || [0, 0, 0, 0, 0, 0, 0],
    customers: Number(d.customers || 0),
    delivered: Number(d.delivered || 0),
    pending: Number(d.pending || 0),
    failed: Number(d.failed || 0),
    cancelled: Number(d.cancelled || 0),
    last: d.last || "",
    months: d.months || [],
  }));
  const routes = (raw.routes || []).map((r) => ({
    day: r.day,
    name: r.name,
    index: ROUTE_DAY_TO_INDEX[r.day],
    stops: (r.stops || []).map((s) => ({
      driverId: s.driver_id,
      driver: s.driver,
      customerId: s.customer_id,
      customer: s.customer,
      zone: s.zone || "",
      order: Number(s.order || 0),
      pieces: Number(s.pieces || 0),
      by: s.by || "",
      active: Boolean(s.active),
    })),
  }));
  const window = serviceWindow(days.map((d) => d.date), today);
  const byId = new Map(customers.map((c) => [c.id, c]));
  const stopsByCustomer = new Map();
  const stopsByDate = new Map();
  for (const stop of stops) {
    const list = stopsByCustomer.get(stop.customerId) || [];
    list.push(stop);
    stopsByCustomer.set(stop.customerId, list);
    const dates = stopsByDate.get(stop.date) || [];
    dates.push(stop);
    stopsByDate.set(stop.date, dates);
  }
  const model = {
    source: raw.source || "Unknown source",
    readOn: raw.read_on || today,
    today,
    from: raw.from || days[0]?.date || "",
    through: raw.through || days[days.length - 1]?.date || "",
    zones: raw.zones || [],
    customers,
    days,
    products,
    stops,
    drivers,
    routes,
    byId,
    stopsByCustomer,
    stopsByDate,
    service: window,
    completedThrough: window ? window.through : "",
    horizon: days.filter((d) => d.date >= today),
  };
  model.standing = standingProfile(model);
  model.segments = assignSegments(model);
  return model;
}

function normalizeCustomer(c) {
  const standing = (c.standing || [0, 0, 0, 0, 0, 0, 0]).map((n) => Number(n || 0));
  const products = (c.products || []).map((p) => ({
    name: p.name,
    pieces: Number(p.pieces || 0),
    dollars: Number(p.dollars || 0),
  }));
  const pieces = Number(c.pieces || 0);
  const credits = Number(c.credits || 0);
  return {
    id: c.id,
    name: c.name,
    active: Boolean(c.active),
    phone: c.phone || "",
    address: c.address || "",
    zone: c.zone || "",
    by: c.by || "",
    after: c.after || "",
    inactiveReason: c.inactive_reason || "",
    terms: c.terms || "",
    standing,
    standingWeek: standing.reduce((n, x) => n + x, 0),
    routeDriver: c.route_driver || ["", "", "", "", "", "", ""],
    usual: c.usual || "",
    orders: Number(c.orders || 0),
    deliveredStops: Number(c.delivered || 0),
    pendingStops: Number(c.pending || 0),
    failedStops: Number(c.failed || 0),
    dollars: Number(c.dollars || 0),
    pieces,
    credits,
    creditPieces: c.credit_pieces == null ? null : Number(c.credit_pieces),
    deliveredPieces: c.delivered_pieces == null ? null : Number(c.delivered_pieces),
    first: c.first || "",
    last: c.last || "",
    months: (c.months || []).map((m) => ({
      m: m.m,
      orders: Number(m.orders || 0),
      dollars: Number(m.dollars || 0),
      pieces: Number(m.pieces || 0),
    })),
    products,
    zip: zipOf(c.address || ""),
    avgUnit: pieces ? Number(c.dollars || 0) / pieces : null,
    creditRate: pieces ? credits / pieces : null,
  };
}

export function zipOf(address) {
  const found = String(address).match(/\b(9\d{4})\b/g);
  return found ? found[found.length - 1] : "";
}

export function monthValue(customer, ym, key) {
  const row = customer.months.find((m) => m.m === ym);
  return row ? row[key] : 0;
}

export function datesInRange(days, from, to) {
  return days.filter((d) => d.date >= from && d.date <= to);
}

export function sumDays(days) {
  return {
    dates: days.length,
    orders: sumBy(days, "orders"),
    pieces: sumBy(days, "pieces"),
    dollars: roundMoney(sumBy(days, "dollars")),
    credits: sumBy(days, "credits"),
    delivered: sumBy(days, "delivered"),
    pending: sumBy(days, "pending"),
    failed: sumBy(days, "failed"),
    from: days[0]?.date || "",
    through: days[days.length - 1]?.date || "",
  };
}

export function periodByKey(model, key, custom = {}) {
  const end = model.completedThrough;
  if (!end) return { key, from: "", to: "", labelKey: "period.empty" };
  if (key === "recent") {
    return { key, from: addDays(end, -27), to: end, labelKey: "period.recent" };
  }
  if (key === "prior") {
    const recentFrom = addDays(end, -27);
    return { key, from: addDays(recentFrom, -28), to: addDays(recentFrom, -1), labelKey: "period.prior" };
  }
  if (key === "october") return { key, from: "2026-10-01", to: "2026-10-31", labelKey: "period.october" };
  if (key === "november") return { key, from: "2026-11-01", to: "2026-11-30", labelKey: "period.november" };
  if (key === "service") {
    return { key, from: model.service.from, to: model.service.through, labelKey: "period.service" };
  }
  if (key === "ahead") {
    const horizon = model.horizon;
    return {
      key,
      from: horizon[0]?.date || model.today,
      to: horizon[horizon.length - 1]?.date || model.today,
      labelKey: "period.ahead",
    };
  }
  if (key === "december") {
    return { key, from: "2026-12-01", to: model.through, labelKey: "period.december" };
  }
  if (key === "all") {
    return { key, from: model.from, to: model.through, labelKey: "period.all" };
  }
  if (key === "today") return { key, from: model.today, to: model.today, labelKey: "period.today" };
  if (key === "tomorrow") {
    const tomorrow = addDays(model.today, 1);
    return { key, from: tomorrow, to: tomorrow, labelKey: "period.tomorrow" };
  }
  if (key === "custom") {
    return {
      key,
      from: custom.from || end,
      to: custom.to || end,
      labelKey: "period.custom",
    };
  }
  return periodByKey(model, "recent");
}

export function measurePeriod(model, key, custom) {
  const range = periodByKey(model, key, custom);
  const rows = datesInRange(model.days, range.from, range.to);
  const calendarDays = range.from && range.to ? daysBetween(range.from, range.to) + 1 : 0;
  return { ...range, ...sumDays(rows), calendarDays, missingDates: Math.max(0, calendarDays - rows.length) };
}

export function previousWindow(measure) {
  if (!measure.from || !measure.to || !measure.calendarDays) return null;
  const to = addDays(measure.from, -1);
  const from = addDays(to, -(measure.calendarDays - 1));
  return { from, to };
}

export function standingProfile(model) {
  const pieces = [0, 0, 0, 0, 0, 0, 0];
  const activeCustomers = [0, 0, 0, 0, 0, 0, 0];
  let week = 0;
  let activeStores = 0;
  for (const c of model.customers) {
    if (!c.active) continue;
    activeStores += 1;
    week += c.standingWeek;
    c.standing.forEach((q, i) => {
      pieces[i] += q;
      if (q > 0) activeCustomers[i] += 1;
    });
  }
  let heaviest = 0;
  pieces.forEach((q, i) => {
    if (q > pieces[heaviest]) heaviest = i;
  });
  return { pieces, activeCustomers, week, activeStores, heaviest, heaviestName: WEEKDAYS[heaviest] };
}

export function weekdayActuals(model) {
  if (!model.service) return [];
  const buckets = WEEKDAYS.map(() => ({ pieces: 0, dates: 0, dollars: 0 }));
  for (const day of model.days) {
    if (day.date < model.service.from || day.date > model.service.through) continue;
    const i = weekdayIndex(day.date);
    buckets[i].pieces += day.pieces;
    buckets[i].dollars += day.dollars;
    buckets[i].dates += 1;
  }
  return buckets.map((b, i) => {
    const standing = model.standing.pieces[i];
    const avg = b.dates ? b.pieces / b.dates : null;
    return {
      day: WEEKDAYS[i],
      index: i,
      dates: b.dates,
      pieces: b.pieces,
      dollars: roundMoney(b.dollars),
      avgPieces: avg,
      standing,
      ratio: avg != null && standing ? avg / standing : null,
    };
  });
}

/**
 * Leave-one-out backtest on the service window.
 * Standing uses today's template, so later template edits are inside the error.
 * The weekday average uses other recorded dates of the same weekday only.
 */
export function backtest(model) {
  if (!model.service) return null;
  const rows = model.days.filter((d) => d.date >= model.service.from && d.date <= model.service.through);
  const byDow = WEEKDAYS.map(() => []);
  for (const day of rows) byDow[weekdayIndex(day.date)].push(day);
  let standingAbs = 0;
  let averageAbs = 0;
  let n = 0;
  const byDay = WEEKDAYS.map((name) => ({ day: name, n: 0, standingAbs: 0, averageAbs: 0 }));
  for (const day of rows) {
    const i = weekdayIndex(day.date);
    const peers = byDow[i].filter((d) => d.date !== day.date);
    if (peers.length === 0) continue;
    const avg = peers.reduce((s, d) => s + d.pieces, 0) / peers.length;
    const standing = model.standing.pieces[i];
    const sErr = Math.abs(day.pieces - standing);
    const aErr = Math.abs(day.pieces - avg);
    standingAbs += sErr;
    averageAbs += aErr;
    n += 1;
    byDay[i].n += 1;
    byDay[i].standingAbs += sErr;
    byDay[i].averageAbs += aErr;
  }
  return {
    dates: n,
    standingMae: n ? standingAbs / n : null,
    averageMae: n ? averageAbs / n : null,
    better: n ? (averageAbs < standingAbs ? "weekday_average" : "standing") : "none",
    byDay: byDay.map((d) => ({
      ...d,
      standingMae: d.n ? d.standingAbs / d.n : null,
      averageMae: d.n ? d.averageAbs / d.n : null,
    })),
  };
}

export function horizonCheck(model) {
  const rows = model.horizon.map((day) => {
    const standing = model.standing.pieces[weekdayIndex(day.date)];
    return {
      date: day.date,
      day: WEEKDAYS[weekdayIndex(day.date)],
      pieces: day.pieces,
      dollars: roundMoney(day.dollars),
      orders: day.orders,
      standing,
      matchesStanding: day.pieces === standing,
      pending: day.pending,
      delivered: day.delivered,
    };
  });
  return {
    rows,
    matchesStanding: rows.length > 0 && rows.every((r) => r.matchesStanding),
  };
}

export function forecastWeek(model) {
  const actuals = weekdayActuals(model);
  const start = model.today;
  const days = [];
  for (let i = 0; i < 7; i += 1) {
    const date = addDays(start, i);
    const index = weekdayIndex(date);
    const actual = actuals[index];
    const onBooks = model.days.find((d) => d.date === date) || null;
    days.push({
      date,
      day: WEEKDAYS[index],
      standing: model.standing.pieces[index],
      typical: actual?.avgPieces == null ? null : Math.round(actual.avgPieces),
      onBooks: onBooks ? onBooks.pieces : null,
      ratio: actual?.ratio ?? null,
      sampleDates: actual?.dates ?? 0,
    });
  }
  return days;
}

function activeCustomers(model) {
  return model.customers.filter((c) => c.active);
}

export function concentration(customers, key = "pieces") {
  const rows = customers.slice().sort((a, b) => b[key] - a[key]);
  const total = rows.reduce((n, c) => n + c[key], 0);
  const points = [];
  let run = 0;
  rows.forEach((c, i) => {
    run += c[key];
    const n = i + 1;
    if (n === 1 || n === 5 || n === 10 || n === 20 || n === rows.length) {
      points.push({ n, share: total ? run / total : 0, name: c.name, id: c.id });
    }
  });
  const hhi = total ? rows.reduce((n, c) => n + (c[key] / total) ** 2, 0) : 0;
  return { total, points, hhi, ranked: rows };
}

export function assignSegments(model) {
  const active = activeCustomers(model);
  const pieces = active.map((c) => c.pieces).sort((a, b) => a - b);
  const p80 = pieces.length ? pieces[Math.min(pieces.length - 1, Math.floor(pieces.length * 0.8))] : 0;
  const map = new Map();
  for (const c of model.customers) {
    const tags = [];
    const oct = monthValue(c, "2026-10", "pieces");
    const nov = monthValue(c, "2026-11", "pieces");
    if (!c.active && c.standingWeek >= 100) tags.push("stale_standing");
    if (c.active && c.pieces >= p80) tags.push("strategic");
    if (c.active && c.pieces >= 3000 && c.creditRate != null && c.creditRate >= 0.04) tags.push("high_credit");
    if (c.active && oct >= 400 && nov > oct * 1.25) tags.push("growing");
    if (c.active && oct >= 2000 && nov < oct * 0.75) tags.push("declining");
    if (c.active && c.standingWeek === 0 && c.pieces > 0) tags.push("dated_only");
    if (c.active && (!c.last || c.last < "2026-11-11")) tags.push("quiet");
    if (c.active && c.first >= "2026-10-01") tags.push("recent");
    if (c.active && !c.zone) tags.push("unzoned");
    if (c.active && c.standingWeek > 0 && c.routeDriver.every((d) => !d)) tags.push("unrouted");
    map.set(c.id, tags);
  }
  return map;
}

export function segmentCounts(model) {
  const counts = {};
  for (const tags of model.segments.values()) {
    for (const tag of tags) counts[tag] = (counts[tag] || 0) + 1;
  }
  return counts;
}

export function productCatalog(model) {
  const listed = new Map();
  for (const c of model.customers) {
    for (const p of c.products) {
      if (p.pieces <= 0) continue;
      const row = listed.get(p.name) || [];
      row.push({ customerId: c.id, pieces: p.pieces, dollars: p.dollars, unit: p.dollars / p.pieces });
      listed.set(p.name, row);
    }
  }
  return model.products.map((p) => {
    const buyersListed = listed.get(p.name) || [];
    const units = buyersListed.map((b) => b.unit).sort((a, b) => a - b);
    const median = units.length ? units[Math.floor(units.length / 2)] : null;
    return {
      ...p,
      listedBuyers: buyersListed.length,
      medianListedUnit: median,
      unitMin: units.length ? units[0] : null,
      unitMax: units.length ? units[units.length - 1] : null,
    };
  });
}

export function priceFlags(model) {
  const flags = [];
  for (const product of productCatalog(model)) {
    if (product.family === "store_credit" || product.medianListedUnit == null) continue;
    if (product.listedBuyers < 5) continue;
    for (const c of model.customers) {
      const row = c.products.find((p) => p.name === product.name && p.pieces >= 80);
      if (!row) continue;
      const unit = row.dollars / row.pieces;
      const diff = Math.abs(unit - product.medianListedUnit);
      if (diff >= 0.08 && diff / product.medianListedUnit >= 0.25) {
        flags.push({
          customerId: c.id,
          customer: c.name,
          product: product.name,
          pieces: row.pieces,
          unit,
          median: product.medianListedUnit,
          family: product.family,
        });
      }
    }
  }
  flags.sort((a, b) => Math.abs(b.unit - b.median) - Math.abs(a.unit - a.median));
  return flags;
}

/**
 * Suggestions use the eight leading products stored on each store.
 * Absence from that list is not proof the store never buys the product.
 */
export function peerSuggestions(model, customerId) {
  const customer = model.byId.get(customerId);
  if (!customer || !customer.zone) {
    return { status: "no_zone", suggestions: [] };
  }
  const peers = activeCustomers(model).filter((c) => c.id !== customerId && c.zone === customer.zone && c.products.length > 0);
  if (peers.length < 4) return { status: "too_few_peers", peers: peers.length, suggestions: [] };
  const mine = new Set(customer.products.map((p) => p.name));
  const counts = new Map();
  for (const peer of peers) {
    for (const p of peer.products) {
      if (p.name === STORE_CREDIT_NAME) continue;
      counts.set(p.name, (counts.get(p.name) || 0) + 1);
    }
  }
  const suggestions = [];
  for (const [name, n] of counts) {
    if (mine.has(name)) continue;
    const share = n / peers.length;
    if (share < 0.45) continue;
    const catalog = model.products.find((p) => p.name === name);
    suggestions.push({
      name,
      peers: n,
      peerCount: peers.length,
      share,
      catalogStores: catalog ? catalog.stores : null,
      family: familyOf(name),
    });
  }
  suggestions.sort((a, b) => b.share - a.share || b.peers - a.peers);
  return { status: "ok", peers: peers.length, suggestions: suggestions.slice(0, 5) };
}

export function zipRollup(model) {
  const counts = new Map();
  let active = 0;
  let withZip = 0;
  for (const c of model.customers) {
    if (!c.active) continue;
    active += 1;
    if (!c.zip) continue;
    withZip += 1;
    const place = ZIP_PLACES[c.zip] || { city: "Unlisted ZIP", area: c.zip };
    const row = counts.get(c.zip) || { zip: c.zip, city: place.city, area: place.area, stores: 0 };
    row.stores += 1;
    counts.set(c.zip, row);
  }
  return {
    active,
    withZip,
    missing: active - withZip,
    rows: [...counts.values()].sort((a, b) => b.stores - a.stores || a.zip.localeCompare(b.zip)),
  };
}

export function routePlan(model, routeDayNumber) {
  const route = model.routes.find((r) => r.day === routeDayNumber);
  if (!route) return null;
  const groups = new Map();
  for (const stop of route.stops) {
    const g = groups.get(stop.driver) || { driver: stop.driver, stops: [], pieces: 0, windows: 0, inactive: 0 };
    g.stops.push(stop);
    g.pieces += stop.pieces;
    if (stop.by) g.windows += 1;
    if (!stop.active) g.inactive += 1;
    groups.set(stop.driver, g);
  }
  const index = route.index;
  const unrouted = [];
  if (index != null) {
    for (const c of model.customers) {
      const qty = c.standing[index] || 0;
      const driver = c.routeDriver[index] || "";
      if (qty > 0 && !driver) unrouted.push({ id: c.id, name: c.name, pieces: qty, active: c.active, zone: c.zone });
    }
  }
  const lanes = [...groups.values()].sort((a, b) => b.pieces - a.pieces);
  return {
    ...route,
    lanes: lanes.map((lane) => ({ ...lane, workload: workloadScore(lane.stops.length, lane.pieces, lane.windows) })),
    unrouted,
    unroutedPieces: unrouted.reduce((n, c) => n + c.pieces, 0),
  };
}

/**
 * Ranking score only. One stop counts as 1, each 80 pieces count as 1,
 * and each deliver-by window adds half a stop of constraint.
 * This is not minutes, miles, or a claim that one driver is slower.
 */
export function workloadScore(stops, pieces, windows) {
  return stops + pieces / 80 + windows * 0.5;
}

export function balanceStops(stops, binCount, names) {
  const bins = Array.from({ length: binCount }, (_, i) => ({
    name: names[i] || `Driver ${i + 1}`,
    stops: 0,
    pieces: 0,
  }));
  const ordered = stops.slice().sort((a, b) => b.pieces - a.pieces || String(a.customerId).localeCompare(String(b.customerId)));
  for (const stop of ordered) {
    let target = bins[0];
    for (const bin of bins) {
      if (bin.pieces < target.pieces || (bin.pieces === target.pieces && bin.stops < target.stops)) target = bin;
    }
    target.stops += 1;
    target.pieces += stop.pieces;
  }
  return {
    bins,
    pieces: bins.reduce((n, b) => n + b.pieces, 0),
    stops: bins.reduce((n, b) => n + b.stops, 0),
    maxPieces: Math.max(...bins.map((b) => b.pieces), 0),
    maxStops: Math.max(...bins.map((b) => b.stops), 0),
  };
}

export function parkDriver(lanes, driverName) {
  const kept = lanes.filter((l) => l.driver !== driverName);
  const parked = lanes.find((l) => l.driver === driverName);
  if (!parked || kept.length === 0) return null;
  const bins = kept.map((l) => ({ name: l.driver, stops: l.stops.length, pieces: l.pieces, added: 0 }));
  const moving = parked.stops.slice().sort((a, b) => b.pieces - a.pieces);
  for (const stop of moving) {
    let target = bins[0];
    for (const bin of bins) {
      if (bin.pieces < target.pieces) target = bin;
    }
    target.stops += 1;
    target.pieces += stop.pieces;
    target.added += 1;
  }
  return { parked: driverName, movedStops: parked.stops.length, movedPieces: parked.pieces, bins };
}

export function families(model) {
  const rows = new Map();
  for (const p of model.products) {
    const row = rows.get(p.family) || { id: p.family, pieces: 0, dollars: 0, products: 0 };
    row.pieces += p.pieces;
    row.dollars += p.dollars;
    row.products += 1;
    rows.set(p.family, row);
  }
  return [...rows.values()].map((r) => ({ ...r, dollars: roundMoney(r.dollars) })).sort((a, b) => b.pieces - a.pieces);
}

export function reconcile(model) {
  const dayPieces = sumBy(model.days, "pieces");
  const dayDollars = roundMoney(sumBy(model.days, "dollars"));
  const dayOrders = sumBy(model.days, "orders");
  const dayCredits = sumBy(model.days, "credits");
  const customerPieces = sumBy(model.customers, "pieces");
  const customerDollars = roundMoney(sumBy(model.customers, "dollars"));
  const customerOrders = sumBy(model.customers, "orders");
  const customerCredits = sumBy(model.customers, "credits");
  const monthPieces = model.customers.reduce((n, c) => n + sumBy(c.months, "pieces"), 0);
  const monthDollars = roundMoney(model.customers.reduce((n, c) => n + sumBy(c.months, "dollars"), 0));
  const productPieces = sumBy(model.products, "pieces");
  const productDollars = roundMoney(sumBy(model.products, "dollars"));
  const stopPieces = sumBy(model.stops, "pieces");
  const listedPieces = model.customers.reduce((n, c) => n + sumBy(c.products, "pieces"), 0);
  const storeCredit = model.products.find((p) => p.name === STORE_CREDIT_NAME);
  const checks = [
    { id: "day_customer_pieces", left: dayPieces, right: customerPieces },
    { id: "day_customer_dollars", left: dayDollars, right: customerDollars },
    { id: "day_customer_orders", left: dayOrders, right: customerOrders },
    { id: "day_customer_credits", left: dayCredits, right: customerCredits },
    { id: "month_customer_pieces", left: monthPieces, right: customerPieces },
    { id: "month_customer_dollars", left: monthDollars, right: customerDollars },
    { id: "product_customer_pieces", left: productPieces, right: customerPieces },
  ];
  return {
    checks: checks.map((c) => ({ ...c, ok: c.left === c.right })),
    dayPieces,
    dayDollars,
    dayOrders,
    dayCredits,
    productPieces,
    productDollars,
    productDollarGap: roundMoney(productDollars - dayDollars),
    stopPieces,
    stopGap: dayPieces - stopPieces,
    listedPieces,
    listedGap: customerPieces - listedPieces,
    storeCreditPieces: storeCredit ? storeCredit.pieces : 0,
    storeCreditDollars: storeCredit ? roundMoney(storeCredit.dollars) : 0,
    breadPieces: productPieces - (storeCredit ? storeCredit.pieces : 0),
  };
}

export function scenarioImpact(model, spec) {
  const period = measurePeriod(model, spec.period || "service", spec.custom);
  if (spec.type === "price") {
    const delta = roundMoney(period.dollars * (Number(spec.percent || 0) / 100));
    return {
      type: spec.type,
      period,
      deltaDollars: delta,
      deltaPieces: 0,
      noteKey: "scenario.price_note",
    };
  }
  if (spec.type === "lose_customer") {
    const customer = model.byId.get(Number(spec.customerId));
    if (!customer) return { type: spec.type, error: "missing_customer" };
    const weeklyPieces = customer.standingWeek;
    const unit = customer.avgUnit || 0;
    return {
      type: spec.type,
      customerId: customer.id,
      customer: customer.name,
      weeklyPieces,
      weeklyDollars: roundMoney(weeklyPieces * unit),
      noteKey: "scenario.lose_note",
    };
  }
  if (spec.type === "add_stores") {
    const count = Math.max(0, Number(spec.count || 0));
    const piecesEach = Math.max(0, Number(spec.piecesEach || 0));
    const unit = Number(spec.unit || 0);
    return {
      type: spec.type,
      count,
      weeklyPieces: count * piecesEach,
      weeklyDollars: roundMoney(count * piecesEach * unit),
      noteKey: "scenario.add_note",
    };
  }
  if (spec.type === "piece_cost") {
    const cost = Number(spec.cost || 0);
    return {
      type: spec.type,
      period,
      assumedCost: roundMoney(period.pieces * cost),
      orderedDollars: period.dollars,
      contribution: roundMoney(period.dollars - period.pieces * cost),
      noteKey: "scenario.cost_note",
    };
  }
  if (spec.type === "credit_change") {
    const percent = Number(spec.percent || 0);
    return {
      type: spec.type,
      period,
      creditPieces: period.credits,
      deltaCredits: Math.round(period.credits * (percent / 100)),
      noteKey: "scenario.credit_note",
    };
  }
  throw new Error(`Unknown scenario ${spec.type}`);
}

export function findings(model) {
  const out = [];
  const recon = reconcile(model);
  const horizon = horizonCheck(model);
  const actuals = weekdayActuals(model);
  const active = activeCustomers(model);
  const conc = concentration(active, "pieces");
  const top10 = conc.points.find((p) => p.n === 10);

  if (!recon.checks.every((c) => c.ok)) {
    out.push(finding("reconcile_break", "data", 5, { gap: "break" }));
  }
  out.push(finding("product_dollar_gap", "data", 3, {
    gap: Math.abs(recon.productDollarGap),
    productDollars: recon.productDollars,
    orderDollars: recon.dayDollars,
  }));
  out.push(finding("history_window", "data", 4, {
    from: model.service?.from,
    through: model.service?.through,
    dates: model.service?.dates.length,
  }));
  out.push(finding("top8_partial", "data", 2, { listedGap: recon.listedGap }));
  if (recon.stopGap > 0) {
    out.push(finding("stops_subset", "data", 3, { stopPieces: recon.stopPieces, orderPieces: recon.dayPieces }));
  }
  if (horizon.matchesStanding) {
    out.push(finding("horizon_is_standing", "info", 3, { days: horizon.rows.length }));
  }
  const dec = model.days.filter((d) => d.date >= "2026-12-01" && d.date < model.today);
  const decPending = sumBy(dec, "pending");
  const decDelivered = sumBy(dec, "delivered");
  if (dec.length && decDelivered === 0 && decPending > 0) {
    out.push(finding("december_unconfirmed", "info", 4, { days: dec.length, pending: decPending }));
  }
  for (const driver of model.drivers) {
    if (driver.archived) continue;
    const marked = driver.delivered + driver.pending;
    if (marked >= 50 && driver.delivered / marked < 0.1) {
      out.push(finding(`driver_unconfirmed_${driver.id}`, "info", 3, {
        driverId: driver.id,
        name: driver.name,
        delivered: driver.delivered,
        pending: driver.pending,
      }));
    }
  }
  for (const c of model.customers) {
    if ((model.segments.get(c.id) || []).includes("stale_standing")) {
      out.push(finding(`stale_${c.id}`, "ops", 4, {
        customerId: c.id,
        name: c.name,
        standing: c.standingWeek,
        last: c.last,
      }));
    }
  }
  const unzoned = active.filter((c) => !c.zone);
  if (unzoned.length) {
    out.push(finding("unzoned", "ops", 3, { count: unzoned.length, ids: unzoned.map((c) => c.id) }));
  }
  const unrouted = active.filter((c) => c.standingWeek > 0 && c.routeDriver.every((d) => !d));
  if (unrouted.length) {
    out.push(finding("unrouted", "ops", 3, {
      count: unrouted.length,
      pieces: unrouted.reduce((n, c) => n + c.standingWeek, 0),
      ids: unrouted.map((c) => c.id),
    }));
  }
  for (const route of model.routes) {
    const plan = routePlan(model, route.day);
    for (const lane of plan.lanes) {
      if (lane.stops.length >= 18 || lane.pieces >= 4000) {
        out.push(finding(`load_${route.day}_${lane.driver}`, "ops", lane.stops.length >= 22 ? 4 : 3, {
          day: route.name,
          dayNumber: route.day,
          driver: lane.driver,
          stops: lane.stops.length,
          pieces: lane.pieces,
          windows: lane.windows,
          workload: Math.round(lane.workload),
        }));
      }
    }
    if (plan.unroutedPieces >= 200) {
      out.push(finding(`unrouted_day_${route.day}`, "ops", 3, {
        day: route.name,
        dayNumber: route.day,
        pieces: plan.unroutedPieces,
        count: plan.unrouted.length,
      }));
    }
  }
  const credits = active
    .filter((c) => (model.segments.get(c.id) || []).includes("high_credit"))
    .sort((a, b) => b.creditRate - a.creditRate)
    .slice(0, 8);
  if (credits.length) {
    out.push(finding("high_credit", "money", 3, {
      ids: credits.map((c) => c.id),
      rows: credits.map((c) => ({ id: c.id, name: c.name, rate: c.creditRate, credits: c.credits, pieces: c.pieces })),
    }));
  }
  const outliers = priceFlags(model).slice(0, 8);
  if (outliers.length) {
    out.push(finding("price_outliers", "money", 3, { rows: outliers }));
  }
  const zero = model.products.filter((p) => p.pieces > 0 && p.dollars === 0);
  if (zero.length) {
    out.push(finding("zero_price", "money", 2, { names: zero.map((p) => p.name) }));
  }
  const growing = active.filter((c) => (model.segments.get(c.id) || []).includes("growing"))
    .map((c) => ({ id: c.id, name: c.name, oct: monthValue(c, "2026-10", "pieces"), nov: monthValue(c, "2026-11", "pieces"), zone: c.zone }))
    .sort((a, b) => (b.nov - b.oct) - (a.nov - a.oct))
    .slice(0, 8);
  if (growing.length) out.push(finding("growing", "opportunity", 3, { rows: growing }));
  const declining = active.filter((c) => (model.segments.get(c.id) || []).includes("declining"))
    .map((c) => ({ id: c.id, name: c.name, oct: monthValue(c, "2026-10", "pieces"), nov: monthValue(c, "2026-11", "pieces"), zone: c.zone }))
    .sort((a, b) => (b.oct - b.nov) - (a.oct - a.nov))
    .slice(0, 8);
  if (declining.length) out.push(finding("declining", "opportunity", 4, { rows: declining }));
  const quiet = active.filter((c) => (model.segments.get(c.id) || []).includes("quiet") && c.standingWeek > 0);
  if (quiet.length) {
    out.push(finding("quiet_standing", "ops", 3, {
      count: quiet.length,
      ids: quiet.map((c) => c.id),
      pieces: quiet.reduce((n, c) => n + c.standingWeek, 0),
    }));
  }
  const sunday = actuals.find((d) => d.day === "Sun");
  const wednesday = actuals.find((d) => d.day === "Wed");
  if (sunday?.ratio && wednesday?.ratio && (sunday.ratio >= 1.2 || wednesday.ratio >= 1.2)) {
    out.push(finding("weekday_uplift", "info", 3, {
      sunday: sunday.ratio,
      wednesday: wednesday.ratio,
      sundayAvg: Math.round(sunday.avgPieces),
      sundayStanding: sunday.standing,
      wednesdayAvg: Math.round(wednesday.avgPieces),
      wednesdayStanding: wednesday.standing,
    }));
  }
  if (top10) {
    out.push(finding("concentration", "info", 2, { share: top10.share, pieces: conc.total }));
  }
  return out.sort((a, b) => b.severity - a.severity || a.id.localeCompare(b.id));
}

function finding(id, category, severity, evidence) {
  return { id, category, severity, evidence };
}

export function briefingFacts(model) {
  const recent = measurePeriod(model, "recent");
  const priorRange = previousWindow(recent);
  const priorRows = priorRange ? datesInRange(model.days, priorRange.from, priorRange.to) : [];
  const prior = { ...priorRange, ...sumDays(priorRows) };
  const october = measurePeriod(model, "october");
  const november = measurePeriod(model, "november");
  const actuals = weekdayActuals(model);
  const active = activeCustomers(model);
  const conc = concentration(active, "pieces");
  const list = findings(model);
  const counts = {};
  for (const f of list) counts[f.category] = (counts[f.category] || 0) + 1;
  return {
    source: model.source,
    readOn: model.readOn,
    today: model.today,
    through: model.through,
    serviceFrom: model.service?.from || "",
    serviceThrough: model.service?.through || "",
    serviceDates: model.service?.dates.length || 0,
    horizon: horizonCheck(model),
    recent,
    prior,
    october,
    november,
    standing: model.standing,
    weekdays: actuals,
    top10Share: conc.points.find((p) => p.n === 10)?.share || 0,
    activeStores: active.length,
    findingCounts: counts,
    findingTotal: list.length,
    backtest: backtest(model),
  };
}

export function answerVolumeChange(model) {
  const october = measurePeriod(model, "october");
  const november = measurePeriod(model, "november");
  const perOctober = october.dates ? october.pieces / october.dates : null;
  const perNovember = november.dates ? november.pieces / november.dates : null;
  return { october, november, perOctober, perNovember };
}

export function customerMonthSeries(customer) {
  return customer.months.slice().sort((a, b) => (a.m < b.m ? -1 : 1));
}

/**
 * Co-occurrence inside the leading-product lists stored on each store.
 * A missing product is not a counted non-purchase.
 */
export function leadingPairs(model, minimum = 8) {
  const withLists = model.customers.filter((c) => c.products.length > 0);
  const counts = new Map();
  for (const c of withLists) {
    const names = [...new Set(c.products.map((p) => p.name).filter((n) => n !== STORE_CREDIT_NAME))].sort();
    for (let i = 0; i < names.length; i += 1) {
      for (let j = i + 1; j < names.length; j += 1) {
        const key = `${names[i]}|||${names[j]}`;
        counts.set(key, (counts.get(key) || 0) + 1);
      }
    }
  }
  return [...counts.entries()]
    .map(([key, n]) => {
      const [a, b] = key.split("|||");
      return { a, b, stores: n, lists: withLists.length, share: withLists.length ? n / withLists.length : 0 };
    })
    .filter((row) => row.stores >= minimum)
    .sort((a, b) => b.stores - a.stores || a.a.localeCompare(b.a));
}
