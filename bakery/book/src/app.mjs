const state = {
  lang: "en",
  view: "picture",
  period: "recent",
  query: "",
  zone: "",
  driver: "",
  segment: "",
  terms: "",
  activeOnly: true,
  sortKey: "pieces",
  sortDir: -1,
  routeDay: 6,
  picked: "",
  liveDate: "",
  openId: 0,
  openDriver: 0,
  openProduct: "",
  compare: [],
  scenarioPercent: 3,
  loseId: 0,
  cost: "",
  addCount: 5,
  piecesEach: 150,
  unit: 0.69,
  batch: "",
  floor: false,
  dismissed: [],
  showDismissed: false,
  sim: "balance",
};

let model = null;
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });

function esc(value) {
  return String(value ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[c]));
}
function num(value) {
  return new Intl.NumberFormat("en-US").format(Math.round(Number(value) || 0));
}
function money(value) {
  return new Intl.NumberFormat("en-US", { style: "currency", currency: "USD", maximumFractionDigits: 0 }).format(Math.round(Number(value) || 0));
}
function moneyExact(value) {
  return new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" }).format(Number(value) || 0);
}
function pct(value) {
  if (value == null || Number.isNaN(Number(value))) return "—";
  return `${Math.round(Number(value) * 1000) / 10}%`;
}
function bar(value, max, warn) {
  const width = max > 0 && value ? Math.max(2, Math.round(100 * value / max)) : 0;
  return `<div class="track" aria-hidden="true"><div class="fill${warn ? " warn" : ""}" style="width:${width}%"></div></div>`;
}
function live() {
  return (typeof LIVE !== "undefined" && LIVE) ? LIVE : null;
}
function novemberByName() {
  const map = new Map();
  const rows = live()?.november_confirmed?.customers || [];
  for (const row of rows) map.set(norm(row.name), row);
  return map;
}
function norm(value) {
  return String(value || "").trim().toLowerCase().replace(/\s+/g, " ");
}
function go(hash) {
  location.hash = hash;
}
function readHash() {
  const raw = decodeURIComponent(location.hash.replace(/^#/, "") || "picture");
  const store = raw.match(/^store[/-](\d+)$/);
  const driver = raw.match(/^driver[/-](\d+)$/);
  const product = raw.match(/^product\/(.+)$/);
  const date = raw.match(/^calendar\/(\d{4}-\d{2}-\d{2})$/);
  if (store) { state.view = "store"; state.openId = Number(store[1]); return; }
  if (driver) { state.view = "driver"; state.openDriver = Number(driver[1]); return; }
  if (product) { state.view = "product"; state.openProduct = product[1]; return; }
  if (date) { state.view = "calendar"; state.picked = date[1]; return; }
  const known = ["picture", "watch", "questions", "stores", "products", "ledger", "routes", "calendar", "bake", "forecast", "method"];
  if (known.includes(raw)) state.view = raw;
}
function persist() {
  localStorage.setItem("book-lang", state.lang);
  localStorage.setItem("book-dismissed", JSON.stringify(state.dismissed));
  localStorage.setItem("book-floor", state.floor ? "1" : "0");
}

const NAV = [
  ["understand", [["picture", "nav.picture"], ["watch", "nav.watch"], ["questions", "nav.questions"]]],
  ["commerce", [["stores", "nav.stores"], ["products", "nav.products"], ["ledger", "nav.ledger"]]],
  ["operations", [["routes", "nav.routes"], ["calendar", "nav.calendar"], ["bake", "nav.bake"]]],
  ["future", [["forecast", "nav.forecast"]]],
  ["trust", [["method", "nav.method"]]],
];

function shell() {
  const L = live();
  document.body.classList.toggle("floor", state.floor);
  document.documentElement.lang = state.lang === "es" ? "es" : "en";
  for (const code of ["en", "es"]) {
    const button = document.getElementById(`lang-${code}`);
    if (button) button.setAttribute("aria-pressed", state.lang === code ? "true" : "false");
  }
  document.getElementById("nav").innerHTML = NAV.map(([group, items]) => `
    <div class="nav-group">${esc(t(state.lang, `nav.${group}`))}</div>
    ${items.map(([id, key]) => `<button type="button" class="nav" data-go="${id}" ${state.view === id ? 'aria-current="page"' : ""}>${esc(t(state.lang, key))}</button>`).join("")}
  `).join("");
  document.getElementById("asof").textContent = L
    ? (state.lang === "es"
      ? `En vivo ${L.as_of}, 9:48 p.m. Pacífico. Historia: staging, el mismo día.`
      : `Live ${L.as_of}, 9:48 p.m. Pacific. History: staging, same day.`)
    : (state.lang === "es" ? "Solo la copia de staging." : "Staging copy only.");
}

function draw(focusHeading) {
  shell();
  const root = document.getElementById("view");
  const active = document.activeElement;
  const focusId = active && active.id ? active.id : "";
  const sel = active && active.selectionStart;
  root.innerHTML = render();
  const status = document.getElementById("status");
  if (status) status.textContent = document.getElementById("title")?.textContent || "";
  if (focusHeading) {
    document.getElementById("title")?.focus();
  } else if (focusId) {
    const again = document.getElementById(focusId);
    if (again) {
      again.focus();
      if (sel != null && again.setSelectionRange) again.setSelectionRange(sel, sel);
    }
  }
}

function render() {
  switch (state.view) {
    case "picture": return picture();
    case "stores": return stores();
    case "store": return storePage();
    case "products": return products();
    case "product": return productPage();
    case "ledger": return ledger();
    case "routes": return routes();
    case "driver": return driverPage();
    case "calendar": return calendar();
    case "bake": return bake();
    case "forecast": return forecast();
    case "watch": return watch();
    case "questions": return questions();
    case "method": return method();
    default: return picture();
  }
}

function h(title, lede) {
  return `<h1 id="title" tabindex="-1">${esc(title)}</h1>${lede ? `<p class="lede">${lede}</p>` : ""}`;
}

function picture() {
  const facts = briefingFacts(model);
  const es = state.lang === "es";
  const recent = facts.recent;
  const prior = facts.prior;
  const change = prior.pieces ? (recent.pieces - prior.pieces) / prior.pieces : null;
  const sun = facts.weekdays.find((d) => d.day === "Sun");
  const wed = facts.weekdays.find((d) => d.day === "Wed");
  const bt = facts.backtest;
  const L = live();
  const today = L?.days?.find((d) => d.date === L.as_of);
  const tomorrow = L?.days?.find((d) => d.date === "2026-12-12");
  const nov = L?.november_confirmed;
  const title = es ? "Esta noche, y el libro detrás" : "Tonight, and the book behind it";
  const liveCard = today ? `
    <section class="card">
      <h2>${es ? "En vivo, viernes 11 de diciembre" : "Live, Friday December 11"}</h2>
      <dl class="ledger">
        <div><dt>${es ? "Entregadas" : "Delivered"}</dt><dd>${today.delivered}</dd><dd class="sub">${es ? "paradas confirmadas" : "stops confirmed"}</dd></div>
        <div><dt>${es ? "Abiertas" : "Still open"}</dt><dd>${today.pending}</dd><dd class="sub">${es ? "sin confirmación, no es falla" : "unconfirmed, not a miss"}</dd></div>
        <div><dt>${es ? "Sin repartidor" : "No driver"}</dt><dd>${today.unassigned}</dd><dd class="sub">${es ? "pedidos de hoy" : "today's orders"}</dd></div>
        <div><dt>${es ? "Mañana" : "Tomorrow"}</dt><dd>${tomorrow ? tomorrow.assigned : "—"}</dd><dd class="sub">${es ? "paradas, todas abiertas" : "stops, all still open"}</dd></div>
      </dl>
      <ul class="statements">
        ${(today.blockers || []).filter((b) => b.severity === "critical").map((b) => `<li><button type="button" data-go="watch">${esc(b.title)}${b.count != null ? ` (${b.count})` : ""}</button></li>`).join("")}
      </ul>
      <p class="muted">${es ? "Leído de Bake en vivo a las 9:48 p.m., hora del Pacífico. Nada de esto se escribió de vuelta." : "Read from live Bake at 9:48 p.m. Pacific. Nothing here was written back."}</p>
    </section>` : "";
  const statements = es ? [
    ["ledger", `En la copia de staging, del ${recent.from} al ${recent.to} hay ${num(recent.pieces)} piezas pedidas y ${moneyExact(recent.dollars)} en ${recent.dates} fechas grabadas. La ventana anterior, del mismo largo, tiene ${prior.dates} fechas y ${num(prior.pieces)} piezas (${pct(change)}). Una fecha que no está no es cero.`],
    ["ledger", `Noviembre confirmado en vivo: ${num(nov?.delivered_pieces)} piezas entregadas, ${moneyExact(nov?.line_dollars)} en líneas, sobre ${num(nov?.ordered_pieces)} pedidas en esas facturas. El libro de pedidos de staging en noviembre es ${num(facts.november.pieces)} piezas. No son el mismo número.`],
    ["forecast", `La semana recurrente de clientes activos es ${num(facts.standing.week)} piezas. Sábado es el día más pesado. El pronóstico de la plantilla gana la prueba (${num(bt?.standingMae)} piezas de error medio contra ${num(bt?.averageMae)} del promedio por día). Domingo igual corre ${pct((sun?.ratio || 1) - 1)} arriba de la plantilla.`],
    ["products", `Diez clientes activos son ${pct(facts.top10Share)} de las piezas pedidas en toda la copia. Eso es historia de pedidos, no dinero cobrado.`],
    ["method", `Costo de ingrediente en vivo: ${L?.costs?.with_ingredient_cost ?? 0} de ${L?.costs?.products ?? 0} productos. No hay margen de contribución real que mostrar.`],
  ] : [
    ["ledger", `In the staging copy, ${recent.from} through ${recent.to} holds ${num(recent.pieces)} ordered pieces and ${moneyExact(recent.dollars)} across ${recent.dates} recorded dates. The previous window of the same length has ${prior.dates} dates and ${num(prior.pieces)} pieces (${pct(change)}). A date that is absent is not zero.`],
    ["ledger", `Live confirmed November: ${num(nov?.delivered_pieces)} pieces delivered and ${moneyExact(nov?.line_dollars)} of line value, against ${num(nov?.ordered_pieces)} pieces ordered on those same invoices. The staging order book for November is ${num(facts.november.pieces)} pieces. Those are not the same measure.`],
    ["forecast", `Active stores' standing week is ${num(facts.standing.week)} pieces, heaviest on Saturday. Standing beats a weekday average in the backtest (mean error ${num(bt?.standingMae)} pieces versus ${num(bt?.averageMae)}). Sunday still runs ${pct((sun?.ratio || 1) - 1)} above the template, Wednesday ${pct((wed?.ratio || 1) - 1)}.`],
    ["products", `The ten largest active stores are ${pct(facts.top10Share)} of ordered pieces in the whole copy. That is order history, not cash collected.`],
    ["method", `Live ingredient cost is on file for ${L?.costs?.with_ingredient_cost ?? 0} of ${L?.costs?.products ?? 0} products. There is no real contribution margin to show.`],
  ];
  return `
    ${h(title, es ? "Lo de esta noche sale de Bake en vivo. La historia larga sale de la copia de staging, y se queda etiquetada como pedidos, no como venta." : "Tonight comes from live Bake. The long history comes from the staging copy, and it stays labeled as orders, not sales.")}
    ${liveCard}
    <section class="card">
      <h2>${es ? "Qué cambió en los pedidos" : "What changed in the order book"}</h2>
      <ul class="statements">
        ${statements.map(([dest, text]) => `<li><button type="button" data-go="${dest}">${esc(text)}</button></li>`).join("")}
      </ul>
    </section>
    <div class="split">
      <section class="card">
        <h2>${es ? "Pedidos por día de la semana" : "Orders by weekday"}</h2>
        <p class="muted">${es ? "Promedio de fechas grabadas, 2 ago–9 dic, contra la plantilla recurrente de hoy." : "Average of recorded dates, Aug 2–Dec 9, against today's standing template."}</p>
        ${facts.weekdays.map((d) => `<div class="barline"><span>${d.day}</span>${bar(d.avgPieces || 0, Math.max(...facts.weekdays.map((x) => x.avgPieces || 0)))}<b>${num(d.avgPieces)}</b></div>`).join("")}
      </section>
      <section class="card">
        <h2>${es ? "Octubre contra noviembre" : "October against November"}</h2>
        <p>${es ? "Octubre" : "October"}: ${num(facts.october.pieces)} ${es ? "piezas en" : "pieces on"} ${facts.october.dates} ${es ? "fechas" : "dates"}.</p>
        <p>${es ? "Noviembre" : "November"}: ${num(facts.november.pieces)} ${es ? "piezas en" : "pieces on"} ${facts.november.dates} ${es ? "fechas" : "dates"}.</p>
        <p class="muted">${es ? "El promedio por fecha grabada casi no se mueve. Varios clientes grandes sí bajan más que eso. Míralo en Vigilia, no como una caída de toda la panadería." : "Pieces per recorded date barely move. Several large accounts fall by more than that. See Watch. It is not a bakery-wide collapse."}</p>
        <p><button type="button" class="link" data-go="watch">${es ? "Ver la vigilia" : "Open Watch"}</button></p>
      </section>
    </div>`;
}

function periodSelect() {
  const keys = ["recent", "october", "november", "service", "ahead", "all"];
  return `<label>${state.lang === "es" ? "Periodo" : "Period"} <select id="period" data-bind="period">${keys.map((key) => `<option value="${key}" ${state.period === key ? "selected" : ""}>${esc(t(state.lang, `period.${key}`))}</option>`).join("")}</select></label>`;
}

function ledger() {
  const es = state.lang === "es";
  const period = measurePeriod(model, state.period);
  const nov = live()?.november_confirmed;
  const recon = reconcile(model);
  return `
    ${h(es ? "Libro mayor" : "Ledger", es ? "Tres cifras que no se deben sumar: pedido en staging, entrega confirmada en vivo, y crédito de puerta." : "Three figures that must not be added together: a staging order, a live confirmed delivery, and a door credit.")}
    <div class="tools">${periodSelect()}</div>
    <dl class="ledger">
      <div><dt>${es ? "Piezas pedidas" : "Ordered pieces"}</dt><dd>${num(period.pieces)}</dd><dd class="sub">${period.dates} ${es ? "fechas grabadas" : "recorded dates"}</dd></div>
      <div><dt>${es ? "Dólares del pedido" : "Order dollars"}</dt><dd>${moneyExact(period.dollars)}</dd><dd class="sub">${es ? "no es factura ni cobro" : "not an invoice or a collection"}</dd></div>
      <div><dt>${es ? "Créditos en el día" : "Credits on those days"}</dt><dd>${num(period.credits)}</dd><dd class="sub">${es ? "piezas, no dólares" : "pieces, not dollars"}</dd></div>
      <div><dt>${es ? "Paradas confirmadas" : "Stops marked delivered"}</dt><dd>${num(period.delivered)}</dd><dd class="sub">${num(period.pending)} ${es ? "sin confirmación" : "unconfirmed"}</dd></div>
    </dl>
    <section class="card">
      <h2>${es ? "Noviembre confirmado, en vivo" : "November confirmed, live"}</h2>
      <p>${es ? "Facturas de entregas confirmadas, 2–30 de noviembre, 24 fechas, 291 pedidos, 62 clientes." : "Invoices for confirmed deliveries, November 2–30, 24 dates, 291 orders, 62 stores."}</p>
      <dl class="ledger">
        <div><dt>${es ? "Pedido en esas facturas" : "Ordered on those invoices"}</dt><dd>${num(nov?.ordered_pieces)}</dd></div>
        <div><dt>${es ? "Entregado" : "Delivered"}</dt><dd>${num(nov?.delivered_pieces)}</dd></div>
        <div><dt>${es ? "Valor de línea" : "Line value"}</dt><dd>${moneyExact(nov?.line_dollars)}</dd></div>
        <div><dt>${es ? "Crédito de puerta" : "Door credits"}</dt><dd>${num(nov?.credit_pieces)}</dd><dd class="sub">${es ? "una vez por pedido" : "once per order"}</dd></div>
      </dl>
      <p class="muted">${es ? "El valor de línea es cantidad entregada por el precio ya guardado en la entrega. 48,150 entregadas de 68,397 pedidas en esas mismas facturas. El resto no se entregó y no está todo en el crédito." : "Line value is delivered quantity times the price saved at delivery. 48,150 pieces were delivered out of 68,397 ordered on those same invoices. The rest was not delivered, and door credits do not explain all of it."}</p>
    </section>
    <section class="card">
      <h2>${es ? "Donde el pedido y la entrega se separan" : "Where the order and the delivery part"}</h2>
      ${customerMoneyTable(nov?.largest_gaps || [], es)}
    </section>
    <p class="caveat">${es ? `Los dólares de producto en toda la copia (${moneyExact(recon.productDollars)}) no empatan con los dólares de pedido (${moneyExact(recon.dayDollars)}). La diferencia es ${moneyExact(recon.productDollarGap)}. Se muestra. No se fuerza.` : `Product dollars in the whole copy (${moneyExact(recon.productDollars)}) do not tie to order dollars (${moneyExact(recon.dayDollars)}). The gap is ${moneyExact(recon.productDollarGap)}. It stays visible. It is not forced shut.`}</p>`;
}

function customerMoneyTable(rows, es) {
  return `<div class="table-scroll" tabindex="0"><table>
    <caption>${es ? "Clientes con la mayor cantidad pedida y no entregada en facturas confirmadas de noviembre." : "Stores with the most pieces ordered and not delivered on November's confirmed invoices."}</caption>
    <thead><tr><th scope="col">${es ? "Cliente" : "Store"}</th><th scope="col">${es ? "Pedido" : "Ordered"}</th><th scope="col">${es ? "Entregado" : "Delivered"}</th><th scope="col">${es ? "Tasa" : "Rate"}</th><th scope="col">${es ? "Valor de línea" : "Line value"}</th></tr></thead>
    <tbody>${rows.map((r) => `<tr><td>${esc(r.name)}</td><td>${num(r.ordered)}</td><td>${num(r.delivered)}</td><td>${pct(r.deliver_rate)}</td><td>${moneyExact(r.dollars)}</td></tr>`).join("")}</tbody>
  </table></div>`;
}

function stores() {
  const es = state.lang === "es";
  const rows = storeRows();
  const zones = [...new Set(model.customers.map((c) => c.zone).filter(Boolean))].sort();
  const drivers = model.drivers.filter((d) => !d.archived).map((d) => d.name);
  const segments = ["strategic", "high_credit", "growing", "declining", "quiet", "stale_standing", "unzoned", "dated_only", "recent"];
  const labels = {
    strategic: es ? "Volumen alto" : "High volume",
    high_credit: es ? "Crédito alto" : "High credit",
    growing: es ? "Crece" : "Growing",
    declining: es ? "Baja" : "Declining",
    quiet: es ? "Quieto" : "Quiet",
    stale_standing: es ? "Recurrente inactivo" : "Inactive standing",
    unzoned: es ? "Sin zona" : "No zone",
    dated_only: es ? "Solo fechado" : "Dated only",
    recent: es ? "Reciente" : "Recent",
  };
  return `
    ${h(es ? "Clientes" : "Stores", es ? `${rows.length} en la lista. Octubre y noviembre son pedidos de la copia. La tasa de entrega es de facturas confirmadas en vivo, y solo si el nombre empata.` : `${rows.length} shown. October and November are orders from the copy. The delivery rate is from live confirmed invoices, and only when the name matches.`)}
    <div class="tools">
      <input id="q" type="search" placeholder="${esc(t(state.lang, "search.label"))}" value="${esc(state.query)}" aria-label="${esc(t(state.lang, "search.label"))}">
      <select id="zone" data-bind="zone" aria-label="Zone"><option value="">${es ? "Todas las zonas" : "All zones"}</option><option value="__none" ${state.zone === "__none" ? "selected" : ""}>${es ? "Sin zona" : "No zone"}</option>${zones.map((z) => `<option ${z === state.zone ? "selected" : ""}>${esc(z)}</option>`).join("")}</select>
      <select id="driver" data-bind="driver" aria-label="Driver"><option value="">${es ? "Todos" : "All drivers"}</option>${drivers.map((n) => `<option ${n === state.driver ? "selected" : ""}>${esc(n)}</option>`).join("")}</select>
      <select id="segment" data-bind="segment" aria-label="Segment"><option value="">${es ? "Cualquier segmento" : "Any segment"}</option>${segments.map((s) => `<option value="${s}" ${state.segment === s ? "selected" : ""}>${esc(labels[s])}</option>`).join("")}</select>
      <select id="terms" data-bind="terms" aria-label="Terms"><option value="">COD + ${es ? "factura" : "invoice"}</option><option value="cod" ${state.terms === "cod" ? "selected" : ""}>COD</option><option value="invoice" ${state.terms === "invoice" ? "selected" : ""}>${es ? "Factura" : "Invoice"}</option></select>
      <label class="chk"><input id="activeOnly" data-bind="activeOnly" type="checkbox" ${state.activeOnly ? "checked" : ""}> ${es ? "Activos" : "Active"}</label>
      <button type="button" id="export" data-export="stores">${esc(t(state.lang, "action.export"))}</button>
    </div>
    ${compareBox()}
    <div class="table-scroll" tabindex="0"><table>
      <caption>${es ? "Clientes de la copia de staging, con noviembre confirmado cuando el nombre empata." : "Stores from the staging copy, with confirmed November when the name matches."}</caption>
      <thead><tr>
        ${th("name", es ? "Cliente" : "Store")}${th("standing", es ? "Recurrente / sem" : "Standing / wk")}${th("oct", es ? "Oct pedido" : "Oct ordered")}${th("nov", es ? "Nov pedido" : "Nov ordered")}${th("pieces", es ? "Piezas" : "Pieces")}${th("deliver", es ? "Entrega nov" : "Nov delivery")}
      </tr></thead>
      <tbody>${rows.map((c) => `<tr class="click" data-go="store/${c.id}">
        <td><b>${esc(c.name)}</b>${c.active ? "" : ` <span class="pill">${es ? "inactivo" : "inactive"}</span>`}<br><span class="muted">${esc(c.zone || (es ? "Sin zona" : "No zone"))} · ${esc(c.usual || "—")} · ${(model.segments.get(c.id) || []).slice(0, 2).map((s) => esc(labels[s] || s)).join(", ")}</span></td>
        <td>${num(c.standingWeek)}</td><td>${num(monthValue(c, "2026-10", "pieces"))}</td><td>${num(monthValue(c, "2026-11", "pieces"))}</td><td>${num(c.pieces)}</td>
        <td>${c.liveNov ? pct(c.liveNov.deliver_rate) : "—"}</td>
      </tr>`).join("")}</tbody>
    </table></div>`;
}

function th(key, label) {
  const sorted = state.sortKey === key;
  return `<th scope="col" ${sorted ? `aria-sort="${state.sortDir < 0 ? "descending" : "ascending"}"` : ""}><button type="button" data-sort="${key}" aria-description="${esc(t(state.lang, "sort"))}">${esc(label)}</button></th>`;
}

function storeRows() {
  const bills = novemberByName();
  let rows = model.customers.filter((c) => {
    if (state.activeOnly && !c.active) return false;
    if (state.zone === "__none" && c.zone) return false;
    if (state.zone && state.zone !== "__none" && c.zone !== state.zone) return false;
    if (state.driver && c.usual !== state.driver) return false;
    if (state.terms && c.terms !== state.terms) return false;
    if (state.segment && !(model.segments.get(c.id) || []).includes(state.segment)) return false;
    if (state.query) {
      const hay = `${c.name} ${c.zone} ${c.usual} ${c.address} ${c.products.map((p) => p.name).join(" ")}`.toLowerCase();
      if (!hay.includes(state.query.trim().toLowerCase())) return false;
    }
    return true;
  }).map((c) => ({ ...c, liveNov: bills.get(norm(c.name)) || null }));
  const value = (c) => {
    if (state.sortKey === "name") return c.name;
    if (state.sortKey === "standing") return c.standingWeek;
    if (state.sortKey === "oct") return monthValue(c, "2026-10", "pieces");
    if (state.sortKey === "nov") return monthValue(c, "2026-11", "pieces");
    if (state.sortKey === "deliver") return c.liveNov?.deliver_rate ?? -1;
    return c.pieces;
  };
  rows.sort((a, b) => {
    const va = value(a);
    const vb = value(b);
    const cmp = typeof va === "string" ? collator.compare(va, vb) : va - vb;
    return cmp * (state.sortDir < 0 && state.sortKey !== "name" ? -1 : 1) * (state.sortKey === "name" && state.sortDir < 0 ? -1 : 1);
  });
  if (state.sortKey === "name") rows.sort((a, b) => collator.compare(a.name, b.name) * state.sortDir);
  return rows;
}

function compareBox() {
  if (!state.compare.length) return "";
  const es = state.lang === "es";
  const rows = state.compare.map((id) => model.byId.get(id)).filter(Boolean);
  return `<section class="card"><h2>${es ? "Lado a lado" : "Side by side"}</h2><div class="table-scroll" tabindex="0"><table><caption>${es ? "Hasta tres clientes." : "Up to three stores."}</caption><thead><tr><th scope="col"></th>${rows.map((c) => `<th scope="col">${esc(c.name)}</th>`).join("")}</tr></thead><tbody>
    ${["standingWeek", "pieces", "dollars", "credits"].map((key) => `<tr><th scope="row">${esc(key)}</th>${rows.map((c) => `<td>${key === "dollars" ? moneyExact(c[key]) : num(c[key])}</td>`).join("")}</tr>`).join("")}
    <tr><th scope="row">${es ? "Zona" : "Zone"}</th>${rows.map((c) => `<td>${esc(c.zone || "—")}</td>`).join("")}</tr>
  </tbody></table></div></section>`;
}

function storePage() {
  const es = state.lang === "es";
  const c = model.byId.get(state.openId);
  if (!c) return `<p>${es ? "Ese cliente no está." : "That store is not in this book."}</p>`;
  const liveNov = novemberByName().get(norm(c.name));
  const peers = peerSuggestions(model, c.id);
  const stops = (model.stopsByCustomer.get(c.id) || []).slice().sort((a, b) => (a.date < b.date ? 1 : -1)).slice(0, 12);
  const maxP = c.products[0]?.pieces || 1;
  return `
    <button type="button" class="link" data-go="stores">${es ? "← Clientes" : "← Stores"}</button>
    ${h(c.name, `${c.zone || (es ? "Sin zona" : "No zone")} · ${c.usual || (es ? "sin repartidor" : "no standing driver")} · ${c.active ? (es ? "activo" : "active") : (es ? "inactivo" : "inactive")} · ${c.terms}`)}
    <p><label class="chk"><input type="checkbox" data-compare="${c.id}" ${state.compare.includes(c.id) ? "checked" : ""}> ${esc(t(state.lang, "action.compare"))}</label>
    <a href="https://bakery.sourflour.org/bake/customers.php">${es ? "Buscar este nombre en Bake" : "Find this name in Bake"}</a></p>
    <dl class="ledger">
      <div><dt>${es ? "Recurrente / semana" : "Standing / week"}</dt><dd>${num(c.standingWeek)}</dd></div>
      <div><dt>${es ? "Piezas pedidas" : "Ordered pieces"}</dt><dd>${num(c.pieces)}</dd><dd class="sub">${c.first || "—"} – ${c.last || "—"}</dd></div>
      <div><dt>${es ? "Dólares del pedido" : "Order dollars"}</dt><dd>${money(c.dollars)}</dd></div>
      <div><dt>${es ? "Créditos" : "Credits"}</dt><dd>${num(c.credits)}</dd><dd class="sub">${pct(c.creditRate)} ${es ? "de las piezas" : "of pieces"}</dd></div>
    </dl>
    ${liveNov ? `<section class="card"><h2>${es ? "Noviembre confirmado" : "November confirmed"}</h2><p>${num(liveNov.delivered)} ${es ? "entregadas de" : "delivered of"} ${num(liveNov.ordered)} ${es ? "pedidas" : "ordered"} · ${pct(liveNov.deliver_rate)} · ${moneyExact(liveNov.dollars)} · ${liveNov.orders} ${es ? "pedidos" : "orders"}.</p></section>` : `<p class="caveat">${es ? "Este nombre no empata con una factura confirmada de noviembre. Puede que no haya entrega confirmada, o que el nombre difiera." : "This name does not match a November confirmed invoice. There may be no confirmed delivery, or the name differs."}</p>`}
    <div class="split">
      <section class="card"><h2>${es ? "Semana recurrente" : "Standing week"}</h2>
        ${WEEKDAYS.map((name, i) => `<div class="barline"><span>${name}</span><b>${c.standing[i] || "—"}</b><span class="muted">${esc(c.routeDriver[i] || "")}</span></div>`).join("")}
        <p>${esc(c.address || (es ? "Sin dirección" : "No address"))}${c.phone ? `<br>${esc(c.phone)}` : ""}</p>
        <p class="muted">${c.by ? `${es ? "Entregar antes de" : "Deliver by"} ${esc(c.by)}` : (es ? "Sin hora límite" : "No deliver-by time")}</p>
      </section>
      <section class="card"><h2>${es ? "Ocho productos principales" : "Eight leading products"}</h2>
        <p class="muted">${es ? "Esta lista no es la canasta completa. Si un producto no aparece, no significa que no lo compren." : "This list is not the full basket. A product that is absent here is not proof they never buy it."}</p>
        ${c.products.map((p) => `<div class="barline"><button type="button" class="link" data-go="product/${encodeURIComponent(p.name)}">${esc(p.name)}</button>${bar(p.pieces, maxP)}<b>${num(p.pieces)}</b></div>`).join("") || `<p>${esc(t(state.lang, "empty.none"))}</p>`}
      </section>
    </div>
    <section class="card"><h2>${es ? "Qué piden los vecinos de la zona" : "What neighbors in the zone lead with"}</h2>
      ${peers.status !== "ok" ? `<p class="muted">${es ? "Hace falta una zona con al menos cuatro clientes que tengan lista." : "This needs a zone with at least four stores that have a leading list."}</p>` : peers.suggestions.map((s) => `<p><button type="button" class="link" data-go="product/${encodeURIComponent(s.name)}"><b>${esc(s.name)}</b></button> — ${s.peers} / ${s.peerCount} ${es ? "vecinos lo tienen entre sus ocho. No es una orden de compra." : "neighbors list it in their eight. This is not a purchase order."}</p>`).join("") || `<p class="muted">${esc(t(state.lang, "empty.none"))}</p>`}
    </section>
    <section class="card"><h2>${es ? "Pedidos por mes" : "Orders by month"}</h2>
      ${c.months.map((m) => `<div class="barline"><span>${m.m}</span>${bar(m.pieces, Math.max(...c.months.map((x) => x.pieces), 1))}<b>${num(m.pieces)}</b></div>`).join("") || `<p>${esc(t(state.lang, "empty.none"))}</p>`}
    </section>
    <section class="card"><h2>${es ? "Paradas asignadas en la copia" : "Assigned stops in the copy"}</h2>
      <p class="muted">${es ? "Una parada es una asignación. No es todo el pedido, y pendiente no es una falla." : "A stop is an assignment. It is not the whole order, and pending is not a miss."}</p>
      ${stops.map((s) => `<div class="stop"><b>${s.date}</b> <span class="pill">${esc(s.status)}</span><br><span class="muted">${num(s.pieces)} · ${money(s.dollars)}</span></div>`).join("") || `<p>${esc(t(state.lang, "empty.none"))}</p>`}
    </section>`;
}

function products() {
  const es = state.lang === "es";
  const catalog = productCatalog(model).slice().sort((a, b) => b.pieces - a.pieces);
  const liveByName = new Map((live()?.costs?.catalog || []).map((p) => [norm(p.name), p]));
  const max = catalog[0]?.pieces || 1;
  const fams = families(model);
  return `
    ${h(es ? "Productos" : "Products", es ? "El rango de piezas es toda la copia de pedidos. Las entregas de 90 días salen de la página de costo en vivo. Ningún producto tiene costo de ingrediente cargado." : "The piece ranking is the whole order copy. The 90-day deliveries come from the live cost page. No product has an ingredient cost on file.")}
    <div class="split"><section class="card"><h2>${es ? "Familias, por nombre" : "Families, by name"}</h2>
      <p class="muted">${es ? "Una ayuda de lectura. No es la tabla de masas ni una receta." : "A reading aid. Not the dough table, and not a recipe."}</p>
      ${fams.map((f) => `<div class="barline"><span>${esc(f.id)}</span>${bar(f.pieces, fams[0].pieces)}<b>${num(f.pieces)}</b></div>`).join("")}
    </section><section class="card"><h2>${es ? "Juntos en las listas principales" : "Together on leading lists"}</h2>
      ${leadingPairs(model, 12).slice(0, 8).map((p) => `<p>${esc(p.a)} + ${esc(p.b)} — ${p.stores} ${es ? "listas" : "lists"}</p>`).join("")}
    </section></div>
    <div class="table-scroll" tabindex="0"><table>
      <caption>${es ? "Catálogo de la copia, unido al costo en vivo por nombre." : "Copy catalog, joined to the live cost page by name."}</caption>
      <thead><tr><th scope="col">${es ? "Producto" : "Product"}</th><th scope="col">${es ? "Piezas pedidas" : "Ordered pieces"}</th><th scope="col">${es ? "Clientes" : "Stores"}</th><th scope="col">${es ? "Precio medio" : "Avg price"}</th><th scope="col">${es ? "Entrega 90 días" : "Delivered 90 days"}</th><th scope="col">${es ? "Costo" : "Cost"}</th></tr></thead>
      <tbody>${catalog.map((p) => {
        const liveRow = liveByName.get(norm(p.name));
        return `<tr class="click" data-go="product/${encodeURIComponent(p.name)}"><td>${esc(p.name)} <span class="muted">${esc(p.family)}</span></td><td>${bar(p.pieces, max)} ${num(p.pieces)}</td><td>${num(p.stores)}</td><td>${p.unit == null ? "—" : `$${p.unit.toFixed(2)}`}</td><td>${liveRow ? num(liveRow.delivered_90_days) : "—"}</td><td>${liveRow?.ingredient_cost == null ? (es ? "sin fórmula" : "no formula") : moneyExact(liveRow.ingredient_cost)}</td></tr>`;
      }).join("")}</tbody>
    </table></div>`;
}

function productPage() {
  const es = state.lang === "es";
  const name = state.openProduct;
  const product = productCatalog(model).find((p) => p.name === name);
  if (!product) return `<p>${esc(name)} ${es ? "no está." : "is not in this book."}</p>`;
  const holders = model.customers.filter((c) => c.products.some((p) => p.name === name && p.pieces > 0))
    .map((c) => ({ ...c, row: c.products.find((p) => p.name === name) }))
    .sort((a, b) => b.row.pieces - a.row.pieces);
  const liveRow = (live()?.costs?.catalog || []).find((p) => norm(p.name) === norm(name));
  const bill = (live()?.november_confirmed?.products || []).find((p) => norm(p.name) === norm(name));
  return `
    <button type="button" class="link" data-go="products">${es ? "← Productos" : "← Products"}</button>
    ${h(name, `${product.family} · ${product.stores} ${es ? "clientes en el conteo del catálogo" : "stores in the catalog count"}`)}
    <dl class="ledger">
      <div><dt>${es ? "Piezas pedidas" : "Ordered pieces"}</dt><dd>${num(product.pieces)}</dd></div>
      <div><dt>${es ? "Dólares de producto" : "Product dollars"}</dt><dd>${money(product.dollars)}</dd></div>
      <div><dt>${es ? "Entrega 90 días" : "Delivered, 90 days"}</dt><dd>${liveRow ? num(liveRow.delivered_90_days) : "—"}</dd></div>
      <div><dt>${es ? "Noviembre entregado" : "November delivered"}</dt><dd>${bill ? num(bill.delivered) : "—"}</dd><dd class="sub">${bill ? moneyExact(bill.dollars) : ""}</dd></div>
    </dl>
    <p class="caveat">${es ? "El precio de catálogo en vivo y el promedio de la copia no son un contrato. El costo de ingrediente está vacío en la página de costo." : "The live catalog price and the copy's average are not a contract. Ingredient cost is empty on the cost page."} ${liveRow ? `${es ? "Señal" : "Flag"}: ${esc((liveRow.flags || []).join(", "))}. ${es ? "Precio de catálogo" : "Catalog price"} ${liveRow.unit_price == null ? "—" : `$${liveRow.unit_price.toFixed(2)}`}.` : ""}</p>
    <section class="card"><h2>${es ? "Clientes que lo tienen entre sus ocho" : "Stores that list it in their eight"}</h2>
      <p class="muted">${holders.length} ${es ? "de" : "of"} ${product.stores} ${es ? "clientes que el catálogo cuenta. Los demás pueden comprarlo sin aparecer aquí." : "stores the catalog counts. The others may still buy it without appearing here."}</p>
      ${holders.slice(0, 25).map((c) => `<div class="stop"><button type="button" class="link" data-go="store/${c.id}"><b>${esc(c.name)}</b></button> ${num(c.row.pieces)} · $${(c.row.dollars / c.row.pieces).toFixed(2)}</div>`).join("")}
    </section>`;
}

function routes() {
  const es = state.lang === "es";
  const plan = routePlan(model, state.routeDay);
  const L = live();
  const day = L?.days?.find((d) => d.date === (state.liveDate || L.as_of)) || L?.days?.[0];
  const sim = plan ? balanceStops(plan.lanes.flatMap((lane) => lane.stops.map((s) => ({ ...s, driver: lane.driver }))), Math.max(plan.lanes.length, 1), plan.lanes.map((l) => l.driver)) : null;
  const parked = plan && state.sim === "park" ? parkDriver(plan.lanes, plan.lanes[0]?.driver) : null;
  return `
    ${h(es ? "Rutas" : "Routes", es ? "La plantilla es la copia de staging. El tablero del día es Bake en vivo. Una simulación reparte piezas; no cambia repartidores y no conoce las calles." : "The template is the staging copy. The day board is live Bake. A simulation rebalances pieces. It does not change drivers and it does not know the streets.")}
    <div class="weekdays">${(model.routes || []).map((r) => `<button type="button" data-day="${r.day}" aria-pressed="${r.day === state.routeDay}">${esc(r.name)} ${r.stops.length}</button>`).join("")}</div>
    ${plan ? `<div class="lanes">${plan.lanes.map((lane) => `<section class="lane ${lane.stops.length >= 18 || lane.pieces >= 4000 ? "warn" : ""}"><h2>${esc(lane.driver)}</h2><p>${lane.stops.length} ${es ? "paradas" : "stops"} · ${num(lane.pieces)} ${es ? "piezas" : "pieces"} · ${lane.windows} ${es ? "con hora" : "with a time"}</p><p class="muted">${es ? "Carga" : "Load score"} ${Math.round(lane.workload)} — ${es ? "paradas + piezas/80 + horas/2. No son minutos." : "stops + pieces/80 + windows/2. Not minutes."}</p>
      ${lane.stops.slice(0, 8).map((s, i) => `<div class="stop"><b>${i + 1}. ${esc(s.customer)}</b><br><span class="muted">${esc(s.zone)} · ${num(s.pieces)}</span></div>`).join("")}
    </section>`).join("")}</div>
    ${plan.unrouted.length ? `<section class="card"><h2>${es ? "Recurrente sin repartidor" : "Standing, no driver"}</h2><p>${plan.unrouted.length} · ${num(plan.unroutedPieces)} ${es ? "piezas" : "pieces"}</p></section>` : ""}` : ""}
    <section class="card"><h2>${es ? "Simulación, mismo día de plantilla" : "Simulation, this template day"}</h2>
      <div class="tools">
        <button type="button" data-sim="balance" aria-pressed="${state.sim === "balance"}">${es ? "Equilibrar piezas" : "Balance pieces"}</button>
        <button type="button" data-sim="park" aria-pressed="${state.sim === "park"}">${es ? "Quitar al más cargado" : "Park the heaviest"}</button>
      </div>
      ${state.sim === "balance" && sim ? `<p>${es ? "Máximo de piezas por repartidor" : "Max pieces on one driver"}: ${num(plan.lanes.length ? Math.max(...plan.lanes.map((l) => l.pieces)) : 0)} → ${num(sim.maxPieces)}. ${es ? "Las piezas se conservan" : "Pieces are conserved"} (${num(sim.pieces)}).</p>` : ""}
      ${state.sim === "park" && parked ? `<p>${es ? "Se mueven" : "Moves"} ${parked.movedStops} ${es ? "paradas y" : "stops and"} ${num(parked.movedPieces)} ${es ? "piezas de" : "pieces off"} ${esc(parked.parked)}.</p>` : ""}
      <p class="muted">${es ? "Ignora zona, hora y camioneta. Un máximo más bajo no es una ruta mejor." : "Ignores zone, time, and the truck. A lower maximum is not a better route."}</p>
    </section>
    ${day ? `<section class="card"><h2>${es ? "Tablero en vivo" : "Live board"} ${day.date}</h2>
      <div class="tools">${(L?.days || []).map((d) => `<button type="button" data-livedate="${d.date}" aria-pressed="${d.date === day.date}">${d.date.slice(5)} ${d.delivered}/${d.assigned}</button>`).join("")}</div>
      <p>${day.delivered} ${es ? "entregadas" : "delivered"} · ${day.pending} ${es ? "abiertas" : "open"} · ${day.unassigned} ${es ? "sin asignación" : "unassigned"}.</p>
      ${day.drivers.map((d) => `<div class="barline"><span>${esc(d.name)}</span>${bar(d.dated_stops, Math.max(...day.drivers.map((x) => x.dated_stops), 1))}<b>${d.dated_stops}</b></div>`).join("")}
    </section>` : ""}`;
}

function driverPage() {
  const es = state.lang === "es";
  const d = model.drivers.find((x) => x.id === state.openDriver);
  if (!d) return `<p>${es ? "No está." : "Not in this book."}</p>`;
  const stores = model.customers.filter((c) => c.usual === d.name).sort((a, b) => b.standingWeek - a.standingWeek);
  return `
    <button type="button" class="link" data-go="routes">← ${es ? "Rutas" : "Routes"}</button>
    ${h(d.name, d.archived ? (es ? "No está en la semana recurrente." : "Not on the current standing week.") : `${d.customers} ${es ? "clientes lo usan como repartidor usual." : "stores use them as the usual driver."}`)}
    <dl class="ledger">
      <div><dt>${es ? "Confirmadas en la copia" : "Marked delivered in the copy"}</dt><dd>${num(d.delivered)}</dd></div>
      <div><dt>${es ? "Sin confirmación" : "Unconfirmed"}</dt><dd>${num(d.pending)}</dd></div>
      <div><dt>${es ? "Sábado, paradas" : "Saturday stops"}</dt><dd>${d.standing[5] || 0}</dd></div>
      <div><dt>${es ? "Sábado, piezas" : "Saturday pieces"}</dt><dd>${num(d.standingPieces[5] || 0)}</dd></div>
    </dl>
    <p class="caveat">${es ? "En staging, casi todo lo reciente está sin confirmación. En vivo, los días pasados también dejan paradas abiertas. No leas eso como entregas fallidas." : "In staging, most recent stops are unconfirmed. On live, past days also keep stops open. Do not read that as missed deliveries."}</p>
    <div class="table-scroll" tabindex="0"><table><caption>${esc(d.name)}</caption><thead><tr><th scope="col">${es ? "Cliente" : "Store"}</th><th scope="col">${es ? "Zona" : "Zone"}</th><th scope="col">${es ? "Recurrente" : "Standing"}</th></tr></thead>
      <tbody>${stores.map((c) => `<tr class="click" data-go="store/${c.id}"><td>${esc(c.name)}</td><td>${esc(c.zone || "—")}</td><td>${num(c.standingWeek)}</td></tr>`).join("")}</tbody></table></div>`;
}

function calendar() {
  const es = state.lang === "es";
  const picked = state.picked || model.completedThrough;
  const day = model.days.find((d) => d.date === picked);
  const max = Math.max(...model.days.map((d) => d.pieces), 1);
  const months = new Map();
  for (const d of model.days) {
    const list = months.get(d.date.slice(0, 7)) || [];
    list.push(d);
    months.set(d.date.slice(0, 7), list);
  }
  const stops = (model.stopsByDate.get(picked) || []).slice().sort((a, b) => a.driverId - b.driverId || a.order - b.order);
  return `
    ${h(es ? "Calendario de pedidos" : "Order calendar", es ? "Cada cuadro es una fecha que existe. Los huecos no se dibujan como cero. Después del 9 de diciembre, lo que está en la copia empata con la plantilla." : "Each cell is a date that exists. Gaps are not drawn as zero. After December 9, what is in the copy matches the standing template.")}
    ${[...months.entries()].map(([m, days]) => `<h2>${m}</h2><div class="heat">${days.map((d) => {
      const shade = d.pieces / max;
      const future = d.date >= model.today;
      const color = future ? `rgba(138,59,18,${0.15 + shade})` : `rgba(30,58,43,${0.12 + 0.88 * shade})`;
      return `<button type="button" data-date="${d.date}" aria-pressed="${d.date === picked}" style="background:${color};color:${shade > 0.55 ? "#f6f1e8" : "#1c1915"}">${d.date.slice(8)}</button>`;
    }).join("")}</div>`).join("")}
    ${day ? `<dl class="ledger"><div><dt>${day.date}</dt><dd>${num(day.pieces)}</dd><dd class="sub">${day.orders} ${es ? "pedidos" : "orders"}</dd></div><div><dt>${es ? "Dólares" : "Dollars"}</dt><dd>${money(day.dollars)}</dd></div><div><dt>${es ? "Confirmadas" : "Delivered"}</dt><dd>${day.delivered}</dd></div><div><dt>${es ? "Abiertas" : "Open"}</dt><dd>${day.pending}</dd></div></dl>
    <p class="muted">${stops.length} ${es ? "paradas asignadas. Las piezas de las paradas no tienen que empatar con el pedido del día." : "assigned stops. Stop pieces do not have to tie to the day's order."}</p>` : ""}`;
}

function bake() {
  const es = state.lang === "es";
  const ahead = forecastWeek(model);
  const fams = families(model);
  const batch = Number(state.batch);
  const L = live();
  const today = L?.days?.find((d) => d.date === L.as_of);
  const production = (today?.blockers || []).filter((b) => String(b.type).includes("production") || String(b.type).includes("demand"));
  return `
    ${h(es ? "Qué hay que hornear" : "What has to be baked", es ? "La demanda de entrega no es una hoja de horno. Las fórmulas no están costeadas. Esto es la plantilla y los avisos de producción de esta noche." : "Delivery demand is not a bake sheet. Formulas are not costed. This is the template plus tonight's production warnings.")}
    <div class="tools"><button type="button" data-floor="1" aria-pressed="${state.floor}">${esc(t(state.lang, "action.floor"))}</button></div>
    <dl class="ledger">${ahead.slice(0, 4).map((d) => `<div><dt>${d.day} ${d.date.slice(5)}</dt><dd>${num(d.standing)}</dd><dd class="sub">${es ? "plantilla" : "standing"}${d.onBooks != null ? ` · ${es ? "en el libro" : "on the books"} ${num(d.onBooks)}` : ""}</dd></div>`).join("")}</dl>
    <section class="card"><h2>${es ? "Avisos de producción, en vivo" : "Production warnings, live"}</h2>
      ${(production.length ? production : [{ title: es ? "Sin aviso de producción en el día elegido." : "No production warning on the chosen day." }]).map((b) => `<p>${esc(b.title)}${b.count != null ? ` (${b.count})` : ""}</p>`).join("")}
      <p><a href="https://bakery.sourflour.org/bake/production_manager.php">${es ? "Abrir Producción en Bake" : "Open Production in Bake"}</a></p>
    </section>
    <section class="card"><h2>${es ? "Si me dices un tamaño de bandeja" : "If you tell me a tray size"}</h2>
      <label>${es ? "Piezas por bandeja, supuesto tuyo" : "Pieces per tray, your assumption"} <input id="batch" data-bind="batch" type="number" min="1" value="${esc(state.batch)}"></label>
      ${ahead.slice(0, 3).map((d) => `<p>${d.day}: ${num(d.standing)} ${es ? "piezas de plantilla" : "standing pieces"}${batch > 0 ? ` → ${Math.ceil(d.standing / batch)} ${es ? "bandejas" : "trays"}` : ""}.</p>`).join("")}
      <p class="muted">${es ? "Mezcla todos los productos. No es masa, harina ni horno." : "This mixes every product. It is not dough, flour, or an oven."}</p>
    </section>
    <section class="card"><h2>${es ? "De qué está hecha la demanda, por nombre" : "What the demand is made of, by name"}</h2>
      ${fams.map((f) => `<div class="barline"><span>${esc(f.id)}</span><b>${num(f.pieces)}</b><span class="muted">${money(f.dollars)}</span></div>`).join("")}
    </section>`;
}

function forecast() {
  const es = state.lang === "es";
  const days = forecastWeek(model);
  const bt = backtest(model) || { standingMae: null, averageMae: null, better: "none" };
  const lose = state.loseId ? scenarioImpact(model, { type: "lose_customer", customerId: state.loseId }) : null;
  const price = scenarioImpact(model, { type: "price", percent: state.scenarioPercent, period: "november" });
  const added = scenarioImpact(model, { type: "add_stores", count: state.addCount, piecesEach: state.piecesEach, unit: state.unit });
  const cost = state.cost === "" ? null : scenarioImpact(model, { type: "piece_cost", cost: Number(state.cost), period: "november" });
  const options = model.customers.filter((c) => c.active).slice().sort((a, b) => collator.compare(a.name, b.name));
  return `
    ${h(es ? "Pronóstico" : "Forecast", es ? "La plantilla de hoy es el mejor pronóstico simple en esta ventana. Domingo y miércoles se quedan arriba de la plantilla. Nada de esto reescribe pedidos." : "Today's standing template is the better simple forecast on this window. Sunday and Wednesday stay above the template. None of this rewrites orders.")}
    <p class="caveat">${es ? `Error medio de la plantilla: ${num(bt.standingMae)} piezas. Error medio del promedio por día: ${num(bt.averageMae)}. Gana ${bt.better === "standing" ? "la plantilla" : "el promedio"}. La prueba usa la plantilla de hoy contra pedidos pasados, así que un cambio reciente de plantilla está dentro del error.` : `Standing mean error: ${num(bt.standingMae)} pieces. Weekday-average mean error: ${num(bt.averageMae)}. ${bt.better === "standing" ? "Standing" : "The average"} wins. The test uses today's template against past orders, so a recent template edit sits inside the error.`}</p>
    <div class="table-scroll" tabindex="0"><table>
      <caption>${es ? "Siete días desde el 11 de diciembre de la copia." : "Seven days from December 11 in the copy."}</caption>
      <thead><tr><th scope="col">${es ? "Fecha" : "Date"}</th><th scope="col">${es ? "Plantilla" : "Standing"}</th><th scope="col">${es ? "Promedio del día" : "Weekday average"}</th><th scope="col">${es ? "Ya en el libro" : "Already on the books"}</th></tr></thead>
      <tbody>${days.map((d) => `<tr><td>${d.day} ${d.date}</td><td>${num(d.standing)}</td><td>${d.typical == null ? "—" : num(d.typical)}</td><td>${d.onBooks == null ? "—" : num(d.onBooks)}</td></tr>`).join("")}</tbody>
    </table></div>
    <section class="card"><h2>${es ? "Escenarios" : "Scenarios"}</h2>
      <p><label>${es ? "Subir el dólar pedido de noviembre" : "Scale November order dollars"} <input id="scenarioPercent" data-bind="scenarioPercent" type="number" value="${esc(state.scenarioPercent)}"> %</label> → ${moneyExact(price.deltaDollars)}. ${es ? "No toca las piezas. No quita el crédito de tienda, porque el mes no se puede partir así." : "Pieces stay put. Store credit cannot be pulled out of the month."}</p>
      <p><label>${es ? "Si se va" : "If we lose"} <select id="loseId" data-bind="loseId"><option value="0">${es ? "elige" : "choose"}</option>${options.map((c) => `<option value="${c.id}" ${Number(state.loseId) === c.id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></label>
      ${lose && !lose.error ? ` → ${num(lose.weeklyPieces)} ${es ? "piezas recurrentes y unos" : "standing pieces and about"} ${money(lose.weeklyDollars)} ${es ? "a su precio medio de pedido. Es un supuesto, no una factura." : "at their average order price. An assumption, not an invoice."}` : ""}</p>
      <p><label>${es ? "Clientes nuevos" : "New stores"} <input id="addCount" data-bind="addCount" type="number" min="0" value="${esc(state.addCount)}"></label>
      <label>${es ? "piezas" : "pieces"} <input id="piecesEach" data-bind="piecesEach" type="number" min="0" value="${esc(state.piecesEach)}"></label>
      <label>$ <input id="unit" data-bind="unit" type="number" step="0.01" value="${esc(state.unit)}"></label>
      → ${num(added.weeklyPieces)} / ${money(added.weeklyDollars)} ${es ? "por semana, si cada uno pide eso." : "a week, if each one orders that."}</p>
      <p><label>${es ? "Costo supuesto por pieza en noviembre pedido" : "Assumed cost per ordered November piece"} <input id="cost" data-bind="cost" type="number" step="0.01" placeholder="0.00" value="${esc(state.cost)}"></label>
      ${cost ? ` → ${es ? "costo" : "cost"} ${moneyExact(cost.assumedCost)}, ${es ? "contribución" : "contribution"} ${moneyExact(cost.contribution)}. ${es ? "Solo existe porque escribiste el costo. La página de costo en vivo está vacía." : "This exists only because you typed a cost. The live cost page is empty."}` : ""}</p>
    </section>`;
}

function watch() {
  const es = state.lang === "es";
  const list = findings(model).filter((f) => state.showDismissed || !state.dismissed.includes(f.id));
  const groups = ["ops", "money", "opportunity", "data", "info"];
  const titles = es
    ? { ops: "Operación", money: "Dinero", opportunity: "Oportunidad", data: "Calidad de datos", info: "Para saber" }
    : { ops: "Operations", money: "Money", opportunity: "Opportunity", data: "Data quality", info: "To know" };
  const L = live();
  const today = L?.days?.find((d) => d.date === L.as_of);
  return `
    ${h(es ? "Vigilia" : "Watch", es ? "Cada aviso dice de qué copia sale. Los de esta noche son el tablero en vivo. Los demás se calculan de la copia de staging." : "Each note says which copy it comes from. Tonight's notes are the live board. The rest are calculated from the staging copy.")}
    ${today ? `<section class="card"><h2>${es ? "Esta noche en vivo" : "Tonight, live"}</h2>${today.blockers.map((b) => `<p><span class="pill ${b.severity === "critical" ? "hot" : ""}">${esc(b.severity)}</span> ${esc(b.title)}${b.count != null ? ` · ${b.count}` : ""}</p>`).join("")}</section>` : ""}
    <p><label class="chk"><input id="showDismissed" data-bind="showDismissed" type="checkbox" ${state.showDismissed ? "checked" : ""}> ${es ? "Mostrar apartados" : "Show dismissed"}</label></p>
    ${groups.map((group) => {
      const rows = list.filter((f) => f.category === group);
      if (!rows.length) return "";
      return `<section class="card"><h2>${titles[group]}</h2>${rows.map((f) => `<article class="stop"><p>${findingText(f, es)}</p><button type="button" data-dismiss="${esc(f.id)}">${state.dismissed.includes(f.id) ? (es ? "Restaurar" : "Restore") : (es ? "Apartar" : "Dismiss")}</button></article>`).join("")}</section>`;
    }).join("")}`;
}

function findingText(f, es) {
  const e = f.evidence || {};
  if (f.id === "history_window") return es ? `La historia usable va del ${e.from} al ${e.through}, ${e.dates} fechas. Antes de eso hay días sueltos, no una tendencia.` : `Usable history runs ${e.from} through ${e.through}, ${e.dates} dates. Before that, the dates are scattered, not a trend.`;
  if (f.id === "horizon_is_standing") return es ? `Los ${e.days} días ya generados empatan con la plantilla activa, pieza por pieza.` : `The ${e.days} generated days match the active standing template, piece for piece.`;
  if (f.id === "december_unconfirmed") return es ? `En la copia, diciembre antes de hoy tiene ${e.pending} paradas abiertas y ninguna confirmada. En vivo, el 11 de diciembre sí tiene entregas confirmadas. No uses la copia para juzgar el día.` : `In the copy, December before today has ${e.pending} open stops and none confirmed. Live December 11 does have confirmed deliveries. Do not judge the day from the copy.`;
  if (f.id === "product_dollar_gap") return es ? `Dólares de producto ${moneyExact(e.productDollars)} contra dólares de pedido ${moneyExact(e.orderDollars)}. Diferencia ${moneyExact(e.gap)}.` : `Product dollars ${moneyExact(e.productDollars)} against order dollars ${moneyExact(e.orderDollars)}. Gap ${moneyExact(e.gap)}.`;
  if (f.id === "stops_subset") return es ? `Las paradas suman ${num(e.stopPieces)} piezas. Los pedidos suman ${num(e.orderPieces)}. La parada no es el pedido.` : `Stops add to ${num(e.stopPieces)} pieces. Orders add to ${num(e.orderPieces)}. A stop is not the order.`;
  if (f.id === "top8_partial") return es ? `Las listas de ocho productos cubren ${num(e.listedGap)} piezas menos que el pedido. No sirven para decir quién no compra algo.` : `The eight-product lists cover ${num(e.listedGap)} fewer pieces than the orders. They cannot say who does not buy something.`;
  if (f.id === "unzoned") return es ? `${e.count} clientes activos sin zona.` : `${e.count} active stores have no zone.`;
  if (f.id === "unrouted") return es ? `${e.count} clientes activos con recurrente y sin repartidor en la semana (${num(e.pieces)} piezas).` : `${e.count} active stores have standing pieces and no driver on the week (${num(e.pieces)} pieces).`;
  if (f.id === "high_credit") return es ? `Crédito de puerta alto, sobre 3,000 piezas y 4%: ${e.rows.map((r) => `${r.name} ${pct(r.rate)}`).join("; ")}.` : `High door-credit rates, above 3,000 pieces and 4%: ${e.rows.map((r) => `${r.name} ${pct(r.rate)}`).join("; ")}.`;
  if (f.id === "price_outliers") return es ? `Precio implícito lejos de la mediana de quien lo lista: ${e.rows.map((r) => `${r.customer} / ${r.product} $${r.unit.toFixed(2)} vs $${r.median.toFixed(2)}`).join("; ")}.` : `Implied price far from the median of stores that list it: ${e.rows.map((r) => `${r.customer} / ${r.product} $${r.unit.toFixed(2)} vs $${r.median.toFixed(2)}`).join("; ")}.`;
  if (f.id === "zero_price") return es ? `Productos con piezas y cero dólares: ${e.names.join(", ")}.` : `Products with pieces and zero dollars: ${e.names.join(", ")}.`;
  if (f.id === "growing") return es ? `Suben de octubre a noviembre más de 25%, con al menos 400 piezas en octubre: ${e.rows.map((r) => `${r.name} ${num(r.oct)}→${num(r.nov)}`).join("; ")}.` : `Up more than 25% from October to November, with at least 400 October pieces: ${e.rows.map((r) => `${r.name} ${num(r.oct)}→${num(r.nov)}`).join("; ")}.`;
  if (f.id === "declining") return es ? `Bajan más de 25% y octubre tenía al menos 2,000 piezas. Noviembre trae tres fechas menos, y eso no explica una caída así: ${e.rows.map((r) => `${r.name} ${num(r.oct)}→${num(r.nov)}`).join("; ")}.` : `Down more than 25%, and October had at least 2,000 pieces. November has three fewer dates, which does not explain a drop this size: ${e.rows.map((r) => `${r.name} ${num(r.oct)}→${num(r.nov)}`).join("; ")}.`;
  if (f.id === "quiet_standing") return es ? `${e.count} activos sin pedido fechado desde el 11 de noviembre, y todavía con recurrente (${num(e.pieces)} piezas por semana).` : `${e.count} active stores have no dated order since November 11 and still have standing (${num(e.pieces)} pieces a week).`;
  if (f.id === "weekday_uplift") return es ? `Domingo promedia ${num(e.sundayAvg)} contra plantilla ${num(e.sundayStanding)}. Miércoles ${num(e.wednesdayAvg)} contra ${num(e.wednesdayStanding)}.` : `Sunday averages ${num(e.sundayAvg)} against standing ${num(e.sundayStanding)}. Wednesday ${num(e.wednesdayAvg)} against ${num(e.wednesdayStanding)}.`;
  if (f.id === "concentration") return es ? `Diez clientes son ${pct(e.share)} de las piezas activas.` : `Ten stores are ${pct(e.share)} of active-store pieces.`;
  if (f.id.startsWith("stale_")) return es ? `${e.name} está inactivo y conserva ${num(e.standing)} piezas recurrentes. El último pedido es ${e.last || "—"}. Si se reactiva, esa plantilla vuelve.` : `${e.name} is inactive and still carries ${num(e.standing)} standing pieces. Last order ${e.last || "—"}. Reactivating them brings that template back.`;
  if (f.id.startsWith("load_")) return es ? `${e.driver} el ${e.day}: ${e.stops} paradas y ${num(e.pieces)} piezas. La cuenta de paradas no es toda la carga.` : `${e.driver} on ${e.day}: ${e.stops} stops and ${num(e.pieces)} pieces. Stop count is not the whole load.`;
  if (f.id.startsWith("unrouted_day_")) return es ? `${e.day}: ${num(e.pieces)} piezas recurrentes sin repartidor, en ${e.count} clientes.` : `${e.day}: ${num(e.pieces)} standing pieces have no driver, across ${e.count} stores.`;
  if (f.id.startsWith("driver_unconfirmed_")) return es ? `${e.name}: ${e.delivered} confirmadas y ${e.pending} abiertas en la copia. No es un juicio del repartidor.` : `${e.name}: ${e.delivered} confirmed and ${e.pending} open in the copy. This is not a judgment of the driver.`;
  return es ? f.id : f.id;
}

function questions() {
  const es = state.lang === "es";
  const items = es ? [
    ["picture", "¿Qué pasa esta noche?"],
    ["ledger", "¿Dónde puede estar el dinero que no se facturó?"],
    ["watch", "¿Qué clientes bajaron de octubre a noviembre?"],
    ["forecast", "¿Qué pasa si se va un cliente grande?"],
    ["routes", "¿Cómo se ve el sábado, en plantilla y en vivo?"],
    ["bake", "¿Qué hay que producir, sin inventar harina?"],
    ["products", "¿Qué producto se entrega y no tiene costo?"],
    ["method", "¿Por qué dos páginas no muestran el mismo total?"],
  ] : [
    ["picture", "What is happening tonight?"],
    ["ledger", "Where might unbilled money be sitting?"],
    ["watch", "Which stores fell from October to November?"],
    ["forecast", "What if a large store leaves?"],
    ["routes", "What does Saturday look like, on the template and live?"],
    ["bake", "What has to be produced, without inventing flour?"],
    ["products", "Which product is delivered and has no cost?"],
    ["method", "Why do two pages refuse to show the same total?"],
  ];
  return `
    ${h(es ? "Preguntas" : "Questions", es ? "Cada pregunta abre la página que tiene la evidencia. No hay un chat que invente la cifra." : "Each question opens the page that holds the evidence. There is no chat inventing the figure.")}
    <ul class="statements">${items.map(([dest, text]) => `<li><button type="button" data-go="${dest}">${esc(text)}</button></li>`).join("")}</ul>
    <p class="muted">${es ? "Las mismas funciones calculan el panorama, la vigilia y el pronóstico. Un modelo futuro puede llamarlas. No debe reemplazarlas." : "The same functions calculate the picture, the watch, and the forecast. A future model can call them. It should not replace them."}</p>`;
}

function method() {
  const es = state.lang === "es";
  const recon = reconcile(model);
  const showTie = (value) => Number.isInteger(value) ? num(value) : moneyExact(value);
  const checks = recon.checks.map((c) => `<tr><td>${esc(c.id)}</td><td>${showTie(c.left)}</td><td>${showTie(c.right)}</td><td>${c.ok ? (es ? "empata" : "ties") : (es ? "no empata" : "does not tie")}</td></tr>`).join("");
  return `
    ${h(es ? "Método" : "Method", es ? "Una cifra sin definición es un rumor. Aquí está qué se suma, de dónde sale, y qué no se afirma." : "A figure without a definition is a rumor. This is what is added, where it comes from, and what is not claimed.")}
    <section class="card"><h2>${es ? "Dos fuentes" : "Two sources"}</h2>
      <p>${es ? "En vivo: Bake, leído el viernes 11 de diciembre de 2026 a las 9:48 p.m., hora del Pacífico. Estado del día, página de costo, y exportación de facturas de noviembre con record=0 para no dejar un registro de exportación." : "Live: Bake, read Friday December 11, 2026 at 9:48 p.m. Pacific. Day status, the cost page, and the November invoice export with record=0 so the export was not logged."}</p>
      <p>${es ? "Staging: la copia embebida, leída el 11 de diciembre de 2026, pedidos del 11 jun 2025 al 17 dic 2026. En staging las entregas se quedan pendientes. Por eso el calendario de la copia no juzga al repartidor." : "Staging: the embedded copy, read December 11, 2026, orders from June 11, 2025 through December 17, 2026. On staging, deliveries stay pending. That is why the copy's calendar does not judge a driver."}</p>
      <p>${es ? "Live tampoco confirma todo. El sábado 28 de noviembre todavía muestra muchas paradas abiertas. Abierto significa sin confirmación en el sistema." : "Live does not confirm everything either. Saturday November 28 still shows many open stops. Open means the system has no confirmation."}</p>
    </section>
    <section class="card"><h2>${es ? "Definiciones" : "Definitions"}</h2>
      <p><b>${es ? "Piezas pedidas." : "Ordered pieces."}</b> ${es ? "Suma de los días de pedido en la copia. Incluye una línea de crédito de tienda, pequeña. No es entrega." : "Sum of order days in the copy. Includes a small store-credit line. Not a delivery."}</p>
      <p><b>${es ? "Dólares del pedido." : "Order dollars."}</b> ${es ? "El total del pedido fechado. No es factura, ni cobro, ni ganancia." : "The dated order total. Not an invoice, a collection, or a profit."}</p>
      <p><b>${es ? "Valor de línea confirmado." : "Confirmed line value."}</b> ${es ? "En vivo, cantidad entregada por el precio guardado en esa entrega. Noviembre: $29,963.54." : "On live, delivered quantity times the price saved on that delivery. November: $29,963.54."}</p>
      <p><b>${es ? "Crédito de puerta." : "Door credit."}</b> ${es ? "Piezas devueltas en la confirmación. No es la línea de crédito de tienda, y no es un dólar." : "Pieces taken back at confirmation. Not the store-credit product, and not a dollar."}</p>
      <p><b>${es ? "Plantilla." : "Standing."}</b> ${es ? "Pedidos recurrentes de clientes activos. Es un pronóstico y una plantilla, no un pedido ya cumplido." : "Recurring orders of active stores. A forecast and a template, not a fulfilled order."}</p>
      <p><b>${es ? "Ventana de servicio." : "Service window."}</b> ${es ? "Del 2 de agosto al 9 de diciembre de 2026, la última isla de fechas antes de hoy con huecos de a lo más tres días, después de soltar un mes delgado." : "August 2 through December 9, 2026: the last island of dates before today with gaps of at most three days, after dropping a thin leading month."}</p>
    </section>
    <div class="table-scroll" tabindex="0"><table>
      <caption>${es ? "Empate de la copia. Las piezas de producto, de cliente, de mes y de día deben ser la misma." : "Copy tie-out. Product, store, month, and day pieces should be the same number."}</caption>
      <thead><tr><th scope="col">${es ? "Prueba" : "Check"}</th><th scope="col">${es ? "Izquierda" : "Left"}</th><th scope="col">${es ? "Derecha" : "Right"}</th><th scope="col"></th></tr></thead>
      <tbody>${checks}</tbody>
    </table></div>
    <p>${es ? "Lo que no empata, a propósito:" : "What does not tie, on purpose:"} ${es ? "paradas" : "stops"} ${num(recon.stopPieces)} ${es ? "contra pedidos" : "against orders"} ${num(recon.dayPieces)}. ${es ? "Dólares de producto contra dólares de pedido," : "Product dollars against order dollars,"} ${moneyExact(recon.productDollarGap)}.</p>
    <section class="card"><h2>${es ? "Qué no hace este libro" : "What this book does not do"}</h2>
      <p>${es ? "No cambia precios, rutas, pedidos ni facturas. No inventa harina, trabajo ni diesel. No trata una parada abierta como una falla. No publica esta página: trae nombres, teléfonos y direcciones de la copia." : "It does not change prices, routes, orders, or invoices. It does not invent flour, labor, or diesel. It does not treat an open stop as a miss. It does not publish this page: the copy contains names, phones, and addresses."}</p>
      <p><a href="https://bakery.sourflour.org/bake/manager.php">Manager</a> · <a href="https://bakery.sourflour.org/bake/billing_center.php">${es ? "Facturación" : "Billing"}</a> · <a href="https://bakery.sourflour.org/bake/cost_margin.php">${es ? "Costo" : "Cost"}</a> · <a href="https://bakery.sourflour.org/bake/planning_console.php">${es ? "Planeación" : "Planning"}</a></p>
    </section>`;
}

function boot() {
  try {
    state.lang = localStorage.getItem("book-lang") || "en";
    state.dismissed = JSON.parse(localStorage.getItem("book-dismissed") || "[]");
    state.floor = localStorage.getItem("book-floor") === "1";
  } catch (error) {
    state.dismissed = [];
  }
  if (typeof BOOK === "undefined") {
    document.getElementById("view").textContent = "This file has no snapshot. Build it with book/scripts/build.mjs.";
    return;
  }
  model = createModel(BOOK);
  state.picked = model.completedThrough;
  state.liveDate = live()?.as_of || "";
  readHash();
  draw(true);
  document.body.addEventListener("click", onClick);
  document.body.addEventListener("change", onChange);
  document.body.addEventListener("input", onInput);
  window.addEventListener("hashchange", () => { readHash(); draw(true); });
  window.addEventListener("keydown", (event) => {
    if (event.key === "/" && !event.target.closest("input, textarea, select")) {
      event.preventDefault();
      document.getElementById("q")?.focus();
    }
  });
}

function onClick(event) {
  const lang = event.target.closest("[data-lang]");
  if (lang) {
    state.lang = lang.dataset.lang;
    persist();
    draw(false);
    return;
  }
  const sort = event.target.closest("[data-sort]");
  if (sort) {
    const key = sort.dataset.sort;
    state.sortDir = state.sortKey === key ? -state.sortDir : (key === "name" ? 1 : -1);
    state.sortKey = key;
    draw(false);
    return;
  }
  const dismiss = event.target.closest("[data-dismiss]");
  if (dismiss) {
    const id = dismiss.dataset.dismiss;
    state.dismissed = state.dismissed.includes(id) ? state.dismissed.filter((x) => x !== id) : state.dismissed.concat(id);
    persist();
    draw(false);
    return;
  }
  const day = event.target.closest("[data-day]");
  if (day) { state.routeDay = Number(day.dataset.day); draw(false); return; }
  const livedate = event.target.closest("[data-livedate]");
  if (livedate) { state.liveDate = livedate.dataset.livedate; draw(false); return; }
  const sim = event.target.closest("[data-sim]");
  if (sim) { state.sim = sim.dataset.sim; draw(false); return; }
  const date = event.target.closest("[data-date]");
  if (date) { state.picked = date.dataset.date; state.view = "calendar"; go(`calendar/${date.dataset.date}`); return; }
  const floor = event.target.closest("[data-floor]");
  if (floor) { state.floor = !state.floor; persist(); draw(false); return; }
  const exp = event.target.closest("[data-export]");
  if (exp) { exportStores(); return; }
  const nav = event.target.closest("[data-go]");
  if (!nav) return;
  go(nav.dataset.go);
}

function onChange(event) {
  const bind = event.target.dataset.bind;
  if (bind) {
    if (event.target.type === "checkbox") state[bind] = event.target.checked;
    else state[bind] = event.target.type === "number" ? Number(event.target.value) : event.target.value;
    if (bind === "loseId") state.loseId = Number(event.target.value);
    draw(false);
    return;
  }
  const cmp = event.target.dataset.compare;
  if (cmp) {
    const id = Number(cmp);
    if (event.target.checked) {
      if (!state.compare.includes(id) && state.compare.length < 3) state.compare.push(id);
    } else state.compare = state.compare.filter((x) => x !== id);
    draw(false);
  }
}

function onInput(event) {
  if (event.target.id === "q") {
    state.query = event.target.value;
    draw(false);
  }
  if (event.target.dataset.bind && event.target.type === "number") {
    state[event.target.dataset.bind] = event.target.value;
    draw(false);
  }
}

function exportStores() {
  const rows = storeRows();
  const header = ["name", "zone", "driver", "standing_week", "october_pieces", "november_pieces", "pieces", "dollars", "credits", "november_deliver_rate"];
  const lines = [header.join(",")];
  for (const c of rows) {
    const cells = [c.name, c.zone, c.usual, c.standingWeek, monthValue(c, "2026-10", "pieces"), monthValue(c, "2026-11", "pieces"), c.pieces, c.dollars, c.credits, c.liveNov?.deliver_rate ?? ""];
    lines.push(cells.map((cell) => `"${String(cell ?? "").replaceAll('"', '""')}"`).join(","));
  }
  const blob = new Blob([lines.join("\n")], { type: "text/csv" });
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = "sour-flour-stores.csv";
  a.click();
  URL.revokeObjectURL(url);
}

boot();
