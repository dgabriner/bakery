<?php
/**
 * One error boundary (Mission 34).
 *
 * - Uncaught exceptions, warnings, and fatals are logged with a short error_id.
 * - Non-local requests get a generic bilingual page or {"success":false,
 *   "error":"internal","error_id":...} — never SQL text, paths, or traces.
 * - Local keeps PHP's own display so developers see the trace.
 *
 * Pages that catch their own exceptions should render
 * bakery_error_message_for_user($e) instead of $e->getMessage().
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/request_log.php';

function bakery_error_boundary_is_local(): bool
{
    return defined('IS_LOCAL') && IS_LOCAL;
}

/**
 * Short sentence shown to people. English and Spanish both stay on the
 * crash page. A language-file key may replace the sentence for the active
 * language once it exists.
 *
 * @return array{en:string,es:string}
 */
function bakery_error_public_phrases(): array
{
    $english = 'Something went wrong';
    $spanish = 'Algo salió mal';
    if (function_exists('bakery_t')) {
        $text = bakery_t('error.something_went_wrong');
        if ($text !== 'error.something_went_wrong') {
            if (function_exists('bakery_locale') && bakery_locale() === 'es') {
                $spanish = $text;
            } else {
                $english = $text;
            }
        }
    }
    return ['en' => $english, 'es' => $spanish];
}

function bakery_error_public_message(): string
{
    $phrases = bakery_error_public_phrases();
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        return $phrases['es'];
    }
    return $phrases['en'];
}

function bakery_error_id(): string
{
    return date('md') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

/** Log detail once and return the short id a user can quote back to staff. */
function bakery_error_log_throwable(Throwable $e, string $context = ''): string
{
    $id = bakery_error_id();
    $line = sprintf(
        '[error_id %s]%s %s: %s in %s:%d',
        $id,
        $context !== '' ? ' [' . $context . ']' : '',
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    );
    error_log($line);
    if (function_exists('app_log')) {
        app_log($line, 'error');
    }
    return $id;
}

/**
 * Exceptions our own helpers raise for users (RuntimeException with a plain
 * sentence, InvalidArgumentException, DomainException) pass through. Anything
 * infrastructural — PDOException, ErrorException, TypeError, Error — is logged
 * and replaced by a generic message carrying an error_id.
 */
function bakery_error_message_for_user(Throwable $e, string $context = ''): string
{
    $isUserFacing = ($e instanceof InvalidArgumentException || $e instanceof DomainException
        || ($e instanceof RuntimeException && !($e instanceof PDOException) && !($e instanceof UnexpectedValueException)))
        && !bakery_error_message_looks_technical($e->getMessage());
    if ($isUserFacing) {
        return $e->getMessage();
    }
    $id = bakery_error_log_throwable($e, $context);
    if (bakery_error_boundary_is_local()) {
        return $e->getMessage() . ' [error_id ' . $id . ']';
    }
    return bakery_error_public_message() . ' (' . $id . ')';
}

/**
 * For endpoints whose validation errors are plain Exceptions with words a
 * person should read (upload checks, portal rules): keep those, but never
 * send database or PHP error text. Those are logged and replaced with the
 * public message plus an error_id the person can read out.
 */
function bakery_error_message_for_display(Throwable $e, string $context = ''): string
{
    if (!($e instanceof PDOException) && !bakery_error_message_looks_technical($e->getMessage())) {
        return $e->getMessage();
    }
    $id = bakery_error_log_throwable($e, $context);
    if (bakery_error_boundary_is_local()) {
        return $e->getMessage() . ' [error_id ' . $id . ']';
    }
    return bakery_error_public_message() . ' (' . $id . ')';
}

function bakery_error_message_looks_technical(string $message): bool
{
    return (bool)preg_match('/SQLSTATE|syntax error|Unknown column|Table \'|Duplicate entry|Integrity constraint|Call to |Undefined |stack trace|\.php:\d+|\.php on line|Uncaught/i', $message);
}

function bakery_error_boundary_wants_json(): bool
{
    if (function_exists('bakery_wants_json')) {
        return bakery_wants_json();
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return strpos($accept, 'application/json') !== false
        || substr(basename($_SERVER['SCRIPT_NAME'] ?? ''), -8) === '_api.php';
}

function bakery_error_boundary_render(string $errorId): void
{
    $phrases = bakery_error_public_phrases();
    $generic = $phrases['en'] . ' / ' . $phrases['es'];
    $wantsJson = bakery_error_boundary_wants_json();
    if (headers_sent() && !$wantsJson) {
        // Mid-page fatal: the HTML is already half out. A bare marker left
        // staff with a blank or half-drawn white screen and nothing to report,
        // so draw the same card over whatever made it to the screen.
        if (bakery_error_boundary_response_is_html()) {
            echo bakery_error_boundary_midpage_html($errorId, $generic);
        }
        return;
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    if ($wantsJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode([
            'success' => false,
            'ok' => false,
            'error' => 'internal',
            'error_id' => $errorId,
            'message' => bakery_error_public_message(),
        ]);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    $safeEn = htmlspecialchars($phrases['en'], ENT_QUOTES, 'UTF-8');
    $safeEs = htmlspecialchars($phrases['es'], ENT_QUOTES, 'UTF-8');
    echo "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>Sour Flour OS</title>"
        . '<style>body{font-family:system-ui,sans-serif;margin:0;padding:48px 20px;background:#f7f4e4;color:#36231a}main{max-width:32rem;margin:0 auto;background:#fff;border-radius:16px;padding:28px}h1{font-size:1.25rem;margin:0 0 8px}p{line-height:1.5}code{font-size:.95rem;background:#f3ecd4;padding:2px 6px;border-radius:6px}a{color:#714b37;font-weight:600;min-height:44px;display:inline-flex;align-items:center}</style></head><body><main>'
        . '<h1>' . $safeEn . '</h1>'
        . '<p>' . $safeEs . '</p>'
        . '<p>Reference / Referencia: <code>' . htmlspecialchars($errorId, ENT_QUOTES, 'UTF-8') . '</code></p>'
        . '<p><a href="javascript:history.back()">&larr; Back / Volver</a></p>'
        . '</main></body></html>';
}

/**
 * True unless the page already declared a non-HTML Content-Type (a CSV, PDF
 * or image download must not get HTML appended to it). PHP sends text/html
 * when nothing was declared.
 */
function bakery_error_boundary_response_is_html(?array $headers = null): bool
{
    $headers = $headers ?? headers_list();
    $type = null;
    foreach ($headers as $header) {
        if (stripos($header, 'content-type:') === 0) {
            $type = strtolower(trim(substr($header, 13)));
        }
    }
    return $type === null || strpos($type, 'text/html') === 0 || strpos($type, 'application/xhtml') === 0;
}

/**
 * Markup for a failure after the page started: close whatever element the
 * output stopped inside, then cover the page with the error card. The inline
 * script moves the card to <body> so a closed <details>, a hidden panel or a
 * transformed parent cannot hide it. Inline styles only: page stylesheets
 * must not restyle it.
 */
function bakery_error_boundary_midpage_html(string $errorId, string $message): string
{
    $safeId = htmlspecialchars($errorId, ENT_QUOTES, 'UTF-8');
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $link = 'color:#714b37;font-weight:600;font-size:1rem;min-height:44px;display:inline-flex;align-items:center;margin-right:20px;text-decoration:underline;background:none;border:0;padding:0;font-family:inherit';
    return "\n<!-- error_id {$safeId} -->\n"
        // Break out of an attribute, comment, script, style, textarea, title,
        // noscript, template, select or table cell the output stopped inside.
        . '\'">--></script></style></textarea></title></noscript></template></select></table>'
        . '<div id="bakeryMidpageError" role="alertdialog" aria-modal="true" aria-labelledby="bakeryMidpageErrorTitle" data-error-id="' . $safeId . '"'
        . ' style="position:fixed;top:0;right:0;bottom:0;left:0;z-index:2147483647;display:block;visibility:visible;opacity:1;overflow:auto;margin:0;padding:48px 20px;box-sizing:border-box;background:#f7f4e4;color:#36231a;font-family:system-ui,-apple-system,sans-serif;text-align:left;transform:none">'
        . '<div style="max-width:32rem;margin:0 auto;background:#fff;border-radius:16px;padding:28px;box-sizing:border-box">'
        . '<h1 id="bakeryMidpageErrorTitle" style="font-size:1.25rem;line-height:1.4;margin:0 0 12px;color:#36231a;font-weight:700;font-family:inherit">' . $safe . '</h1>'
        . '<p style="line-height:1.5;margin:0 0 12px;color:#36231a;font-family:inherit">Error ID / ID de error: <code style="font-size:.95rem;background:#f3ecd4;padding:2px 6px;border-radius:6px;color:#36231a">' . $safeId . '</code></p>'
        . '<p style="margin:0"><a href="javascript:location.reload()" style="' . $link . '">Reload / Recargar</a>'
        . '<a href="javascript:history.back()" style="' . $link . '">&larr; Back / Volver</a></p>'
        . '</div></div>'
        . '<script>(function(){var o=document.getElementById("bakeryMidpageError");if(o&&document.body&&o.parentNode!==document.body){document.body.appendChild(o);}})();</script>'
        . "\n";
}

function bakery_error_boundary_register(): void
{
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli') {
        return;
    }
    $registered = true;

    set_exception_handler(static function (Throwable $e): void {
        $id = bakery_error_log_throwable($e, 'uncaught');
        bakery_request_log_note_error('exception', $id);
        if (bakery_error_boundary_is_local()) {
            // Developers see the real trace; keep PHP's own rendering.
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n";
            return;
        }
        bakery_error_boundary_render($id);
    });

    // Warnings and notices never reach the browser outside local; they go to the log.
    set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        bakery_request_log_note_warning();
        if (bakery_error_boundary_is_local()) {
            return false; // default display for developers
        }
        error_log(sprintf('[php %d] %s in %s:%d', $severity, $message, $file, $line));
        return true;
    });

    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        if (bakery_error_boundary_is_local()) {
            bakery_request_log_note_error('fatal');
            return; // display_errors is on locally
        }
        $id = bakery_error_id();
        bakery_request_log_note_error('fatal', $id);
        error_log(sprintf('[error_id %s] [fatal] %s in %s:%d', $id, $err['message'], $err['file'], $err['line']));
        bakery_error_boundary_render($id);
    });

    // Registered after the fatal handler so its shutdown function runs last
    // and sees the error id.
    bakery_request_log_begin();
}
