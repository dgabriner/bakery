# Catalog image sources

Staff should replace placeholders with photos of the bread we actually bake. The customer portal and the prospect sign-up page both lead with these pictures.

## What is real, and what is a placeholder

| Kind | How to recognise it | Treat as |
| --- | --- | --- |
| Real bakery photo | Taken on `product_photos.php` (or Add Product) and saved under `uploads/product_photos/YYYY/MM/`. The server writes a square JPEG at 1200 px and a small `…_400.jpg` beside it. | A real photo |
| `-generic` file | `uploads/product_photos/catalog/product<ID>-generic.jpg` (or `.webp`). Category stock art, often the same bytes copied onto many products. | Placeholder |
| Duplicate file | Two or more files under `uploads/product_photos/` with the same SHA-256 hash. Example: one image stored many times, including as `product96-distinct.jpg`. | Placeholder until a real photo replaces it |
| Unique `-distinct` file | `product<ID>-distinct.jpg` whose bytes are not shared with another file. Still stock or LoremFlickr art from the 2026-08-07 pass, not a photo of our loaf. | Temporary stand-in. The "needs a real photo" list leaves a unique distinct file off until staff take a bakery photo; it is still not owned bakery photography. |

`uploads/product_photos/catalog/` currently holds 109 files (about 27 MB): 54 `*-distinct.jpg` and 55 `*-generic.*`. Only a handful of the generic files are unique. Do not delete or rename files in `catalog/` until every host has run the dedupe below.

## Needs a real photo

Open **Product Photos**. The list at the top names every orderable product (not the store shelf, not store credit) whose primary photo is missing, a `-generic` file, or a known duplicate. Cashiers and managers take the photo on the phone: frame a square, then save.

## Dedupe on each host

Hosts hold different `product_images` rows. Never decide a file is unused from the Git tree alone.

1. On that host, from the bakery app root: `php scripts/catalog_dedupe.php`  
   Dry-run is the default. It hashes every file under `uploads/product_photos/`, lists rows that point at duplicate or `-generic` files, shows the `file_path` updates it would make, and prints files no row references.
2. Read the list. Confirm the canonical path is inside `catalog/`.
3. `php scripts/catalog_dedupe.php --apply`  
   This updates `product_images.file_path` (and the stored filename) so duplicate rows share one catalog file. It does not delete files.
4. Repeat on the other host (Staging and Live each have their own rows).
5. A later change may delete leftover duplicate files, after both hosts have applied the dedupe.

## Placeholder importer

`scripts/catalog_sweep.php --import` used to download category-matched stock photos and write `product<ID>-generic.*`. It now refuses `--import` and `--distinct` unless `--force` is passed. Do not recreate placeholders.

`scripts/push_catalog_images.ps1` uploads catalog files. Without `-Force` it skips `-generic` files.

## Older source notes (2026-08-07)

The first pass stored one locally saved primary image per product under `uploads/product_photos/catalog/`. The second pass used product-name-aware tags and unique locks, then manually replaced obvious mismatches with product/category-specific bakery photos. Those files are still temporary reference images.

| Category | Source page | Used for |
| --- | --- | --- |
| Country sourdough | [Sourdough Country Loaf](https://sourdough.me/products/sourdough-country-loaf) | Sourdough loaf, rolls, and mondo loaves |
| Batard | [Pain au Levain Batard](https://balthazar-bakery.myshopify.com/products/r-breads-levain-batard) | Available for future batard-specific products |
| Baguette | [Crusty Artisan Bread](https://latelier-du-pain.com/english/menu_hard.html) | Baguette products |
| Bagel | [Artisan Bagels](https://nycbakerydirect.com/products/bagels-assorted) | Plain, poppy, sesame, and salt bagels |
| Pretzel | [King Soft Pretzel](https://www.gfifoods.com/1594-proppeller-king-soft-pretzel) | Pretzel rolls and pretzels |
| Sandwich loaf | [Homemade Sandwich Bread](https://vintagekitchennotes.com/white-sandwich-bread/) | Pan de Mie and white loaves |
| Whole wheat | [Organic Wholemeal](https://bakertom.co.uk/products/organic-100-wholemeal) | Whole Wheat |
| Dinner rolls | [Dinner Rolls](https://www.thebreadgal.com/collections/dinner-rolls) | Dinner Roll |
| Concha | [Mexican Conchas](https://successiblelife.com/es/receta-de-conchas-mexicanas/) | Conchas |
| Pan dulce assortment | [Mexican Pan Dulce](https://borderzine.com/2022/10/how-the-pan-dulce-supply-chain-shortage-made-me-appreciate-the-art-of-making-sweet-bread/) | Pan dulce products without a more specific image category |
| Cinnamon rolls | [Tray of Cinnamon Rolls](https://www.doublebatchbakery.com/product/tray-of-six-cinnamon-rolls-pre-order-/1963) | Roles de Canela |
| Potato bread | [Pan de Patata](https://bonviveur.com/es/recetas/pan-de-patata) | Potato Bread and Potato Roll |
| Ciabatta | [Sourdough Ciabatta](https://shop.sharon-bakery.com/products/a-package-of-4-soft-and-airy-sourdough-ciabbata-roles-br) | Ciabatta |

The distinct importer and product-name matching live in [scripts/catalog_sweep.php](../scripts/catalog_sweep.php). Some fallback images come from [LoremFlickr](https://loremflickr.com/) with product-specific bakery tags; direct-source repairs were used where the fallback result was visibly unrelated.
