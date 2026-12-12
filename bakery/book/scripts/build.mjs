import { readFileSync, writeFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "..");
const snapshotPath = process.argv[2] || "/home/ubuntu/.cursor/projects/agent-repos-bakery/uploads/sour-flour-book_a557.html";
const livePath = process.argv[3] || "/tmp/live-book/summary.json";
const outPath = process.argv[4] || "/opt/cursor/artifacts/sour-flour-book.html";

const snapshotHtml = readFileSync(snapshotPath, "utf8");
const match = snapshotHtml.match(/<script id="book"[^>]*>(.*?)<\/script>/s);
if (!match) throw new Error("Snapshot HTML has no book JSON.");
const book = JSON.parse(match[1]);
const live = JSON.parse(readFileSync(livePath, "utf8"));
const css = readFileSync(resolve(root, "src/styles.css"), "utf8");

function bundle(name) {
  return readFileSync(resolve(root, "src", name), "utf8")
    .replace(/^export function /gm, "function ")
    .replace(/^export const /gm, "const ")
    .replace(/^export \{[\s\S]*?\n\}\s*/gm, "");
}

function safe(value) {
  return JSON.stringify(value).replace(/</g, "\\u003c");
}

const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sour Flour — The Book</title>
<style>
${css}
</style>
</head>
<body>
<a class="skip" href="#view">Skip to the book</a>
<div class="app">
  <aside class="sidebar">
    <p class="brand"><small id="brand-small">Sour Flour</small>The Book</p>
    <p class="asof" id="asof"></p>
    <nav id="nav" aria-label="Primary"></nav>
    <div class="lang">
      <button type="button" id="lang-en" data-lang="en">English</button>
      <button type="button" id="lang-es" data-lang="es">Español</button>
    </div>
  </aside>
  <main id="main">
    <div id="status" class="visually-hidden" role="status"></div>
    <div id="view" tabindex="-1"></div>
  </main>
</div>
<script>
const BOOK = ${safe(book)};
const LIVE = ${safe(live)};
${bundle("metrics.mjs")}
${bundle("i18n.mjs")}
${bundle("app.mjs")}
</script>
</body>
</html>
`;

writeFileSync(outPath, html);
console.log(`wrote ${outPath} ${html.length} bytes`);
