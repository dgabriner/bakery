<?php
/**
 * Integrated ingredient requirements + batch planning helpers.
 *
 * Explodes finished-unit production quantities through dough-type baker's-%
 * formulas (same algebra as production.php). Does not mutate inventory,
 * recipes, production plans, or purchasing records.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/ingredient_units.php';
require_once __DIR__ . '/formula_structure.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/production_plan.php';


/**
 * English and Spanish fallbacks for planner keys that are not in lang/*.php yet.
 * The integrator adds the lang keys later. Until then locale=es must stay readable.
 *
 * @return array<string, array{en:string, es:string}>
 */
function bakery_ingredient_planner_fallbacks(): array
{
    return [
        'ingredient_planner.eyebrow' => ['en' => 'Production · materials planning', 'es' => 'Producción · planeación de materiales'],
        'ingredient_planner.lead' => ['en' => 'See what the bake list will use, what is reported on hand, and which ingredients may run short. Numbers are estimates. Nothing here changes stock.', 'es' => 'Vea lo que va a usar la lista de horneado, lo que hay reportado y qué ingredientes pueden faltar. Los números son un estimado. Esta pantalla no cambia el inventario.'],
        'ingredient_planner.link_production_center' => ['en' => 'Production Center', 'es' => 'Centro de producción'],
        'ingredient_planner.link_daily_production' => ['en' => 'Daily Production', 'es' => 'Producción diaria'],
        'ingredient_planner.link_ingredients' => ['en' => 'Ingredients', 'es' => 'Ingredientes'],
        'ingredient_planner.export_csv' => ['en' => 'Export CSV', 'es' => 'Exportar CSV'],
        'ingredient_planner.print' => ['en' => 'Print', 'es' => 'Imprimir'],
        'ingredient_planner.date_label' => ['en' => 'Bake / delivery date', 'es' => 'Fecha de horneado / entrega'],
        'ingredient_planner.date_label_short' => ['en' => 'Date', 'es' => 'Fecha'],
        'ingredient_planner.source_legend' => ['en' => 'Quantity source', 'es' => 'Fuente de cantidades'],
        'ingredient_planner.source_bake' => ['en' => 'What bakers will make', 'es' => 'Lo que van a hornear'],
        'ingredient_planner.source_bake_detail' => ['en' => 'What bakers will actually make for this date: the committed list if the day is committed, otherwise demand plus make-ahead. A pooled bake counts once.', 'es' => 'Lo que los panaderos van a hacer ese día: la lista confirmada si el día ya está confirmado; si no, la demanda más lo adelantado. Un horneado agrupado se cuenta una sola vez.'],
        'ingredient_planner.source_plan' => ['en' => 'Saved drafts (Production Center)', 'es' => 'Borradores guardados (Centro de producción)'],
        'ingredient_planner.source_plan_detail' => ['en' => 'Saved Production Center drafts for this date. These are not the baker sheet until the day is committed.', 'es' => 'Borradores guardados en el Centro de producción para esta fecha. No son la hoja del panadero hasta que se confirma el día.'],
        'ingredient_planner.source_demand' => ['en' => 'Demand (Daily Production source)', 'es' => 'Demanda (fuente de Producción diaria)'],
        'ingredient_planner.source_demand_detail' => ['en' => 'Per customer, dated orders replace standing for that date; other customers still contribute standing. Same merge as Daily Production.', 'es' => 'Por cliente, el pedido con fecha reemplaza el pedido fijo de ese día; los demás clientes siguen con el pedido fijo. Es la misma mezcla de Producción diaria.'],
        'ingredient_planner.source_to_produce' => ['en' => 'Still to produce (demand − finished-goods stock)', 'es' => 'Falta por producir (demanda − producto terminado)'],
        'ingredient_planner.source_to_produce_detail' => ['en' => 'Demand minus finished-goods available and loaded for the delivery date. Matches Product Distribution dough needs. Requires finished-goods inventory.', 'es' => 'Demanda menos producto terminado disponible y cargado para la fecha de entrega. Coincide con la masa de Distribución de producto. Requiere inventario de producto terminado.'],
        'ingredient_planner.calculate' => ['en' => 'Calculate', 'es' => 'Calcular'],
        'ingredient_planner.context' => ['en' => 'Planning context', 'es' => 'Contexto de planeación'],
        'ingredient_planner.demand_mode' => ['en' => 'Demand mode', 'es' => 'Modo de demanda'],
        'ingredient_planner.demand_mode_note' => ['en' => 'This is how orders were read for the date. The quantity source above is what the grams follow.', 'es' => 'Así se leyeron los pedidos de la fecha. La fuente de arriba es la que siguen los gramos.'],
        'ingredient_planner.demand_dated' => ['en' => 'Dated orders', 'es' => 'Pedidos con fecha'],
        'ingredient_planner.demand_merged' => ['en' => 'Dated orders and standing forecast', 'es' => 'Pedidos con fecha y pronóstico fijo'],
        'ingredient_planner.demand_standing' => ['en' => 'Standing forecast', 'es' => 'Pronóstico fijo'],
        'ingredient_planner.demand_none' => ['en' => 'No demand', 'es' => 'Sin demanda'],
        'ingredient_planner.vs_demand' => ['en' => 'Bake vs demand', 'es' => 'Horneado vs demanda'],
        'ingredient_planner.units' => ['en' => 'units', 'es' => 'piezas'],
        'ingredient_planner.bake_units' => ['en' => 'Bake', 'es' => 'Horneado'],
        'ingredient_planner.demand_units' => ['en' => 'Demand', 'es' => 'Demanda'],
        'ingredient_planner.stock' => ['en' => 'Ingredient stock', 'es' => 'Inventario de ingredientes'],
        'ingredient_planner.stock_some' => ['en' => 'Comparable for some rows', 'es' => 'Se puede comparar en algunas filas'],
        'ingredient_planner.stock_limited' => ['en' => 'Limited comparison', 'es' => 'Comparación limitada'],
        'ingredient_planner.totals' => ['en' => 'Totals', 'es' => 'Totales'],
        'ingredient_planner.products' => ['en' => 'Products', 'es' => 'Productos'],
        'ingredient_planner.finished_units' => ['en' => 'Finished units', 'es' => 'Piezas terminadas'],
        'ingredient_planner.total_dough' => ['en' => 'Total dough', 'es' => 'Masa total'],
        'ingredient_planner.ingredients' => ['en' => 'Ingredients', 'es' => 'Ingredientes'],
        'ingredient_planner.config_errors' => ['en' => 'Config errors', 'es' => 'Errores de configuración'],
        'ingredient_planner.horizon_title' => ['en' => 'Next 7 bake days', 'es' => 'Próximos 7 días de horneado'],
        'ingredient_planner.horizon_lead' => ['en' => 'Estimate only. Needed amounts follow the bake list. On hand is the reported quantity. Remaining after each day does not count a delivery that has not been recorded.', 'es' => 'Solo un estimado. Las cantidades siguen la lista de horneado. Lo disponible es la cantidad reportada. Lo que queda después de cada día no cuenta una entrega que aún no se registra.'],
        'ingredient_planner.horizon_empty' => ['en' => 'No bake-list ingredients in the next 7 days. Check Daily Production for these dates.', 'es' => 'No hay ingredientes de la lista de horneado en los próximos 7 días. Revise Producción diaria para estas fechas.'],
        'ingredient_planner.ingredient' => ['en' => 'Ingredient', 'es' => 'Ingrediente'],
        'ingredient_planner.on_hand' => ['en' => 'On hand', 'es' => 'Disponible'],
        'ingredient_planner.run_out' => ['en' => 'Run-out day', 'es' => 'Día en que se acaba'],
        'ingredient_planner.cant_compare' => ['en' => 'Can\'t compare', 'es' => 'No se puede comparar'],
        'ingredient_planner.cant_compare_unit' => ['en' => 'Can\'t compare: on hand is in :unit, and that unit has no honest conversion to grams.', 'es' => 'No se puede comparar: lo disponible está en :unit y esa unidad no se puede pasar a gramos con honestidad.'],
        'ingredient_planner.no_on_hand' => ['en' => 'No reported on-hand quantity', 'es' => 'No hay cantidad disponible reportada'],
        'ingredient_planner.no_on_hand_period' => ['en' => 'No reported on-hand quantity.', 'es' => 'No hay cantidad disponible reportada.'],
        'ingredient_planner.after_day' => ['en' => 'After', 'es' => 'Después'],
        'ingredient_planner.estimate' => ['en' => 'Estimate', 'es' => 'Estimado'],
        'ingredient_planner.covers_horizon' => ['en' => 'Covers these 7 days', 'es' => 'Alcanza estos 7 días'],
        'ingredient_planner.batches_title' => ['en' => 'Bake quantities and batches', 'es' => 'Cantidades de horneado y tandas'],
        'ingredient_planner.batches_lead' => ['en' => 'Pieces from the selected source, turned into dough grams with the formula piece weight. Whole batches are rounded up for reference only.', 'es' => 'Piezas de la fuente elegida, pasadas a gramos de masa con el peso de la fórmula. Las tandas enteras se redondean hacia arriba solo como referencia.'],
        'ingredient_planner.product' => ['en' => 'Product', 'es' => 'Producto'],
        'ingredient_planner.planned' => ['en' => 'Bake', 'es' => 'Horneado'],
        'ingredient_planner.demand' => ['en' => 'Demand', 'es' => 'Demanda'],
        'ingredient_planner.delta' => ['en' => 'Bake − demand', 'es' => 'Horneado − demanda'],
        'ingredient_planner.weight' => ['en' => 'Weight', 'es' => 'Peso'],
        'ingredient_planner.dough' => ['en' => 'Dough', 'es' => 'Masa'],
        'ingredient_planner.yield' => ['en' => 'Reference yield', 'es' => 'Rendimiento de referencia'],
        'ingredient_planner.batches' => ['en' => 'Theoretical batches', 'es' => 'Tandas teóricas'],
        'ingredient_planner.whole_batches' => ['en' => 'Suggested whole', 'es' => 'Tandas enteras sugeridas'],
        'ingredient_planner.status' => ['en' => 'Status', 'es' => 'Estado'],
        'ingredient_planner.units_per_batch' => ['en' => 'units/batch', 'es' => 'piezas/tanda'],
        'ingredient_planner.not_configured' => ['en' => 'Not configured', 'es' => 'Sin configurar'],
        'ingredient_planner.ok' => ['en' => 'OK', 'es' => 'Bien'],
        'ingredient_planner.fix_config' => ['en' => 'Fix config', 'es' => 'Corregir configuración'],
        'ingredient_planner.error' => ['en' => 'Error', 'es' => 'Error'],
        'ingredient_planner.requirements_title' => ['en' => 'Ingredient requirements', 'es' => 'Ingredientes necesarios'],
        'ingredient_planner.requirements_lead' => ['en' => 'Required totals from the selected quantity source. Shortage shows only when on hand can be compared to grams.', 'es' => 'Totales de la fuente elegida. El faltante solo aparece cuando lo disponible se puede comparar con gramos.'],
        'ingredient_planner.requirements_empty' => ['en' => 'No ingredient requirements for this date and source. Check configuration exceptions or choose another quantity source.', 'es' => 'No hay ingredientes necesarios para esta fecha y fuente. Revise las excepciones de configuración o elija otra fuente.'],
        'ingredient_planner.required' => ['en' => 'Required', 'es' => 'Necesario'],
        'ingredient_planner.on_hand_reported' => ['en' => 'Reported on hand', 'es' => 'Disponible reportado'],
        'ingredient_planner.shortage' => ['en' => 'Shortage / surplus', 'es' => 'Faltante / sobrante'],
        'ingredient_planner.suggested' => ['en' => 'Suggested purchase', 'es' => 'Compra sugerida'],
        'ingredient_planner.ordered_received' => ['en' => 'Ordered / received', 'es' => 'Pedido / recibido'],
        'ingredient_planner.sources' => ['en' => 'Sources', 'es' => 'Orígenes'],
        'ingredient_planner.vs_demand_short' => ['en' => 'vs demand', 'es' => 'vs demanda'],
        'ingredient_planner.covered' => ['en' => 'Covered', 'es' => 'Alcanza'],
        'ingredient_planner.update_ingredients' => ['en' => 'Update in Ingredients', 'es' => 'Actualizar en Ingredientes'],
        'ingredient_planner.purchase_title' => ['en' => 'Suggested purchase need', 'es' => 'Compra sugerida'],
        'ingredient_planner.purchase_lead' => ['en' => 'Recommendations only. Nothing is ordered automatically. Update ingredient counts in Ingredients after purchasing.', 'es' => 'Solo recomendaciones. No se pide nada solo. Actualice las cantidades en Ingredientes después de comprar.'],
        'ingredient_planner.shortage_only' => ['en' => 'Shortage', 'es' => 'Faltante'],
        'ingredient_planner.suggested_qty' => ['en' => 'Suggested quantity', 'es' => 'Cantidad sugerida'],
        'ingredient_planner.trace_title' => ['en' => 'Traceability', 'es' => 'De dónde sale'],
        'ingredient_planner.trace_lead' => ['en' => 'Open an ingredient to see the products that use it, and the dough totals.', 'es' => 'Abra un ingrediente para ver los productos que lo usan y los totales de masa.'],
        'ingredient_planner.batches_word' => ['en' => 'batches', 'es' => 'tandas'],
        'ingredient_planner.suggest' => ['en' => 'suggest', 'es' => 'sugerir'],
        'ingredient_planner.planned_word' => ['en' => 'planned', 'es' => 'planeado'],
        'ingredient_planner.edit_formula' => ['en' => 'Edit formula', 'es' => 'Editar fórmula'],
        'ingredient_planner.set_batch' => ['en' => 'Set batch reference', 'es' => 'Definir tanda de referencia'],
        'ingredient_planner.required_word' => ['en' => 'required', 'es' => 'necesario'],
        'ingredient_planner.exceptions_title' => ['en' => 'Configuration exceptions', 'es' => 'Excepciones de configuración'],
        'ingredient_planner.exceptions_lead' => ['en' => 'Products and dough types that could not be fully exploded. Nothing with planned production disappears silently.', 'es' => 'Productos y masas que no se pudieron calcular completos. Nada con producción planeada desaparece en silencio.'],
        'ingredient_planner.exceptions_none' => ['en' => 'No configuration gaps for products included in this calculation.', 'es' => 'No hay huecos de configuración en los productos de este cálculo.'],
        'ingredient_planner.errors' => ['en' => 'Errors', 'es' => 'Errores'],
        'ingredient_planner.info' => ['en' => 'Informational', 'es' => 'Informativo'],
        'ingredient_planner.method_title' => ['en' => 'How this is calculated', 'es' => 'Cómo se calcula'],
        'ingredient_planner.read_only' => ['en' => 'Read-only: does not deduct stock, create purchase orders, or alter production plans.', 'es' => 'Solo lectura: no descuenta inventario, no crea órdenes de compra y no cambia planes de producción.'],
        'ingredient_planner.showing_exceptions' => ['en' => 'Showing configuration exceptions', 'es' => 'Mostrando excepciones de configuración'],
        'ingredient_planner.note_saved' => ['en' => 'Purchase note saved.', 'es' => 'Nota de compra guardada.'],
        'ingredient_planner.note_failed' => ['en' => 'Could not save purchase note.', 'es' => 'No se pudo guardar la nota de compra.'],
        'ingredient_planner.ordered' => ['en' => 'Ordered', 'es' => 'Pedido'],
        'ingredient_planner.received' => ['en' => 'Received', 'es' => 'Recibido'],
        'ingredient_planner.note_ph' => ['en' => 'Note', 'es' => 'Nota'],
        'ingredient_planner.csv_ingredient' => ['en' => 'Ingredient', 'es' => 'Ingrediente'],
        'ingredient_planner.csv_required_g' => ['en' => 'Required (g)', 'es' => 'Necesario (g)'],
        'ingredient_planner.csv_required_kg' => ['en' => 'Required (kg)', 'es' => 'Necesario (kg)'],
        'ingredient_planner.csv_demand_g' => ['en' => 'Demand (g)', 'es' => 'Demanda (g)'],
        'ingredient_planner.csv_on_hand' => ['en' => 'On Hand', 'es' => 'Disponible'],
        'ingredient_planner.csv_shortage' => ['en' => 'Shortage', 'es' => 'Faltante'],
        'ingredient_planner.csv_suggested' => ['en' => 'Suggested purchase', 'es' => 'Compra sugerida'],
        'ingredient_planner.csv_source' => ['en' => 'Quantity source', 'es' => 'Fuente de cantidades'],
        'ingredient_planner.csv_date' => ['en' => 'Planning date', 'es' => 'Fecha de planeación'],
        'ingredient_planner.detail_demand_merged' => ['en' => 'Per-customer merge of dated orders and standing forecast for :date.', 'es' => 'Mezcla por cliente de pedidos con fecha y pronóstico fijo para :date.'],
        'ingredient_planner.detail_demand_dated' => ['en' => 'Dated daily orders for :date (every customer on this day has a dated order).', 'es' => 'Pedidos diarios con fecha para :date (todos los clientes de este día tienen pedido con fecha).'],
        'ingredient_planner.detail_demand_standing' => ['en' => 'No daily orders for :date. Standing forecast for weekday :weekday.', 'es' => 'No hay pedidos diarios para :date. Pronóstico de pedidos fijos para el día :weekday.'],
        'ingredient_planner.note_standing_in_use' => ['en' => 'Standing forecast is in use because no dated daily-order lines exist for this day.', 'es' => 'El pronóstico fijo está en uso porque no hay líneas de pedido con fecha para este día.'],
        'ingredient_planner.error_no_finished_goods' => ['en' => 'Finished-goods inventory is not available, so “Still to produce” cannot be calculated. Choose the bake list or Demand, or install finished-goods inventory migrations.', 'es' => 'El inventario de producto terminado no está disponible, así que no se puede calcular “Falta por producir”. Elija la lista de horneado o Demanda.'],
        'ingredient_planner.detail_to_produce_merged' => ['en' => 'Per-customer merged demand minus finished-goods available and loaded on :date.', 'es' => 'Demanda mezclada por cliente menos producto terminado disponible y cargado el :date.'],
        'ingredient_planner.detail_to_produce_dated' => ['en' => 'Demand from dated orders minus finished-goods available and loaded on :date.', 'es' => 'Demanda de pedidos con fecha menos producto terminado disponible y cargado el :date.'],
        'ingredient_planner.detail_to_produce_standing' => ['en' => 'Demand from standing forecast minus finished-goods available and loaded on :date.', 'es' => 'Demanda del pronóstico fijo menos producto terminado disponible y cargado el :date.'],
        'ingredient_planner.note_standing_demand_base' => ['en' => 'Standing forecast is the demand base because no dated daily-order lines exist for this day.', 'es' => 'El pronóstico fijo es la base de demanda porque no hay líneas de pedido con fecha para este día.'],
        'ingredient_planner.error_no_saved_plans' => ['en' => 'Saved production plans are not available (production_plan_items missing). Choose Demand or Still to produce.', 'es' => 'Los borradores guardados no están disponibles. Elija Demanda o Falta por producir.'],
        'ingredient_planner.detail_plan' => ['en' => 'Saved planned quantities from Production Center for :date.', 'es' => 'Cantidades guardadas del Centro de producción para :date.'],
        'ingredient_planner.detail_bake_committed' => ['en' => 'Committed bake list for :date. Make-ahead quantities stay on the day bakers actually bake them.', 'es' => 'Lista de horneado confirmada para :date. Las cantidades adelantadas se quedan en el día en que se hornean.'],
        'ingredient_planner.detail_bake_open' => ['en' => 'Bake list for :date from demand plus make-ahead. A pooled bake counts on the first covered day only.', 'es' => 'Lista de horneado para :date a partir de la demanda más lo adelantado. Un horneado agrupado se cuenta solo el primer día cubierto.'],
        'ingredient_planner.note_demand_without_plan_one' => ['en' => '1 product has demand for this day but no saved production plan. It is excluded from plan-based requirements.', 'es' => '1 producto tiene demanda este día pero no tiene plan guardado. Queda fuera del cálculo por borradores.'],
        'ingredient_planner.note_demand_without_plan_many' => ['en' => ':count products have demand for this day but no saved production plan. They are excluded from plan-based requirements.', 'es' => ':count productos tienen demanda este día pero no tienen plan guardado. Quedan fuera del cálculo por borradores.'],
        'ingredient_planner.note_plan_empty' => ['en' => 'No saved production plan quantities for this date. Save targets in Production Center, or switch to Demand to preview from orders/forecast.', 'es' => 'No hay cantidades guardadas para esta fecha. Guarde metas en el Centro de producción, o cambie a Demanda para ver pedidos o pronóstico.'],
        'ingredient_planner.note_nothing_to_produce' => ['en' => 'Nothing left to produce for this date (demand covered by finished-goods stock, or no demand).', 'es' => 'No queda nada por producir para esta fecha (la demanda ya está cubierta con producto terminado, o no hay demanda).'],
        'ingredient_planner.note_plan_dated' => ['en' => 'Demand for this date includes dated orders. Ingredient requirements follow the saved drafts, not standing forecast alone.', 'es' => 'La demanda de esta fecha incluye pedidos con fecha. Los ingredientes siguen los borradores guardados, no solo el pronóstico fijo.'],
        'ingredient_planner.note_bake_empty' => ['en' => 'The bake list has nothing to make for this date. Check Daily Production, or switch to Demand to preview from orders.', 'es' => 'La lista de horneado no tiene nada que hacer para esta fecha. Revise Producción diaria, o cambie a Demanda para ver los pedidos.'],
        'ingredient_planner.on_hand_note' => ['en' => 'On hand is the reported catalogue quantity. Mass units and named liquids (gallon, litre, quart) convert to grams. Other units show “can’t compare”. Stock is not written by this screen.', 'es' => 'Lo disponible es la cantidad reportada. Las unidades de masa y los líquidos con nombre (galón, litro, cuarto) se pasan a gramos. Otras unidades muestran “no se puede comparar”. Esta pantalla no escribe inventario.'],
        'ingredient_planner.on_hand_note_missing' => ['en' => 'Ingredient inventory columns are not installed. Requirements only, no on-hand comparison.', 'es' => 'Las columnas de inventario de ingredientes no están instaladas. Solo se muestran necesidades, sin comparar lo disponible.'],
        'ingredient_planner.yield_note' => ['en' => 'Grams per piece come from bakery_formula_product_piece_grams. Totals are bake-list pieces times those grams.', 'es' => 'Los gramos por pieza salen de bakery_formula_product_piece_grams. Los totales son las piezas de la lista de horneado por esos gramos.'],
        'ingredient_planner.batch_note' => ['en' => 'When standard_batch_dough_grams is set on a dough type, theoretical batches = dough_grams ÷ batch reference. Suggested whole batches = ceil(theoretical) and do not change the production plan.', 'es' => 'Cuando una masa tiene standard_batch_dough_grams, las tandas teóricas = gramos de masa ÷ referencia de tanda. Las tandas enteras sugeridas = techo(teóricas) y no cambian el plan de producción.'],
        'ingredient_planner.batch_note_missing' => ['en' => 'Batch reference column is not installed. Only continuous dough grams are shown. Run migration 023 to enable batch planning.', 'es' => 'La columna de referencia de tanda no está instalada. Solo se muestran gramos de masa continuos.'],
        'ingredient_planner.unit_note' => ['en' => 'Formula requirements are grams. Milk, oil, and other named liquids in gallons, litres, or quarts convert with the baker densities. A liquid with no density shows “can’t compare”.', 'es' => 'Las necesidades de fórmula están en gramos. La leche, el aceite y otros líquidos con nombre en galones, litros o cuartos se convierten con las densidades del panadero. Un líquido sin densidad muestra “no se puede comparar”.'],
        'ingredient_planner.stock_formula_note' => ['en' => 'When comparable: shortage_grams = max(0, required_grams − on_hand_grams). Suggested purchase rounds shortage up to package_size when configured. Horizon run-out days are estimates only.', 'es' => 'Cuando se puede comparar: faltante_g = max(0, necesario_g − disponible_g). La compra sugerida redondea el faltante al tamaño de paquete si está configurado. Los días en que se acaba el horizonte son solo un estimado.'],
        'ingredient_planner.purchase_note_only' => ['en' => 'Recommendation only. Does not create a purchase order.', 'es' => 'Solo una recomendación. No crea una orden de compra.'],
        'ingredient_planner.stock_unlinked' => ['en' => 'Shortage not calculated. Ingredient stock is manual and not consumption-linked.', 'es' => 'No se calculó el faltante. El inventario de ingredientes es manual y no está ligado al consumo.'],
        'ingredient_planner.unit_unknown' => ['en' => 'unknown', 'es' => 'desconocida'],
        'ingredient_planner.dough_number' => ['en' => 'Dough #:id', 'es' => 'Masa #:id'],
        'ingredient_planner.ex_no_formula_mapping' => ['en' => ':product: no dough type assigned (no formula mapping).', 'es' => ':product: no tiene masa asignada (no hay fórmula).'],
        'ingredient_planner.ex_missing_weight' => ['en' => ':product: missing or zero weight_grams. Finished units cannot be converted to dough weight.', 'es' => ':product: falta el peso o es cero. Las piezas terminadas no se pueden pasar a peso de masa.'],
        'ingredient_planner.ex_no_formula' => ['en' => ':product: dough type “:dough” has no formula ingredients.', 'es' => ':product: la masa “:dough” no tiene ingredientes de fórmula.'],
        'ingredient_planner.ex_invalid_percentage' => ['en' => ':product: formula for “:dough” has an invalid ingredient percentage.', 'es' => ':product: la fórmula de “:dough” tiene un porcentaje de ingrediente no válido.'],
        'ingredient_planner.ex_zero_percentage' => ['en' => ':product: formula for “:dough” has zero total baker’s percentage (cannot invert to flour base).', 'es' => ':product: la fórmula de “:dough” tiene porcentaje total de panadero en cero (no se puede invertir a base de harina).'],
        'ingredient_planner.ex_no_batch_reference' => ['en' => ':dough: no standard_batch_dough_grams configured. Dough batches shown as continuous grams only.', 'es' => ':dough: no tiene standard_batch_dough_grams. Las tandas de masa se muestran solo como gramos continuos.'],
        'ingredient_planner.ex_missing_unit' => ['en' => ':ingredient: ingredient has no catalogue unit (formula still calculated in grams).', 'es' => ':ingredient: el ingrediente no tiene unidad de catálogo (la fórmula igual se calcula en gramos).'],
        'ingredient_planner.ex_missing_product' => ['en' => 'Bake list product #:id is missing from the catalogue.', 'es' => 'El producto #:id de la lista de horneado no está en el catálogo.'],
        'ingredient_planner.ex_cannot_explode' => ['en' => ':product cannot be exploded into ingredient grams.', 'es' => ':product no se puede pasar a gramos de ingredientes.'],
        'ingredient_planner.ex_no_formula_ingredients' => ['en' => ':product has no formula ingredients.', 'es' => ':product no tiene ingredientes de fórmula.'],
        'ingredient_planner.missing_formula_one' => ['en' => '1 piece of :product has no formula', 'es' => '1 pieza de :product no tiene fórmula'],
        'ingredient_planner.missing_formula_many' => ['en' => ':count pieces of :product have no formula', 'es' => ':count piezas de :product no tienen fórmula'],
        'ingredient_planner.for_delivery' => ['en' => 'for :day delivery', 'es' => 'para entrega del :day'],
        'ingredient_planner.run_out_delivery' => ['en' => 'Delivery date', 'es' => 'Fecha de entrega'],
        'ingredient_planner.ex_unlinked_ingredient' => ['en' => ':product has a formula line with no ingredient.', 'es' => ':product tiene una línea de fórmula sin ingrediente.'],
    ];
}


/**
 * Pick the fallback sentence for the active locale.
 *
 * @param array<string, scalar> $params
 */
function bakery_ingredient_planner_fallback_for_locale(string $key, string $englishFallback, array $params = []): string
{
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    $fallbacks = bakery_ingredient_planner_fallbacks();
    $text = $englishFallback;
    if (isset($fallbacks[$key])) {
        if ($locale === 'es' && ($fallbacks[$key]['es'] ?? '') !== '') {
            $text = $fallbacks[$key]['es'];
        } elseif (($fallbacks[$key]['en'] ?? '') !== '' && $englishFallback === '') {
            $text = $fallbacks[$key]['en'];
        }
    }
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token !== '') {
            $text = str_replace(':' . $token, (string)$value, $text);
        }
    }
    return $text;
}

/**
 * Translate a planner key. Until the integrator adds the key, show the locale fallback.
 *
 * @param array<string, scalar> $params
 */
function bakery_ingredient_planner_text(string $key, string $fallback, array $params = []): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== $key) {
            return $text;
        }
    }
    return bakery_ingredient_planner_fallback_for_locale($key, $fallback, $params);
}

/**
 * Planner sentence from the fallback catalog, using the active locale.
 *
 * @param array<string, scalar> $params
 */
function bakery_ingredient_planner_copy(string $key, array $params = []): string
{
    $fallbacks = bakery_ingredient_planner_fallbacks();
    $english = $fallbacks[$key]['en'] ?? $key;
    return bakery_ingredient_planner_text($key, $english, $params);
}


/**
 * Request cache for bakery_production_bake_list. The planner page reads the
 * selected date once, then the 7-day horizon reuses that same list.
 *
 * @return array<string, mixed>
 */
function &bakery_ingredient_bake_list_cache(): array
{
    static $cache = [];
    return $cache;
}

function bakery_ingredient_bake_list_forget(): void
{
    $cache = &bakery_ingredient_bake_list_cache();
    $cache = [];
}

function bakery_ingredient_cached_bake_list(PDO $db, string $date): array
{
    $cache = &bakery_ingredient_bake_list_cache();
    $key = spl_object_id($db) . ':' . $date;
    if (!isset($cache[$key])) {
        $cache[$key] = bakery_production_bake_list($db, $date);
    }
    return $cache[$key];
}

/**
 * Short weekday plus day number, for example "Wed 23" or "mié 23".
 */
function bakery_ingredient_planner_day_label(string $date): string
{
    $ts = strtotime($date . ' 12:00:00');
    if ($ts === false) {
        return $date;
    }
    $dow = (int)date('N', $ts);
    $names = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $name = (string)($names[$dow] ?? date('D', $ts));
    return $name . ' ' . date('j', $ts);
}

/**
 * Supported quantity sources for the planner. Never switch silently in the UI.
 *
 * @return array<string, array{label_key:string, detail_key:string}>
 */
function bakery_ingredient_requirements_sources(): array
{
    return [
        'bake' => [
            'label_key' => 'ingredient_planner.source_bake',
            'detail_key' => 'ingredient_planner.source_bake_detail',
        ],
        'plan' => [
            'label_key' => 'ingredient_planner.source_plan',
            'detail_key' => 'ingredient_planner.source_plan_detail',
        ],
        'demand' => [
            'label_key' => 'ingredient_planner.source_demand',
            'detail_key' => 'ingredient_planner.source_demand_detail',
        ],
        'to_produce' => [
            'label_key' => 'ingredient_planner.source_to_produce',
            'detail_key' => 'ingredient_planner.source_to_produce_detail',
        ],
    ];
}

/**
 * Plain label for the operating-demand mix. Modes are dated, merged, standing, none.
 */
function bakery_ingredient_requirements_demand_mode_label(string $mode): string
{
    $mode = strtolower(trim($mode));
    $keys = [
        'dated' => 'ingredient_planner.demand_dated',
        'merged' => 'ingredient_planner.demand_merged',
        'standing' => 'ingredient_planner.demand_standing',
        'none' => 'ingredient_planner.demand_none',
        'daily_orders' => 'ingredient_planner.demand_dated',
    ];
    $key = $keys[$mode] ?? 'ingredient_planner.demand_standing';
    return bakery_ingredient_planner_copy($key);
}

/**
 * Whether migration 021 batch reference column exists on dough_types.
 */
function bakery_ingredient_batch_reference_ready(PDO $db): bool
{
    if (!table_exists($db, 'dough_types')) {
        return false;
    }
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?'
    );
    $stmt->execute(['dough_types', 'standard_batch_dough_grams']);
    $ready = (int)$stmt->fetchColumn() === 1;
    return $ready;
}

/**
 * Normalize planner date (Y-m-d). Defaults to tomorrow (bake for next delivery day).
 */
function bakery_ingredient_requirements_resolve_date(?string $input): string
{
    $default = date('Y-m-d', strtotime('+1 day'));
    if ($input === null || $input === '') {
        return $default;
    }
    $input = trim($input);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
        return $default;
    }
    if (function_exists('bakery_inventory_validate_date')) {
        try {
            return bakery_inventory_validate_date($input);
        } catch (Throwable $e) {
            return $default;
        }
    }
    return strtotime($input) !== false ? $input : $default;
}

/**
 * Normalize quantity source key. Default is what bakers will make.
 */
function bakery_ingredient_requirements_resolve_source(?string $source): string
{
    $sources = bakery_ingredient_requirements_sources();
    $source = strtolower(trim((string)$source));
    return isset($sources[$source]) ? $source : 'bake';
}

/**
 * Whether any positive daily-order lines exist for the date (committed demand day).
 */
function bakery_ingredient_requirements_has_daily_orders(PDO $db, string $date): bool
{
    if (!table_exists($db, 'daily_orders') || !table_exists($db, 'daily_order_items')) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT 1
         FROM daily_order_items doi
         JOIN daily_orders do ON doi.daily_order_id = do.id
         WHERE do.order_date = ? AND doi.quantity > 0'
        . bakery_order_goods_only_sql($db, 'doi') . '
         LIMIT 1'
    );
    $stmt->execute([$date]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Compute batch metadata for a product row.
 *
 * @return array<string, mixed>
 */
/**
 * Staff-entered pieces_per_batch replaces the grams/weight yield. Blank leaves it.
 *
 * @param array<string, mixed> $info
 * @return array<string, mixed>
 */
function bakery_ingredient_requirements_apply_piece_yield(array $info, ?float $piecesPerBatch, int $quantity): array
{
    if ($piecesPerBatch === null || $piecesPerBatch <= 0) {
        return $info;
    }
    if (($info['batch_size_mode'] ?? null) === 'pieces') {
        return $info;
    }
    if ($info['reference_yield_units'] === null) {
        return $info;
    }
    $info['pieces_per_batch'] = $piecesPerBatch;
    $info['reference_yield_units'] = $piecesPerBatch;
    if ($quantity > 0) {
        $info['theoretical_product_batches'] = $quantity / $piecesPerBatch;
        $info['suggested_whole_product_batches'] = (int) ceil($info['theoretical_product_batches']);
    }
    return $info;
}

function bakery_ingredient_requirements_product_batches(
    int $quantity,
    int $weightGrams,
    float $doughGrams,
    ?float $standardBatchDoughGrams,
    ?array $formulaStructure = null
): array {
    $piecesPerBatch = null;
    if (is_array($formulaStructure) && function_exists('bakery_formula_positive_or_null')) {
        $piecesPerBatch = bakery_formula_positive_or_null($formulaStructure['pieces_per_batch'] ?? null);
    }
    $info = [
        'standard_batch_dough_grams' => $standardBatchDoughGrams,
        'pieces_per_batch' => $piecesPerBatch,
        'batch_reference_configured' => $standardBatchDoughGrams !== null && $standardBatchDoughGrams > 0,
        'reference_yield_units' => null,
        'theoretical_dough_batches' => null,
        'suggested_whole_dough_batches' => null,
        'theoretical_product_batches' => null,
        'suggested_whole_product_batches' => null,
    ];

    $override = bakery_formula_batch_override($formulaStructure, $standardBatchDoughGrams, $weightGrams);
    if ($override !== null) {
        $reference = $override['reference'];
        $info['batch_reference_configured'] = true;
        $info['batch_multiplier'] = $override['structure']['batch_multiplier'];
        $info['batch_size_mode'] = $reference['mode'];
        $info['effective_batch_dough_grams'] = $reference['grams'];
        if ($reference['mode'] === 'pieces' && $reference['pieces'] !== null && $reference['pieces'] > 0) {
            $info['reference_yield_units'] = (float) $reference['pieces'];
            $info['theoretical_product_batches'] = $quantity / (float) $reference['pieces'];
            $info['suggested_whole_product_batches'] = (int) ceil($info['theoretical_product_batches']);
            if ($reference['grams'] !== null && $reference['grams'] > 0 && $weightGrams > 0) {
                $info['theoretical_dough_batches'] = $doughGrams / (float) $reference['grams'];
            } else {
                $info['theoretical_dough_batches'] = $info['theoretical_product_batches'];
            }
            $info['suggested_whole_dough_batches'] = (int) ceil((float) $info['theoretical_dough_batches']);
            return $info;
        }
        if ($reference['grams'] !== null && $reference['grams'] > 0 && $weightGrams > 0) {
            $batchRef = (float) $reference['grams'];
            $info['reference_yield_units'] = $batchRef / $weightGrams;
            $info['theoretical_dough_batches'] = $doughGrams / $batchRef;
            $info['suggested_whole_dough_batches'] = (int) ceil($info['theoretical_dough_batches']);
            $info['theoretical_product_batches'] = $quantity / $info['reference_yield_units'];
            $info['suggested_whole_product_batches'] = (int) ceil($info['theoretical_product_batches']);
            return bakery_ingredient_requirements_apply_piece_yield($info, $piecesPerBatch, $quantity);
        }
    }

    if (!$info['batch_reference_configured'] || $weightGrams <= 0) {
        return $info;
    }

    $batchRef = (float)$standardBatchDoughGrams;
    $theoreticalDough = $doughGrams / $batchRef;
    $yieldUnits = $batchRef / $weightGrams;
    $theoreticalProduct = $quantity / $yieldUnits;

    $info['reference_yield_units'] = $yieldUnits;
    $info['theoretical_dough_batches'] = $theoreticalDough;
    $info['suggested_whole_dough_batches'] = (int)ceil($theoreticalDough);
    $info['theoretical_product_batches'] = $theoreticalProduct;
    $info['suggested_whole_product_batches'] = (int)ceil($theoreticalProduct);

    return bakery_ingredient_requirements_apply_piece_yield($info, $piecesPerBatch, $quantity);
}

/**
 * Load finished-unit quantities per product for the chosen source.
 *
 * @return array{
 *   products: list<array<string,mixed>>,
 *   demand_mode: string,
 *   source_label: string,
 *   source_detail: string,
 *   notes: list<string>,
 *   error: ?string
 * }
 */
function bakery_ingredient_requirements_load_products(PDO $db, string $date, string $source): array
{
    $sources = bakery_ingredient_requirements_sources();
    $source = bakery_ingredient_requirements_resolve_source($source);
    $weekday = bakery_standing_day_from_date($date);
    $hasDaily = bakery_ingredient_requirements_has_daily_orders($db, $date);
    $inventoryReady = function_exists('bakery_inventory_ready') && bakery_inventory_ready($db);
    $planReady = table_exists($db, 'production_plan_items');
    $batchReady = bakery_ingredient_batch_reference_ready($db);
    $notes = [];
    $error = null;

    $demandMode = 'standing';
    $sourceMeta = $sources[$source];
    $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.source_' . $source . '_detail');
    $bakeByProduct = [];
    $bakeCommitted = false;

    require_once __DIR__ . '/demand_review.php';
    $operatingDemand = bakery_operating_demand_by_product($db, $date);
    $hasDaily = !empty($operatingDemand['has_daily']);
    $demandMode = (string)($operatingDemand['mix']['mode'] ?? ($hasDaily ? 'dated' : 'standing'));

    $weekdayLabel = (string)$weekday;
    if (function_exists('bakery_day_names')) {
        $dayNames = bakery_day_names(false);
        $weekdayLabel = (string)($dayNames[(int)$weekday] ?? $weekday);
    }

    if ($source === 'demand') {
        if ($demandMode === 'merged') {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_demand_merged', ['date' => $date]);
        } elseif ($demandMode === 'dated') {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_demand_dated', ['date' => $date]);
        } else {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_demand_standing', ['date' => $date, 'weekday' => $weekdayLabel]);
            $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_standing_in_use');
        }
    } elseif ($source === 'to_produce') {
        if (!$inventoryReady) {
            return [
                'products' => [],
                'demand_mode' => $demandMode,
                'source_label' => bakery_ingredient_planner_copy('ingredient_planner.source_' . $source),
                'source_detail' => bakery_ingredient_planner_copy('ingredient_planner.source_' . $source . '_detail'),
                'notes' => [],
                'error' => bakery_ingredient_planner_copy('ingredient_planner.error_no_finished_goods'),
            ];
        }
        if ($demandMode === 'merged') {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_to_produce_merged', ['date' => $date]);
        } elseif ($demandMode === 'dated') {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_to_produce_dated', ['date' => $date]);
        } else {
            $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_to_produce_standing', ['date' => $date]);
        }
        if ($demandMode === 'standing') {
            $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_standing_demand_base');
        }
    } elseif ($source === 'plan') {
        if (!$planReady) {
            return [
                'products' => [],
                'demand_mode' => $demandMode,
                'source_label' => bakery_ingredient_planner_copy('ingredient_planner.source_' . $source),
                'source_detail' => bakery_ingredient_planner_copy('ingredient_planner.source_' . $source . '_detail'),
                'notes' => [],
                'error' => bakery_ingredient_planner_copy('ingredient_planner.error_no_saved_plans'),
            ];
        }
        $sourceDetail = bakery_ingredient_planner_copy('ingredient_planner.detail_plan', ['date' => $date]);
    } elseif ($source === 'bake') {
        $bakeList = bakery_ingredient_cached_bake_list($db, $date);
        $bakeCommitted = !empty($bakeList['committed']);
        foreach ($bakeList['items'] as $item) {
            $bakeByProduct[(int)$item['product_id']] = (int)($item['bake_quantity'] ?? 0);
        }
        $sourceDetail = $bakeCommitted
            ? bakery_ingredient_planner_copy('ingredient_planner.detail_bake_committed', ['date' => $date])
            : bakery_ingredient_planner_copy('ingredient_planner.detail_bake_open', ['date' => $date]);
    }

    $batchSelect = $batchReady
        ? 'dt.standard_batch_dough_grams'
        : 'NULL AS standard_batch_dough_grams';
    $inventorySelect = $inventoryReady
        ? 'COALESCE(inv.available_quantity, 0) AS available_quantity,
           COALESCE(inv.loaded_quantity, 0) AS loaded_quantity,
           COALESCE(inv.produced_quantity, 0) AS produced_quantity'
        : '0 AS available_quantity, 0 AS loaded_quantity, 0 AS produced_quantity';
    $inventoryJoin = $inventoryReady
        ? 'LEFT JOIN product_inventory_days inv
               ON inv.product_id = p.id AND inv.delivery_date = ?'
        : '';
    $planSelect = $planReady
        ? 'COALESCE(plan.planned_quantity, 0) AS planned_quantity,
           CASE WHEN plan.planned_quantity IS NULL THEN 0 ELSE 1 END AS has_saved_plan'
        : '0 AS planned_quantity, 0 AS has_saved_plan';
    $planJoin = $planReady
        ? 'LEFT JOIN production_plan_items plan
               ON plan.product_id = p.id AND plan.delivery_date = ?'
        : '';
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');

    $sql = "
        SELECT p.id AS product_id,
               p.name AS product_name,
               p.weight_grams,
               p.dough_type_id,
               dt.name AS dough_type_name,
               {$batchSelect},
               pl.name AS product_line_name,
               COALESCE(standing.quantity, 0) AS standing_quantity,
               COALESCE(actual.quantity, 0) AS actual_quantity,
               {$planSelect},
               {$inventorySelect}
        FROM products p
        LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
        LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
        LEFT JOIN (
            SELECT product_id, SUM(quantity) AS quantity
            FROM standing_orders
            WHERE CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END = ?
            GROUP BY product_id
        ) standing ON standing.product_id = p.id
        LEFT JOIN (
            SELECT doi.product_id, SUM(doi.quantity) AS quantity
            FROM daily_order_items doi
            JOIN daily_orders do ON do.id = doi.daily_order_id
            WHERE do.order_date = ?{$goodsSql}
            GROUP BY doi.product_id
        ) actual ON actual.product_id = p.id
        {$planJoin}
        {$inventoryJoin}
        ORDER BY COALESCE(pl.sort_order, 999), pl.name, dt.name, p.name
    ";

    $params = [$weekday, $date];
    if ($planReady) {
        $params[] = $date;
    }
    if ($inventoryReady) {
        $params[] = $date;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $products = [];
    $demandWithoutPlan = 0;
    $planWithoutRows = 0;

    foreach ($rows as $row) {
        $pid = (int)$row['product_id'];
        $demandQty = isset($operatingDemand['by_product'][$pid])
            ? (int)$operatingDemand['by_product'][$pid]
            : (int)($hasDaily ? $row['actual_quantity'] : $row['standing_quantity']);
        $stock = (int)$row['available_quantity'] + (int)$row['loaded_quantity'];
        $planned = (int)$row['planned_quantity'];
        $hasSavedPlan = (int)($row['has_saved_plan'] ?? 0) === 1;
        $toProduce = max(0, $demandQty - $stock);
        $standardBatch = $row['standard_batch_dough_grams'] !== null
            ? (float)$row['standard_batch_dough_grams']
            : null;

        if ($source === 'demand') {
            $qty = $demandQty;
            $qtyLabel = (string)($operatingDemand['sources'][$pid] ?? $demandMode);
        } elseif ($source === 'to_produce') {
            $qty = $toProduce;
            $qtyLabel = 'to_produce';
            if ($qty <= 0 && $demandQty <= 0 && $stock <= 0 && (int)$row['produced_quantity'] <= 0) {
                continue;
            }
        } elseif ($source === 'bake') {
            $qty = (int)($bakeByProduct[$pid] ?? 0);
            $qtyLabel = $bakeCommitted ? 'committed_plan' : 'bake_list';
            if ($qty <= 0) {
                continue;
            }
        } else {
            $qty = $planned;
            $qtyLabel = 'production_plan';
            if ($demandQty > 0 && !$hasSavedPlan) {
                $demandWithoutPlan++;
            }
            if ($qty <= 0) {
                continue;
            }
        }

        if ($source !== 'to_produce' && $qty <= 0) {
            continue;
        }
        if ($source === 'to_produce' && $qty <= 0) {
            continue;
        }

        $weight = $row['weight_grams'] !== null ? (int)$row['weight_grams'] : null;
        $doughGrams = ($weight !== null && $weight > 0) ? ($qty * $weight) : 0.0;
        $batchInfo = bakery_ingredient_requirements_product_batches(
            $qty,
            $weight ?? 0,
            $doughGrams,
            $standardBatch
        );

        $products[] = [
            'product_id' => (int)$row['product_id'],
            'product_name' => (string)$row['product_name'],
            'weight_grams' => $weight,
            'dough_type_id' => $row['dough_type_id'] !== null ? (int)$row['dough_type_id'] : null,
            'dough_type_name' => $row['dough_type_name'] !== null ? (string)$row['dough_type_name'] : null,
            'standard_batch_dough_grams' => $standardBatch,
            'product_line_name' => $row['product_line_name'] !== null ? (string)$row['product_line_name'] : null,
            'quantity' => (int)$qty,
            'quantity_basis' => $qtyLabel,
            'demand_quantity' => $demandQty,
            'planned_quantity' => $planned,
            'has_saved_plan' => $hasSavedPlan,
            'stock_quantity' => $stock,
            'to_produce_quantity' => $toProduce,
            'plan_vs_demand_delta' => $qty - $demandQty,
            'dough_grams' => $doughGrams,
            'batches' => $batchInfo,
        ];
    }

    $products = bakery_formula_structure_attach_products($db, $products);

    if ($source === 'plan') {
        if ($demandWithoutPlan > 0) {
            $notes[] = $demandWithoutPlan === 1
                ? bakery_ingredient_planner_copy('ingredient_planner.note_demand_without_plan_one')
                : bakery_ingredient_planner_copy('ingredient_planner.note_demand_without_plan_many', ['count' => $demandWithoutPlan]);
        }
        if (empty($products)) {
            $planWithoutRows = 1;
            $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_plan_empty');
        }
    }

    if ($source === 'to_produce' && empty($products)) {
        $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_nothing_to_produce');
    }

    if ($source === 'plan' && $demandMode !== 'standing') {
        $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_plan_dated');
    }
    if ($source === 'bake' && empty($products)) {
        $notes[] = bakery_ingredient_planner_copy('ingredient_planner.note_bake_empty');
    }

    return [
        'products' => $products,
        'demand_mode' => $demandMode,
        'source_label' => bakery_ingredient_planner_copy('ingredient_planner.source_' . $source),
        'source_detail' => $sourceDetail,
        'notes' => $notes,
        'error' => $error,
        'plan_empty' => $source === 'plan' && empty($products),
    ];
}

/**
 * Load formula ingredient rows for the given dough type ids.
 *
 * @param list<int> $doughTypeIds
 * @return array<int, list<array{ingredient_id:int, ingredient_name:string, unit:?string, percentage:float}>>
 */
function bakery_ingredient_requirements_load_formulas(PDO $db, array $doughTypeIds): array
{
    $doughTypeIds = array_values(array_unique(array_filter(array_map('intval', $doughTypeIds))));
    if ($doughTypeIds === [] || !table_exists($db, 'formula_ingredients')) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($doughTypeIds), '?'));
    $stmt = $db->prepare(
        "SELECT fi.dough_type_id,
                fi.ingredient_id,
                i.name AS ingredient_name,
                i.unit,
                fi.percentage
         FROM formula_ingredients fi
         JOIN ingredients i ON i.id = fi.ingredient_id
         WHERE fi.dough_type_id IN ({$placeholders})
         ORDER BY fi.dough_type_id, fi.percentage DESC, i.name"
    );
    $stmt->execute($doughTypeIds);

    $byDough = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dt = (int)$row['dough_type_id'];
        if (!isset($byDough[$dt])) {
            $byDough[$dt] = [];
        }
        $byDough[$dt][] = [
            'ingredient_id' => (int)$row['ingredient_id'],
            'ingredient_name' => (string)$row['ingredient_name'],
            'unit' => $row['unit'] !== null ? trim((string)$row['unit']) : null,
            'percentage' => (float)$row['percentage'],
        ];
    }
    return $byDough;
}

/**
 * Load inventory/purchasing catalogue fields for ingredient ids.
 *
 * @param list<int> $ingredientIds
 * @return array<int, array<string,mixed>>
 */
function bakery_ingredient_requirements_load_inventory(PDO $db, array $ingredientIds): array
{
    $ingredientIds = array_values(array_unique(array_filter(array_map('intval', $ingredientIds))));
    if ($ingredientIds === [] || !table_exists($db, 'ingredients')) {
        return [];
    }

    $inventoryReady = function_exists('bakery_ingredients_inventory_ready') && bakery_ingredients_inventory_ready($db);
    $purchasingReady = function_exists('bakery_ingredients_purchasing_ready') && bakery_ingredients_purchasing_ready($db);

    $cols = ['i.id', 'i.name', 'i.unit'];
    if ($inventoryReady) {
        $cols = array_merge($cols, ['i.quantity_on_hand', 'i.reorder_level', 'i.supplier_name']);
    }
    if ($purchasingReady) {
        $cols = array_merge($cols, ['i.package_size', 'i.unit_cost']);
    }

    $placeholders = implode(',', array_fill(0, count($ingredientIds), '?'));
    $stmt = $db->prepare(
        'SELECT ' . implode(', ', $cols) . "
         FROM ingredients i
         WHERE i.id IN ({$placeholders})"
    );
    $stmt->execute($ingredientIds);

    $byId = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $unit = $row['unit'] !== null ? trim((string)$row['unit']) : null;
        $onHand = null;
        if ($inventoryReady) {
            $onHand = ($row['quantity_on_hand'] === null || $row['quantity_on_hand'] === '')
                ? null
                : (float)$row['quantity_on_hand'];
        }
        $ingredientName = (string)$row['name'];
        $onHandGrams = ($onHand !== null)
            ? bakery_ingredient_quantity_to_grams($onHand, $unit, $ingredientName)
            : null;
        $byId[$id] = [
            'ingredient_id' => $id,
            'ingredient_name' => $ingredientName,
            'catalogue_unit' => $unit,
            'quantity_on_hand' => $onHand,
            'on_hand_grams' => $onHandGrams,
            'stock_unit_comparable' => bakery_ingredient_stock_unit_comparable($unit, $ingredientName),
            'reorder_level' => $inventoryReady && isset($row['reorder_level']) && $row['reorder_level'] !== null && $row['reorder_level'] !== ''
                ? (float)$row['reorder_level']
                : null,
            'supplier_name' => $inventoryReady ? ($row['supplier_name'] ?? null) : null,
            'package_size' => $purchasingReady && isset($row['package_size']) && $row['package_size'] !== null && $row['package_size'] !== ''
                ? (float)$row['package_size']
                : null,
            'unit_cost' => $purchasingReady && isset($row['unit_cost']) && $row['unit_cost'] !== null && $row['unit_cost'] !== ''
                ? (float)$row['unit_cost']
                : null,
        ];
    }
    return $byId;
}

/**
 * Format grams for display (whole grams under 10 kg, one decimal kg otherwise companion).
 */
function bakery_ingredient_requirements_format_grams(float $grams): string
{
    if (abs($grams) >= 1000) {
        return number_format($grams / 1000, 3) . ' kg';
    }
    return number_format($grams, 1) . ' g';
}

/**
 * Enrich exploded ingredient totals with inventory comparison and purchase hints.
 *
 * @param list<array<string,mixed>> $ingredients
 * @param array<int, array<string,mixed>> $inventoryById
 * @return list<array<string,mixed>>
 */
function bakery_ingredient_requirements_enrich_stock(array $ingredients, array $inventoryById): array
{
    $inventoryReady = function_exists('bakery_ingredients_inventory_ready') && !empty($inventoryById);

    foreach ($ingredients as &$row) {
        $id = (int)$row['ingredient_id'];
        $inv = $inventoryById[$id] ?? null;
        $required = (float)$row['required_grams'];

        $row['quantity_on_hand'] = $inv['quantity_on_hand'] ?? null;
        $row['catalogue_unit'] = $inv['catalogue_unit'] ?? ($row['catalogue_unit'] ?? null);
        $row['on_hand_grams'] = $inv['on_hand_grams'] ?? null;
        $ingredientName = (string)($row['ingredient_name'] ?? ($inv['ingredient_name'] ?? ''));
        $row['stock_unit_comparable'] = $inv['stock_unit_comparable']
            ?? bakery_ingredient_stock_unit_comparable($row['catalogue_unit'] ?? null, $ingredientName);
        if (($row['on_hand_grams'] ?? null) === null && ($row['quantity_on_hand'] ?? null) !== null) {
            $row['on_hand_grams'] = bakery_ingredient_quantity_to_grams(
                (float)$row['quantity_on_hand'],
                $row['catalogue_unit'] ?? null,
                $ingredientName
            );
        }
        $row['stock_trustworthy'] = $inventoryReady
            && ($inv !== null)
            && ($row['stock_unit_comparable'] ?? false)
            && ($row['quantity_on_hand'] !== null)
            && ($row['on_hand_grams'] !== null);
        $row['shortage_grams'] = $row['stock_trustworthy']
            ? max(0.0, $required - (float)$row['on_hand_grams'])
            : null;
        $row['surplus_grams'] = $row['stock_trustworthy']
            ? max(0.0, (float)$row['on_hand_grams'] - $required)
            : null;
        $row['on_hand_display'] = ($inv !== null && $row['quantity_on_hand'] !== null)
            ? bakery_ingredient_format_quantity((float)$row['quantity_on_hand'], $row['catalogue_unit'])
            : null;
        $row['shortage_display'] = null;
        $row['suggested_purchase'] = null;
        $row['suggested_purchase_note'] = null;

        if ($row['stock_trustworthy'] && $row['shortage_grams'] > 0) {
            $shortageInUnit = bakery_ingredient_grams_to_quantity(
                (float)$row['shortage_grams'],
                $row['catalogue_unit'],
                $ingredientName
            );
            if ($shortageInUnit !== null) {
                $row['shortage_display'] = bakery_ingredient_format_quantity($shortageInUnit, $row['catalogue_unit']);
            }
            $packageSize = $inv['package_size'] ?? null;
            if ($packageSize !== null && $packageSize > 0 && $shortageInUnit !== null) {
                $packages = (int)ceil($shortageInUnit / $packageSize);
                $row['suggested_purchase'] = $packages . ' × '
                    . bakery_ingredient_format_quantity($packageSize, $row['catalogue_unit']);
                $row['suggested_purchase_note'] = bakery_ingredient_planner_copy('ingredient_planner.purchase_note_only');
            } elseif ($shortageInUnit !== null) {
                $row['suggested_purchase'] = bakery_ingredient_format_quantity($shortageInUnit, $row['catalogue_unit']);
                $row['suggested_purchase_note'] = bakery_ingredient_planner_copy('ingredient_planner.purchase_note_only');
            }
        } elseif (!$row['stock_trustworthy'] && $inventoryReady && $inv !== null) {
            if (!$row['stock_unit_comparable']) {
                $unitLabel = (string)($row['catalogue_unit'] ?? bakery_ingredient_planner_copy('ingredient_planner.unit_unknown'));
                $row['stock_note'] = bakery_ingredient_planner_copy('ingredient_planner.cant_compare_unit', ['unit' => $unitLabel]);
            } elseif ($row['quantity_on_hand'] === null) {
                $row['stock_note'] = bakery_ingredient_planner_copy('ingredient_planner.no_on_hand_period');
            }
        }

        if (!isset($row['stock_note']) && !$row['stock_trustworthy']) {
            $row['stock_note'] = bakery_ingredient_planner_copy('ingredient_planner.stock_unlinked');
        }
    }
    unset($row);

    return $ingredients;
}

/**
 * Products on a mix sheet whose dough has no formula, so the pull cannot use them.
 *
 * @param list<array<string, mixed>> $batches
 * @return list<array{product_id:int, product_name:string, pieces:int}>
 */
function bakery_ingredient_missing_formula_notices(array $batches): array
{
    $notices = [];
    foreach ($batches as $batch) {
        if (!is_array($batch)) {
            continue;
        }
        $hasFormula = !empty($batch['ingredients'])
            && (float)($batch['formula']['total_percentage'] ?? 0) > 0;
        if ($hasFormula) {
            continue;
        }
        $products = $batch['products'] ?? [];
        if (!is_array($products)) {
            continue;
        }
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $pieces = (int)($product['planned_quantity'] ?? $product['quantity'] ?? 0);
            if ($pieces <= 0) {
                continue;
            }
            $notices[] = [
                'product_id' => (int)($product['product_id'] ?? 0),
                'product_name' => (string)($product['product_name'] ?? ''),
                'pieces' => $pieces,
            ];
        }
    }
    return $notices;
}

function bakery_ingredient_missing_formula_text(int $pieces, string $productName): string
{
    $key = $pieces === 1 ? 'bake.missing_formula_one' : 'bake.missing_formula_many';
    $text = function_exists('bakery_t')
        ? bakery_t($key, [
            'count' => (string)$pieces,
            'product' => $productName,
        ])
        : $key;
    if ($text !== $key) {
        return $text;
    }
    if ($pieces === 1) {
        return bakery_ingredient_planner_copy('ingredient_planner.missing_formula_one', ['product' => $productName]);
    }

    return bakery_ingredient_planner_copy('ingredient_planner.missing_formula_many', [
        'count' => $pieces,
        'product' => $productName,
    ]);
}

/**
 * Explode product finished units through baker's-% formulas into ingredient grams.
 *
 * Yield model (matches production.php):
 *   dough_grams = finished_units × products.weight_grams
 *   flour_base  = dough_grams / (SUM(formula percentages) / 100)
 *   ingredient  = flour_base × (ingredient percentage / 100)
 *
 * Batch model (when dough_types.standard_batch_dough_grams is set):
 *   theoretical_dough_batches = dough_grams / standard_batch_dough_grams
 *   reference_yield_units = standard_batch_dough_grams / weight_grams
 *   theoretical_product_batches = finished_units / reference_yield_units
 *
 * @param list<array<string,mixed>> $products
 * @param array<int, list<array{ingredient_id:int, ingredient_name:string, unit:?string, percentage:float}>> $formulasByDough
 * @return array{
 *   ingredients: list<array<string,mixed>>,
 *   contributions: list<array<string,mixed>>,
 *   dough_types: list<array<string,mixed>>,
 *   production_rows: list<array<string,mixed>>,
 *   exceptions: list<array{code:string, message:string, product_id:?int, product_name:?string, dough_type_id:?int, dough_type_name:?string, severity:string}>,
 *   totals: array{products:int, units:int, dough_grams:float, ingredients:int, exceptions:int}
 * }
 */
function bakery_ingredient_requirements_explode(array $products, array $formulasByDough): array
{
    $exceptions = [];
    $ingredientTotals = [];
    $contributions = [];
    $doughTypeTotals = [];
    $productionRows = [];
    $batchWarnings = [];

    $totalUnits = 0;
    $totalDough = 0.0;
    $productsIncluded = 0;
    $missingFormulas = [];

    foreach ($products as $product) {
        $productId = (int)$product['product_id'];
        $productName = (string)$product['product_name'];
        $qty = (int)$product['quantity'];
        $doughTypeId = $product['dough_type_id'];
        $doughTypeName = $product['dough_type_name'];
        $weight = $product['weight_grams'];
        $standardBatch = $product['standard_batch_dough_grams'] ?? null;

        if ($qty <= 0) {
            continue;
        }

        $rowBase = [
            'product_id' => $productId,
            'product_name' => $productName,
            'dough_type_id' => $doughTypeId,
            'dough_type_name' => $doughTypeName,
            'planned_quantity' => $qty,
            'demand_quantity' => (int)($product['demand_quantity'] ?? 0),
            'planned_quantity_basis' => (string)($product['quantity_basis'] ?? ''),
            'plan_vs_demand_delta' => (int)($product['plan_vs_demand_delta'] ?? 0),
            'weight_grams' => $weight,
            'dough_grams' => null,
            'flour_base_grams' => null,
            'formula_total_percentage' => null,
            'ingredients' => [],
            'batches' => $product['batches'] ?? bakery_ingredient_requirements_product_batches($qty, $weight ?? 0, 0.0, $standardBatch),
            'explodable' => false,
        ];

        if ($doughTypeId === null || $doughTypeId <= 0) {
            $exceptions[] = [
                'code' => 'no_formula_mapping',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_no_formula_mapping', ['product' => $productName]),
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => null,
                'dough_type_name' => null,
                'severity' => 'error',
            ];
            $missingFormulas[] = [
                'product_id' => $productId,
                'product_name' => $productName,
                'pieces' => $qty,
            ];
            $productionRows[] = $rowBase;
            continue;
        }

        if ($weight === null || $weight <= 0) {
            $exceptions[] = [
                'code' => 'missing_yield_weight',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_missing_weight', ['product' => $productName]),
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName,
                'severity' => 'error',
            ];
            $productionRows[] = $rowBase;
            continue;
        }

        $formula = $formulasByDough[$doughTypeId] ?? [];
        if ($formula === []) {
            $exceptions[] = [
                'code' => 'no_formula',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_no_formula', [
                    'product' => $productName,
                    'dough' => $doughTypeName ?? ('#' . $doughTypeId),
                ]),
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName,
                'severity' => 'error',
            ];
            $missingFormulas[] = [
                'product_id' => $productId,
                'product_name' => $productName,
                'pieces' => $qty,
            ];
            $productionRows[] = $rowBase;
            continue;
        }

        $totalPct = 0.0;
        $badPct = false;
        foreach ($formula as $line) {
            if (!is_finite($line['percentage']) || $line['percentage'] < 0) {
                $badPct = true;
                break;
            }
            $totalPct += $line['percentage'];
        }

        if ($badPct) {
            $exceptions[] = [
                'code' => 'invalid_percentage',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_invalid_percentage', [
                    'product' => $productName,
                    'dough' => $doughTypeName ?? ('#' . $doughTypeId),
                ]),
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName,
                'severity' => 'error',
            ];
            $productionRows[] = $rowBase;
            continue;
        }

        if ($totalPct <= 0) {
            $exceptions[] = [
                'code' => 'zero_yield_percentage',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_zero_percentage', [
                    'product' => $productName,
                    'dough' => $doughTypeName ?? ('#' . $doughTypeId),
                ]),
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName,
                'severity' => 'error',
            ];
            $productionRows[] = $rowBase;
            continue;
        }

        $structureRaw = (isset($product['formula_structure']) && is_array($product['formula_structure']))
            ? $product['formula_structure']
            : [];
        $partsRaw = (isset($product['formula_parts']) && is_array($product['formula_parts']))
            ? $product['formula_parts']
            : [];
        $scaled = bakery_formula_requirement_scale($formula, $structureRaw, $partsRaw, (float)$weight, $qty);
        $piece = bakery_formula_product_piece_grams($formula, $structureRaw, $partsRaw, (float)$weight);
        if ($scaled !== null) {
            $doughGrams = (float)$scaled['dough_grams'];
            $flourBase = (float)$scaled['flour_grams'];
            $pieceLines = $scaled['lines'];
            $pieceQtyFactor = 1.0;
        } else {
            $doughGrams = (float)$piece['dough_grams'] * $qty;
            $flourBase = (float)$piece['total_flour_grams'] * $qty;
            $pieceLines = $piece['ingredients'];
            $pieceQtyFactor = (float)$qty;
        }
        $productsIncluded++;
        $totalUnits += $qty;
        $totalDough += $doughGrams;

        $batchInfo = bakery_ingredient_requirements_product_batches($qty, $weight, $doughGrams, $standardBatch, $structureRaw);
        if (!$batchInfo['batch_reference_configured'] && !isset($batchWarnings[$doughTypeId])) {
            $batchWarnings[$doughTypeId] = true;
            $exceptions[] = [
                'code' => 'no_batch_reference',
                'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_no_batch_reference', [
                    'dough' => $doughTypeName ?? bakery_ingredient_planner_copy('ingredient_planner.dough_number', ['id' => $doughTypeId]),
                ]),
                'product_id' => null,
                'product_name' => null,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName,
                'severity' => 'info',
            ];
        }

        if (!isset($doughTypeTotals[$doughTypeId])) {
            $doughTypeTotals[$doughTypeId] = [
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName ?? bakery_ingredient_planner_copy('ingredient_planner.dough_number', ['id' => $doughTypeId]),
                'total_percentage' => $totalPct,
                'standard_batch_dough_grams' => $standardBatch,
                'dough_grams' => 0.0,
                'flour_base_grams' => 0.0,
                'units' => 0,
                'theoretical_dough_batches' => null,
                'suggested_whole_dough_batches' => null,
                'products' => [],
            ];
        }
        if (!empty($batchInfo['effective_batch_dough_grams'])) {
            $doughTypeTotals[$doughTypeId]['effective_batch_dough_grams'] = (float) $batchInfo['effective_batch_dough_grams'];
        }
        if (($batchInfo['batch_size_mode'] ?? null) === 'pieces' && !empty($batchInfo['reference_yield_units'])) {
            $doughTypeTotals[$doughTypeId]['batch_size_mode'] = 'pieces';
            $doughTypeTotals[$doughTypeId]['effective_batch_pieces'] = (float) $batchInfo['reference_yield_units'];
        }
        $doughTypeTotals[$doughTypeId]['dough_grams'] += $doughGrams;
        $doughTypeTotals[$doughTypeId]['flour_base_grams'] += $flourBase;
        $doughTypeTotals[$doughTypeId]['units'] += $qty;

        $productIngredients = [];
        foreach ($pieceLines as $line) {
            if (empty($line['counts_in_totals'])) {
                continue;
            }
            $need = (float)$line['grams'] * $pieceQtyFactor;
            $ingredientId = (int)$line['ingredient_id'];
            if ($ingredientId <= 0) {
                continue;
            }
            $unit = $line['unit'] ?? null;
            $formulaPercentage = $line['stored_percentage'] ?? null;
            $source = (string)($line['source'] ?? 'dough');
            if ($unit === null || trim((string)$unit) === '') {
                $exceptions[] = [
                    'code' => 'missing_ingredient_unit',
                    'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_missing_unit', ['ingredient' => $line['ingredient_name']]),
                    'product_id' => $productId,
                    'product_name' => $productName,
                    'dough_type_id' => $doughTypeId,
                    'dough_type_name' => $doughTypeName,
                    'severity' => 'warn',
                ];
            }
            if (!isset($ingredientTotals[$ingredientId])) {
                $ingredientTotals[$ingredientId] = [
                    'ingredient_id' => $ingredientId,
                    'ingredient_name' => $line['ingredient_name'],
                    'required_grams' => 0.0,
                    'unit_note' => 'g',
                    'catalogue_unit' => $unit,
                    'contributors' => [],
                ];
            }
            $ingredientTotals[$ingredientId]['required_grams'] += $need;
            $contribKey = $ingredientId . ':' . $productId . ':' . $doughTypeId . ':' . $source;
            $contributions[$contribKey] = [
                'ingredient_id' => $ingredientId,
                'ingredient_name' => $line['ingredient_name'],
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_id' => $doughTypeId,
                'dough_type_name' => $doughTypeName ?? bakery_ingredient_planner_copy('ingredient_planner.dough_number', ['id' => $doughTypeId]),
                'finished_units' => $qty,
                'weight_grams' => $weight,
                'dough_grams' => $doughGrams,
                'formula_percentage' => $formulaPercentage,
                'total_percentage' => $totalPct,
                'flour_base_grams' => $flourBase,
                'required_grams' => $need,
                'source' => $source,
            ];
            $ingredientTotals[$ingredientId]['contributors'][] = [
                'product_id' => $productId,
                'product_name' => $productName,
                'dough_type_name' => $doughTypeName ?? bakery_ingredient_planner_copy('ingredient_planner.dough_number', ['id' => $doughTypeId]),
                'finished_units' => $qty,
                'formula_percentage' => $formulaPercentage,
                'required_grams' => $need,
                'source' => $source,
            ];
            $productIngredients[] = [
                'ingredient_id' => $ingredientId,
                'ingredient_name' => $line['ingredient_name'],
                'required_grams' => $need,
                'formula_percentage' => $formulaPercentage,
                'source' => $source,
            ];
        }

        $rowBase['dough_grams'] = $doughGrams;
        $rowBase['flour_base_grams'] = $flourBase;
        $rowBase['formula_total_percentage'] = $totalPct;
        $rowBase['ingredients'] = $productIngredients;
        $rowBase['batches'] = $batchInfo;
        $rowBase['explodable'] = true;
        $productionRows[] = $rowBase;

        $doughTypeTotals[$doughTypeId]['products'][] = [
            'product_id' => $productId,
            'product_name' => $productName,
            'quantity' => $qty,
            'demand_quantity' => (int)($product['demand_quantity'] ?? 0),
            'weight_grams' => $weight,
            'dough_grams' => $doughGrams,
            'batches' => $batchInfo,
        ];
    }

    foreach ($doughTypeTotals as $dtId => &$dough) {
        if (($dough['batch_size_mode'] ?? null) === 'pieces' && !empty($dough['effective_batch_pieces'])) {
            $theoretical = (float) $dough['units'] / (float) $dough['effective_batch_pieces'];
            $dough['theoretical_dough_batches'] = $theoretical;
            $dough['suggested_whole_dough_batches'] = (int) ceil($theoretical);
            continue;
        }
        $batchRef = $dough['effective_batch_dough_grams'] ?? $dough['standard_batch_dough_grams'];
        if ($batchRef !== null && (float)$batchRef > 0) {
            $theoretical = (float)$dough['dough_grams'] / (float)$batchRef;
            $dough['theoretical_dough_batches'] = $theoretical;
            $dough['suggested_whole_dough_batches'] = (int)ceil($theoretical);
        }
    }
    unset($dough);

    $ingredients = array_values($ingredientTotals);
    usort($ingredients, static function ($a, $b) {
        return strcasecmp($a['ingredient_name'], $b['ingredient_name']);
    });

    $doughTypes = array_values($doughTypeTotals);
    usort($doughTypes, static function ($a, $b) {
        return strcasecmp($a['dough_type_name'], $b['dough_type_name']);
    });

    $contribList = array_values($contributions);
    usort($contribList, static function ($a, $b) {
        $cmp = strcasecmp($a['ingredient_name'], $b['ingredient_name']);
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcasecmp($a['product_name'], $b['product_name']);
    });

    $errorExceptions = array_filter($exceptions, static fn($ex) => ($ex['severity'] ?? 'error') === 'error');

    return [
        'ingredients' => $ingredients,
        'contributions' => $contribList,
        'dough_types' => $doughTypes,
        'production_rows' => $productionRows,
        'exceptions' => $exceptions,
        'missing_formulas' => $missingFormulas,
        'totals' => [
            'products' => $productsIncluded,
            'units' => $totalUnits,
            'dough_grams' => $totalDough,
            'ingredients' => count($ingredients),
            'exceptions' => count($errorExceptions),
        ],
    ];
}

/**
 * Build demand-side comparison totals for the same product set shape.
 *
 * @return array{ingredients:list<array<string,mixed>>, totals:array<string,mixed>}|null
 */
function bakery_ingredient_requirements_demand_comparison(PDO $db, string $date, string $activeSource): array
{
    if ($activeSource === 'demand') {
        return [
            'ingredients' => [],
            'totals' => ['units' => 0, 'dough_grams' => 0.0],
            'skipped' => true,
        ];
    }

    $demandLoad = bakery_ingredient_requirements_load_products($db, $date, 'demand');
    if ($demandLoad['error'] !== null || empty($demandLoad['products'])) {
        return [
            'ingredients' => [],
            'totals' => ['units' => 0, 'dough_grams' => 0.0],
            'skipped' => true,
        ];
    }

    $doughTypeIds = [];
    foreach ($demandLoad['products'] as $product) {
        if (!empty($product['dough_type_id'])) {
            $doughTypeIds[] = (int)$product['dough_type_id'];
        }
    }
    $formulas = bakery_ingredient_requirements_load_formulas($db, $doughTypeIds);
    $exploded = bakery_ingredient_requirements_explode($demandLoad['products'], $formulas);

    $byIngredient = [];
    foreach ($exploded['ingredients'] as $row) {
        $byIngredient[(int)$row['ingredient_id']] = (float)$row['required_grams'];
    }

    return [
        'ingredients' => $byIngredient,
        'totals' => [
            'units' => (int)$exploded['totals']['units'],
            'dough_grams' => (float)$exploded['totals']['dough_grams'],
        ],
        'skipped' => false,
    ];
}

/**
 * Build the full planner result for a date + quantity source.
 *
 * @return array<string, mixed>
 */
function bakery_ingredient_requirements_build(PDO $db, string $date, string $source = 'bake'): array
{
    $date = bakery_ingredient_requirements_resolve_date($date);
    $source = bakery_ingredient_requirements_resolve_source($source);
    $loaded = bakery_ingredient_requirements_load_products($db, $date, $source);
    $inventoryReady = function_exists('bakery_ingredients_inventory_ready') && bakery_ingredients_inventory_ready($db);
    $purchasingReady = function_exists('bakery_ingredients_purchasing_ready') && bakery_ingredients_purchasing_ready($db);
    $batchReady = bakery_ingredient_batch_reference_ready($db);

    $result = [
        'date' => $date,
        'weekday' => bakery_standing_day_from_date($date),
        'source' => $source,
        'source_label' => $loaded['source_label'],
        'source_detail' => $loaded['source_detail'],
        'demand_mode' => $loaded['demand_mode'],
        'notes' => $loaded['notes'],
        'error' => $loaded['error'],
        'plan_empty' => (bool)($loaded['plan_empty'] ?? false),
        'products' => $loaded['products'],
        'ingredients' => [],
        'contributions' => [],
        'dough_types' => [],
        'production_rows' => [],
        'exceptions' => [],
        'missing_formulas' => [],
        'totals' => [
            'products' => 0,
            'units' => 0,
            'dough_grams' => 0.0,
            'ingredients' => 0,
            'exceptions' => 0,
        ],
        'comparison' => [
            'demand_units' => 0,
            'plan_units' => 0,
            'delta_units' => 0,
            'demand_dough_grams' => 0.0,
            'plan_dough_grams' => 0.0,
        ],
        'demand_ingredient_map' => [],
        'purchase_suggestions' => [],
        'inventory_ready' => $inventoryReady,
        'purchasing_ready' => $purchasingReady,
        'batch_reference_ready' => $batchReady,
        'on_hand_trustworthy' => false,
        'demand_mode_label' => bakery_ingredient_requirements_demand_mode_label((string)$loaded['demand_mode']),
        'on_hand_note' => $inventoryReady
            ? bakery_ingredient_planner_copy('ingredient_planner.on_hand_note')
            : bakery_ingredient_planner_copy('ingredient_planner.on_hand_note_missing'),
        'yield_note' => bakery_ingredient_planner_copy('ingredient_planner.yield_note'),
        'batch_note' => $batchReady
            ? bakery_ingredient_planner_copy('ingredient_planner.batch_note')
            : bakery_ingredient_planner_copy('ingredient_planner.batch_note_missing'),
        'unit_note' => bakery_ingredient_planner_copy('ingredient_planner.unit_note'),
        'stock_formula_note' => bakery_ingredient_planner_copy('ingredient_planner.stock_formula_note'),
        'horizon' => [
            'dates' => [],
            'ingredients' => [],
            'estimate' => true,
        ],
    ];

    if ($loaded['error'] !== null) {
        return $result;
    }

    $doughTypeIds = [];
    foreach ($loaded['products'] as $product) {
        if (!empty($product['dough_type_id'])) {
            $doughTypeIds[] = (int)$product['dough_type_id'];
        }
        if ($source === 'plan' || $source === 'bake') {
            $result['comparison']['plan_units'] += (int)$product['quantity'];
            $result['comparison']['plan_dough_grams'] += (float)$product['dough_grams'];
            $result['comparison']['demand_units'] += (int)$product['demand_quantity'];
        }
    }

    $formulas = bakery_ingredient_requirements_load_formulas($db, $doughTypeIds);
    $exploded = bakery_ingredient_requirements_explode($loaded['products'], $formulas);

    $ingredientIds = array_map(static fn($row) => (int)$row['ingredient_id'], $exploded['ingredients']);
    $inventoryById = bakery_ingredient_requirements_load_inventory($db, $ingredientIds);
    $ingredients = bakery_ingredient_requirements_enrich_stock($exploded['ingredients'], $inventoryById);

    $demandComparison = bakery_ingredient_requirements_demand_comparison($db, $date, $source);
    $result['demand_ingredient_map'] = $demandComparison['ingredients'];
    if (!$demandComparison['skipped']) {
        $result['comparison']['demand_units'] = (int)$demandComparison['totals']['units'];
        $result['comparison']['demand_dough_grams'] = (float)$demandComparison['totals']['dough_grams'];
    }
    $result['comparison']['delta_units'] = $result['comparison']['plan_units'] - $result['comparison']['demand_units'];

    foreach ($ingredients as &$ingredient) {
        $id = (int)$ingredient['ingredient_id'];
        $demandGrams = isset($demandComparison['ingredients'][$id])
            ? (float)$demandComparison['ingredients'][$id]
            : null;
        $ingredient['demand_grams'] = $demandGrams;
        $ingredient['plan_vs_demand_grams'] = ($demandGrams !== null)
            ? (float)$ingredient['required_grams'] - $demandGrams
            : null;
    }
    unset($ingredient);

    $purchaseSuggestions = [];
    foreach ($ingredients as $row) {
        if ($row['shortage_grams'] !== null && $row['shortage_grams'] > 0) {
            $purchaseSuggestions[] = [
                'ingredient_id' => (int)$row['ingredient_id'],
                'ingredient_name' => $row['ingredient_name'],
                'required_grams' => (float)$row['required_grams'],
                'on_hand_display' => $row['on_hand_display'],
                'shortage_display' => $row['shortage_display'],
                'shortage_grams' => (float)$row['shortage_grams'],
                'suggested_purchase' => $row['suggested_purchase'],
                'suggested_purchase_note' => $row['suggested_purchase_note'],
            ];
        }
    }

    $trustworthyCount = 0;
    foreach ($ingredients as $row) {
        if (!empty($row['stock_trustworthy'])) {
            $trustworthyCount++;
        }
    }

    $result['ingredients'] = $ingredients;
    $result['contributions'] = $exploded['contributions'];
    $result['dough_types'] = $exploded['dough_types'];
    $result['production_rows'] = $exploded['production_rows'];
    $result['exceptions'] = $exploded['exceptions'];
    $result['missing_formulas'] = $exploded['missing_formulas'] ?? [];
    $result['totals'] = $exploded['totals'];
    $result['purchase_suggestions'] = $purchaseSuggestions;
    $result['on_hand_trustworthy'] = $inventoryReady && $trustworthyCount > 0;

    if (!function_exists('bakery_ingredient_purchase_notes_for_date')) {
        $notesFile = __DIR__ . '/ingredient_purchase_notes.php';
        if (is_readable($notesFile)) {
            require_once $notesFile;
        }
    }
    $notesById = function_exists('bakery_ingredient_purchase_notes_for_date')
        ? bakery_ingredient_purchase_notes_for_date($db, $date)
        : [];
    foreach ($result['ingredients'] as &$ingredientRow) {
        $iid = (int)($ingredientRow['ingredient_id'] ?? 0);
        $ingredientRow['purchase_note'] = $notesById[$iid] ?? null;
    }
    unset($ingredientRow);
    $result['purchase_notes'] = $notesById;
    $result['purchase_unmarked'] = function_exists('bakery_ingredient_purchase_notes_unmarked_needed')
        ? bakery_ingredient_purchase_notes_unmarked_needed($result['ingredients'], $notesById)
        : [];
    $result['horizon'] = bakery_ingredient_horizon_estimate($db, $date, 7);
    $result['demand_mode_label'] = bakery_ingredient_requirements_demand_mode_label((string)$result['demand_mode']);

    return $result;
}

/**
 * Ingredient grams the bake list will use on each date.
 *
 * Calls bakery_production_bake_list (commit, or demand plus make-ahead) and
 * bakery_formula_product_piece_grams. A pooled make-ahead bake is counted on
 * the first covered day only, because later covered days have bake_quantity 0.
 * Does not write stock.
 *
 * Dates are delivery dates, the same dates the bake list uses. The dough for a
 * delivery date is mixed the day before, or on the make-ahead bake date. Loop 14
 * looks up by_date with the delivery date it passes in.
 *
 * Return shape:
 *   date_basis: 'delivery'
 *   dates: list<string> Y-m-d delivery dates, unique, sorted
 *   ingredients: array<int, array{
 *     ingredient_id:int,
 *     ingredient_name:string,
 *     catalogue_unit:?string,
 *     by_date: array<string, float>,  // grams on that bake-list date
 *     total_grams: float,
 *     by_date_base: array<string, float|null>,  // catalogue unit when convertible
 *     total_base: float|null
 *   }>
 *   by_date: array<string, array{
 *     committed:bool,
 *     units:int,
 *     products:int,
 *     ingredient_grams: array<int, float>
 *   }>
 *   exceptions: list<array{date:string, code:string, message:string, product_id:?int}>
 *
 * Loop 14 reads this for run-out estimates.
 * by_date keys are the bake-list dates passed in. The planner horizon uses those
 * same dates as column headers. Do not re-key them without telling loop 14.
 *
 * @param list<string> $dates
 * @return array<string, mixed>
 */
function bakery_ingredient_plan_usage(PDO $db, array $dates): array
{
    $normalized = [];
    foreach ($dates as $date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            continue;
        }
        $normalized[$date] = $date;
    }
    $normalized = array_values($normalized);
    sort($normalized);

    $empty = [
        'date_basis' => 'delivery',
        'dates' => $normalized,
        'ingredients' => [],
        'by_date' => [],
        'exceptions' => [],
    ];
    if ($normalized === []) {
        return $empty;
    }

    $bakeByDate = [];
    $productIds = [];
    foreach ($normalized as $date) {
        $bakeList = bakery_ingredient_cached_bake_list($db, $date);
        $items = [];
        foreach ($bakeList['items'] as $item) {
            $qty = (int)($item['bake_quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $pid = (int)$item['product_id'];
            $items[$pid] = $qty;
            $productIds[$pid] = $pid;
        }
        $bakeByDate[$date] = [
            'committed' => !empty($bakeList['committed']),
            'items' => $items,
        ];
    }

    $productsById = bakery_ingredient_plan_usage_load_products($db, array_values($productIds));
    $doughTypeIds = [];
    foreach ($productsById as $product) {
        if (!empty($product['dough_type_id'])) {
            $doughTypeIds[] = (int)$product['dough_type_id'];
        }
    }
    $formulas = bakery_ingredient_requirements_load_formulas($db, $doughTypeIds);
    $pieceCache = [];

    $ingredients = [];
    $byDate = [];
    $exceptions = [];

    foreach ($normalized as $date) {
        $dayUnits = 0;
        $dayProducts = 0;
        $dayGrams = [];
        foreach ($bakeByDate[$date]['items'] as $productId => $qty) {
            $product = $productsById[$productId] ?? null;
            if ($product === null) {
                $exceptions[] = [
                    'date' => $date,
                    'code' => 'missing_product',
                    'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_missing_product', ['id' => $productId]),
                    'product_id' => $productId,
                ];
                continue;
            }
            $weight = $product['weight_grams'];
            $doughTypeId = $product['dough_type_id'];
            if ($doughTypeId === null || $doughTypeId <= 0 || $weight === null || $weight <= 0) {
                $exceptions[] = [
                    'date' => $date,
                    'code' => $doughTypeId ? 'missing_yield_weight' : 'no_formula_mapping',
                    'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_cannot_explode', ['product' => $product['product_name']]),
                    'product_id' => $productId,
                ];
                continue;
            }
            $formula = $formulas[$doughTypeId] ?? [];
            if ($formula === []) {
                $exceptions[] = [
                    'date' => $date,
                    'code' => 'no_formula',
                    'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_no_formula_ingredients', ['product' => $product['product_name']]),
                    'product_id' => $productId,
                ];
                continue;
            }
            if (!isset($pieceCache[$productId])) {
                $pieceCache[$productId] = bakery_formula_product_piece_grams(
                    $formula,
                    is_array($product['formula_structure'] ?? null) ? $product['formula_structure'] : [],
                    is_array($product['formula_parts'] ?? null) ? $product['formula_parts'] : [],
                    (float)$weight
                );
            }
            $piece = $pieceCache[$productId];
            $scaled = bakery_formula_requirement_scale(
                $formula,
                is_array($product['formula_structure'] ?? null) ? $product['formula_structure'] : [],
                is_array($product['formula_parts'] ?? null) ? $product['formula_parts'] : [],
                (float)$weight,
                $qty
            );
            $lines = $scaled !== null ? $scaled['lines'] : $piece['ingredients'];
            $factor = $scaled !== null ? 1.0 : (float)$qty;
            $dayUnits += $qty;
            $dayProducts++;
            foreach ($lines as $line) {
                if (empty($line['counts_in_totals'])) {
                    continue;
                }
                $ingredientId = (int)$line['ingredient_id'];
                if ($ingredientId <= 0) {
                    $exceptions[] = [
                        'date' => $date,
                        'code' => 'unlinked_ingredient',
                        'message' => bakery_ingredient_planner_copy('ingredient_planner.ex_unlinked_ingredient', ['product' => $product['product_name']]),
                        'product_id' => $productId,
                    ];
                    continue;
                }
                $need = (float)$line['grams'] * $factor;
                if (!isset($ingredients[$ingredientId])) {
                    $ingredients[$ingredientId] = [
                        'ingredient_id' => $ingredientId,
                        'ingredient_name' => (string)$line['ingredient_name'],
                        'catalogue_unit' => isset($line['unit']) && trim((string)$line['unit']) !== ''
                            ? trim((string)$line['unit'])
                            : null,
                        'by_date' => [],
                        'total_grams' => 0.0,
                        'by_date_base' => [],
                        'total_base' => null,
                    ];
                    foreach ($normalized as $fillDate) {
                        $ingredients[$ingredientId]['by_date'][$fillDate] = 0.0;
                    }
                }
                $ingredients[$ingredientId]['by_date'][$date] += $need;
                $ingredients[$ingredientId]['total_grams'] += $need;
                $dayGrams[$ingredientId] = ($dayGrams[$ingredientId] ?? 0.0) + $need;
            }
        }
        $byDate[$date] = [
            'committed' => !empty($bakeByDate[$date]['committed']),
            'units' => $dayUnits,
            'products' => $dayProducts,
            'ingredient_grams' => $dayGrams,
        ];
    }

    foreach ($ingredients as &$row) {
        $name = $row['ingredient_name'];
        $unit = $row['catalogue_unit'];
        $totalBase = bakery_ingredient_grams_to_quantity((float)$row['total_grams'], $unit, $name);
        $row['total_base'] = $totalBase;
        foreach ($normalized as $date) {
            $row['by_date_base'][$date] = bakery_ingredient_grams_to_quantity(
                (float)$row['by_date'][$date],
                $unit,
                $name
            );
        }
    }
    unset($row);

    uasort($ingredients, static function ($a, $b) {
        return strcasecmp($a['ingredient_name'], $b['ingredient_name']);
    });

    return [
        'date_basis' => 'delivery',
        'dates' => $normalized,
        'ingredients' => $ingredients,
        'by_date' => $byDate,
        'exceptions' => $exceptions,
    ];
}

/**
 * @param list<int> $productIds
 * @return array<int, array<string, mixed>>
 */
function bakery_ingredient_plan_usage_load_products(PDO $db, array $productIds): array
{
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
    if ($productIds === [] || !table_exists($db, 'products')) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare(
        "SELECT p.id AS product_id, p.name AS product_name, p.weight_grams, p.dough_type_id
         FROM products p
         WHERE p.id IN ({$placeholders})"
    );
    $stmt->execute($productIds);
    $products = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $products[] = [
            'product_id' => (int)$row['product_id'],
            'product_name' => (string)$row['product_name'],
            'weight_grams' => $row['weight_grams'] !== null ? (int)$row['weight_grams'] : null,
            'dough_type_id' => $row['dough_type_id'] !== null ? (int)$row['dough_type_id'] : null,
        ];
    }
    $products = bakery_formula_structure_attach_products($db, $products);
    $byId = [];
    foreach ($products as $product) {
        $byId[(int)$product['product_id']] = $product;
    }
    return $byId;
}

/**
 * First horizon day (1-based) whose cumulative use meets or passes on-hand grams.
 * Null when stock still covers every listed day, or when on-hand cannot be compared.
 *
 * @param list<float> $dailyGrams
 */
function bakery_ingredient_run_out_day(?float $onHandGrams, array $dailyGrams): ?int
{
    if ($onHandGrams === null) {
        return null;
    }
    $remaining = $onHandGrams;
    $day = 0;
    foreach ($dailyGrams as $use) {
        $day++;
        $remaining -= (float)$use;
        if ($remaining <= 0.0001) {
            return $day;
        }
    }
    return null;
}

/**
 * Seven-day bake-list estimate: needed grams, reported on hand, remaining after
 * each day, and the run-out day. Nothing here writes stock.
 *
 * @return array{
 *   dates:list<string>,
 *   estimate:bool,
 *   ingredients:list<array<string,mixed>>
 * }
 */
function bakery_ingredient_horizon_estimate(PDO $db, string $startDate, int $days = 7): array
{
    $startDate = bakery_ingredient_requirements_resolve_date($startDate);
    $days = max(1, min(14, $days));
    $dates = [];
    for ($i = 0; $i < $days; $i++) {
        $dates[] = date('Y-m-d', strtotime($startDate . ' +' . $i . ' days'));
    }
    $usage = bakery_ingredient_plan_usage($db, $dates);
    $ingredientIds = array_map('intval', array_keys($usage['ingredients']));
    $inventory = bakery_ingredient_requirements_load_inventory($db, $ingredientIds);

    $rows = [];
    foreach ($usage['ingredients'] as $ingredientId => $usageRow) {
        $inv = $inventory[(int)$ingredientId] ?? null;
        $name = (string)$usageRow['ingredient_name'];
        $unit = $inv['catalogue_unit'] ?? $usageRow['catalogue_unit'];
        $onHand = $inv['quantity_on_hand'] ?? null;
        $onHandGrams = $inv['on_hand_grams'] ?? null;
        $unitComparable = !empty($inv['stock_unit_comparable']);
        $comparable = $unitComparable && $onHandGrams !== null;
        $daily = [];
        foreach ($dates as $date) {
            $daily[] = (float)($usageRow['by_date'][$date] ?? 0.0);
        }
        $runOutDay = $comparable ? bakery_ingredient_run_out_day((float)$onHandGrams, $daily) : null;
        $remaining = $comparable ? (float)$onHandGrams : null;
        $after = [];
        foreach ($dates as $index => $date) {
            $need = (float)($usageRow['by_date'][$date] ?? 0.0);
            if ($remaining !== null) {
                $remaining -= $need;
            }
            $after[$date] = [
                'needed_grams' => $need,
                'needed_display' => bakery_ingredient_format_grams_in_catalogue_unit($need, $unit, $name),
                'remaining_grams' => $remaining,
                'remaining_display' => $remaining === null
                    ? null
                    : bakery_ingredient_format_grams_in_catalogue_unit($remaining, $unit, $name),
            ];
        }
        $rows[] = [
            'ingredient_id' => (int)$ingredientId,
            'ingredient_name' => $name,
            'catalogue_unit' => $unit,
            'quantity_on_hand' => $onHand,
            'on_hand_grams' => $onHandGrams,
            'on_hand_display' => ($onHand !== null)
                ? bakery_ingredient_format_quantity((float)$onHand, $unit)
                : null,
            'comparable' => $comparable,
            'cant_compare' => !$unitComparable,
            'missing_on_hand' => $unitComparable && $onHand === null,
            'run_out_day' => $runOutDay,
            'run_out_date' => ($runOutDay !== null) ? ($dates[$runOutDay - 1] ?? null) : null,
            'run_out_label' => ($runOutDay !== null && isset($dates[$runOutDay - 1]))
                ? bakery_ingredient_planner_day_label($dates[$runOutDay - 1])
                : null,
            'by_date' => $after,
            'total_grams' => (float)$usageRow['total_grams'],
        ];
    }

    return [
        'date_basis' => 'delivery',
        'dates' => $dates,
        'estimate' => true,
        'ingredients' => $rows,
        'usage' => $usage,
    ];
}
