<?php
/**
 * Ingredient unit helpers for planning.
 *
 * Mass units convert with fixed factors. Gallon, litre, and quart convert
 * only when the ingredient has a documented density in formula_units.php.
 * "Each" stays unconverted unless a caller supplies grams per piece.
 * Unknown volume never falls back to the water density.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/formula_units.php';

/** US liquid gallon in litres. */
if (!defined('BAKERY_LITRES_PER_US_GALLON')) {
    define('BAKERY_LITRES_PER_US_GALLON', 3.785411784);
}

/**
 * Mass units this layer will convert (normalized lowercase token => grams per 1 unit).
 *
 * @return array<string, float>
 */
function bakery_ingredient_mass_unit_factors(): array
{
    return [
        'g' => 1.0,
        'gram' => 1.0,
        'grams' => 1.0,
        'kg' => 1000.0,
        'kilogram' => 1000.0,
        'kilograms' => 1000.0,
        'lb' => 453.59237,
        'lbs' => 453.59237,
        'pound' => 453.59237,
        'pounds' => 453.59237,
        'oz' => 28.349523125,
        'ounce' => 28.349523125,
        'ounces' => 28.349523125,
    ];
}

/**
 * Normalize a catalogue unit string to a canonical mass token, or null if not mass.
 */
function bakery_ingredient_normalize_mass_unit(?string $unit): ?string
{
    if ($unit === null) {
        return null;
    }
    $token = strtolower(trim($unit));
    if ($token === '') {
        return null;
    }
    $token = str_replace(['.', ' '], '', $token);
    $map = [
        'g' => 'g',
        'gram' => 'g',
        'grams' => 'g',
        'kg' => 'kg',
        'kilogram' => 'kg',
        'kilograms' => 'kg',
        'lb' => 'lb',
        'lbs' => 'lb',
        'pound' => 'lb',
        'pounds' => 'lb',
        'oz' => 'oz',
        'ounce' => 'oz',
        'ounces' => 'oz',
    ];
    return $map[$token] ?? null;
}

/**
 * Normalize a catalogue unit to gallon, litre, quart, or each.
 */
function bakery_ingredient_normalize_count_or_volume_unit(?string $unit): ?string
{
    if ($unit === null) {
        return null;
    }
    $token = strtolower(trim($unit));
    if ($token === '') {
        return null;
    }
    $token = str_replace(['.', ' '], '', $token);
    $map = [
        'gal' => 'gal',
        'gallon' => 'gal',
        'gallons' => 'gal',
        'galon' => 'gal',
        'galones' => 'gal',
        'l' => 'l',
        'lt' => 'l',
        'liter' => 'l',
        'litre' => 'l',
        'liters' => 'l',
        'litres' => 'l',
        'litro' => 'l',
        'litros' => 'l',
        'qt' => 'qt',
        'quart' => 'qt',
        'quarts' => 'qt',
        'cuarto' => 'qt',
        'cuartos' => 'qt',
        'each' => 'each',
        'ea' => 'each',
        'pcs' => 'each',
        'pc' => 'each',
        'count' => 'each',
        'unidad' => 'each',
        'unidades' => 'each',
        'ct' => 'each',
    ];
    return $map[$token] ?? null;
}

/**
 * Documented density in lb per US gallon, or null when the ingredient is not
 * a named liquid. Water's default is not used as a guess for unknown liquids.
 */
function bakery_ingredient_known_liquid_density(?string $ingredientName, ?string $unit = null): ?float
{
    $classified = bakery_formula_classify_ingredient((string)$ingredientName, (string)$unit);
    if (empty($classified['liquid'])) {
        return null;
    }
    $kind = (string)($classified['kind'] ?? '');
    if ($kind === '' || $kind === 'default_liquid' || $kind === 'dry' || $kind === 'count') {
        return null;
    }
    $density = $classified['density_lb_per_gal'] ?? null;
    if ($density === null || (float)$density <= 0) {
        return null;
    }
    return (float)$density;
}

/**
 * Grams in one US gallon for a documented density.
 */
function bakery_ingredient_grams_per_gallon(float $densityLbPerGal): float
{
    return $densityLbPerGal * (float)BAKERY_GRAMS_PER_LB;
}

/**
 * Convert a quantity in a mass unit to grams, or null when the unit is not supported.
 * Volume and count stay null here so package costing does not guess a density.
 */
function bakery_ingredient_unit_to_grams(float $quantity, ?string $unit): ?float
{
    $normalized = bakery_ingredient_normalize_mass_unit($unit);
    if ($normalized === null) {
        return null;
    }
    $factors = bakery_ingredient_mass_unit_factors();
    return $quantity * $factors[$normalized];
}

/**
 * Convert grams into a target mass unit for display, or null when unsupported.
 */
function bakery_ingredient_grams_to_unit(float $grams, ?string $unit): ?float
{
    $normalized = bakery_ingredient_normalize_mass_unit($unit);
    if ($normalized === null) {
        return null;
    }
    $factors = bakery_ingredient_mass_unit_factors();
    return $grams / $factors[$normalized];
}

/**
 * Convert a catalogue quantity to grams.
 * Mass always converts. Gallon / litre / quart convert only with a known density.
 * Each converts only when $gramsPerEach is a positive number.
 */
function bakery_ingredient_quantity_to_grams(
    float $quantity,
    ?string $unit,
    ?string $ingredientName = null,
    ?float $gramsPerEach = null
): ?float {
    $mass = bakery_ingredient_unit_to_grams($quantity, $unit);
    if ($mass !== null) {
        return $mass;
    }
    $kind = bakery_ingredient_normalize_count_or_volume_unit($unit);
    if ($kind === 'each') {
        if ($gramsPerEach === null || $gramsPerEach <= 0) {
            return null;
        }
        return $quantity * $gramsPerEach;
    }
    if ($kind === null) {
        return null;
    }
    $density = bakery_ingredient_known_liquid_density($ingredientName, $unit);
    if ($density === null) {
        return null;
    }
    $gramsPerGal = bakery_ingredient_grams_per_gallon($density);
    if ($kind === 'gal') {
        return $quantity * $gramsPerGal;
    }
    if ($kind === 'qt') {
        return $quantity * ($gramsPerGal / 4.0);
    }
    if ($kind === 'l') {
        return $quantity * ($gramsPerGal / (float)BAKERY_LITRES_PER_US_GALLON);
    }
    return null;
}

/**
 * Convert grams into the catalogue unit when that conversion is honest.
 */
function bakery_ingredient_grams_to_quantity(
    float $grams,
    ?string $unit,
    ?string $ingredientName = null,
    ?float $gramsPerEach = null
): ?float {
    $mass = bakery_ingredient_grams_to_unit($grams, $unit);
    if ($mass !== null) {
        return $mass;
    }
    $one = bakery_ingredient_quantity_to_grams(1.0, $unit, $ingredientName, $gramsPerEach);
    if ($one === null || $one <= 0) {
        return null;
    }
    return $grams / $one;
}

/**
 * Whether an ingredient row's catalogue unit can be compared to formula grams.
 * Volume needs the ingredient name so a density can be looked up.
 */
function bakery_ingredient_stock_unit_comparable(?string $unit, ?string $ingredientName = null): bool
{
    if (bakery_ingredient_normalize_mass_unit($unit) !== null) {
        return true;
    }
    $kind = bakery_ingredient_normalize_count_or_volume_unit($unit);
    if ($kind === null || $kind === 'each') {
        return false;
    }
    return bakery_ingredient_known_liquid_density($ingredientName, $unit) !== null;
}

/**
 * Format a quantity with its unit for display.
 */
function bakery_ingredient_format_quantity(float $quantity, ?string $unit, int $decimals = 2): string
{
    $unit = trim((string)$unit);
    $formatted = rtrim(rtrim(number_format($quantity, $decimals, '.', ''), '0'), '.');
    return $unit !== '' ? $formatted . ' ' . $unit : $formatted;
}

/**
 * Show grams in the unit people count, when that conversion is honest.
 * Otherwise show kilograms or grams.
 */
function bakery_ingredient_format_grams_in_catalogue_unit(
    float $grams,
    ?string $unit,
    ?string $ingredientName = null
): string {
    $inUnit = bakery_ingredient_grams_to_quantity($grams, $unit, $ingredientName);
    if ($inUnit !== null && bakery_ingredient_normalize_count_or_volume_unit($unit) !== null
        && bakery_ingredient_normalize_count_or_volume_unit($unit) !== 'each'
    ) {
        return bakery_ingredient_format_quantity($inUnit, $unit, 2);
    }
    if ($inUnit !== null && bakery_ingredient_normalize_mass_unit($unit) !== null) {
        return bakery_ingredient_format_quantity($inUnit, $unit, 2);
    }
    if (abs($grams) >= 1000) {
        return number_format($grams / 1000, 3) . ' kg';
    }
    return number_format($grams, 1) . ' g';
}
