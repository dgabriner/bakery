<?php
/**
 * Shared UI helpers: HTML escaping and portal status badge classes.
 * Pages keep their old helper names as thin wrappers around these.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/**
 * Escape text for HTML. Covers & < > " and '.
 */
function bakery_ui_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Portal status tone to the existing badge class.
 */
function bakery_ui_status_badge_class($tone): string
{
    $map = [
        'ok' => 'badge-ok',
        'info' => 'badge-info',
        'warn' => 'badge-warn',
        'muted' => 'badge-muted',
        'danger' => 'badge-danger',
    ];
    $key = (string)$tone;
    return $map[$key] ?? 'badge-muted';
}

/**
 * Load ui.js once on this page. Safe to call from several includes.
 */
function bakery_ui_script_tag(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    $close = function_exists('bakery_t') ? bakery_t('common.close') : 'Close';
    $href = function_exists('bakery_asset_url')
        ? bakery_asset_url('includes/ui.js')
        : 'includes/ui.js';
    // A stub that keeps escaping working if ui.js fails to load on a weak
    // connection; ui.js replaces it with the full kit when it arrives.
    $stub = <<<'JS'
window.BakeryUI=window.BakeryUI||{__stub:true,escapeHtml:function(v){return String(v==null?'':v).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});},toast:function(){return null;},enhanceToast:function(e){return e;}};
JS;
    return '<script>window.__BAKERY_UI__=window.__BAKERY_UI__||{};window.__BAKERY_UI__.close='
        . json_encode($close, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . ';' . trim($stub) . '</script>'
        . '<script src="' . bakery_ui_h($href) . '"></script>';
}
