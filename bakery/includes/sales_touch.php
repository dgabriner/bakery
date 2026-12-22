<?php
/**
 * One-tap lead touches for the sales lead page.
 *
 * A touch writes one activity row (with kind when the column exists), the
 * next follow-up date, and the stage together. It does not change contact
 * fields, notes, or any other lead column.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sales_leads.php';

/**
 * Catalog text when the integrator has added the key; otherwise English or
 * Spanish fallbacks so the lead page does not print raw keys.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_sales_copy(string $key, array $params = []): string
{
    $locale = (function_exists('bakery_locale') && bakery_locale() === 'es') ? 'es' : 'en';
    $text = '';
    if (function_exists('bakery_load_lang_catalog')) {
        $catalog = bakery_load_lang_catalog($locale);
        $text = trim((string)($catalog[$key] ?? ''));
        if ($text === '' && $locale !== 'en') {
            $text = trim((string)(bakery_load_lang_catalog('en')[$key] ?? ''));
        }
    } elseif (function_exists('bakery_t')) {
        $translated = bakery_t($key);
        if ($translated !== $key) {
            $text = $translated;
        }
    }
    if ($text === '') {
        $fallbacks = bakery_sales_copy_fallbacks();
        $text = (string)($fallbacks[$locale][$key] ?? $fallbacks['en'][$key] ?? $key);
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
 * @return array{en:array<string,string>,es:array<string,string>}
 */
function bakery_sales_copy_fallbacks(): array
{
    return [
        'en' => [
            'sales_detail.contact_person' => 'Contact person',
            'sales_touch.open_duplicate' => 'Open the other lead',
            'sales_touch.open_customer' => 'Open customer',
            'sales_touch.reach' => 'Reach them',
            'sales_touch.call' => 'Call',
            'sales_touch.text' => 'Text',
            'sales_touch.add_phone' => 'Add phone',
            'sales_touch.add_address' => 'Add address',
            'sales_touch.directions' => 'Directions',
            'sales_touch.title' => 'Log a touch',
            'sales_touch.kind.visit' => 'Visit',
            'sales_touch.kind.call' => 'Call',
            'sales_touch.kind.text' => 'Text',
            'sales_touch.kind.sample' => 'Sample left',
            'sales_touch.kind.no_answer' => 'No answer',
            'sales_touch.kind.not_interested' => 'Not interested',
            'sales_touch.note' => 'Note (optional)',
            'sales_touch.when' => 'When',
            'sales_touch.followup' => 'Next follow-up',
            'sales_touch.follow_tomorrow' => 'Tomorrow',
            'sales_touch.follow_plus3' => '+3 days',
            'sales_touch.follow_next_week' => 'Next week',
            'sales_touch.follow_plus2w' => '+2 weeks',
            'sales_touch.follow_pick' => 'Pick a date',
            'sales_touch.stage_optional' => 'Stage (optional)',
            'sales_touch.stage_keep' => 'Keep current stage',
            'sales_touch.linked_won' => 'This lead is already a customer and stays in Won.',
            'sales_touch.save' => 'Save touch',
            'sales_touch.saved' => 'Saved',
            'sales_touch.error.followup_required' => 'Pick the next follow-up.',
            'sales_touch.error.bad_kind' => 'Pick what happened.',
            'signup.chip_sent' => 'Sent',
            'signup.chip_opened' => 'Opened',
            'signup.chip_signed_up' => 'Signed up',
            'signup.chip_expired' => 'Expired',
            'signup.link_language' => 'Language for the link and text',
            'signup.lang_en' => 'English',
            'signup.lang_es' => 'Español',
            'signup.send_again' => 'Send again',
            'signup.check_followup' => 'Check sign-up',
        ],
        'es' => [
            'sales_detail.contact_person' => 'Persona de contacto',
            'sales_touch.open_duplicate' => 'Abrir el otro prospecto',
            'sales_touch.open_customer' => 'Abrir cliente',
            'sales_touch.reach' => 'Contactar',
            'sales_touch.call' => 'Llamar',
            'sales_touch.text' => 'Mensaje',
            'sales_touch.add_phone' => 'Agregar teléfono',
            'sales_touch.add_address' => 'Agregar dirección',
            'sales_touch.directions' => 'Cómo llegar',
            'sales_touch.title' => 'Registrar visita',
            'sales_touch.kind.visit' => 'Visita',
            'sales_touch.kind.call' => 'Llamada',
            'sales_touch.kind.text' => 'Mensaje',
            'sales_touch.kind.sample' => 'Dejé muestra',
            'sales_touch.kind.no_answer' => 'No contestó',
            'sales_touch.kind.not_interested' => 'No le interesa',
            'sales_touch.note' => 'Nota (opcional)',
            'sales_touch.when' => 'Cuándo',
            'sales_touch.followup' => 'Próximo seguimiento',
            'sales_touch.follow_tomorrow' => 'Mañana',
            'sales_touch.follow_plus3' => '+3 días',
            'sales_touch.follow_next_week' => 'La próxima semana',
            'sales_touch.follow_plus2w' => '+2 semanas',
            'sales_touch.follow_pick' => 'Elegir fecha',
            'sales_touch.stage_optional' => 'Etapa (opcional)',
            'sales_touch.stage_keep' => 'Dejar la etapa actual',
            'sales_touch.linked_won' => 'Este prospecto ya es cliente y se queda en Ganado.',
            'sales_touch.save' => 'Guardar',
            'sales_touch.saved' => 'Guardado',
            'sales_touch.error.followup_required' => 'Elija el próximo seguimiento.',
            'sales_touch.error.bad_kind' => 'Elija qué pasó.',
            'signup.chip_sent' => 'Enviado',
            'signup.chip_opened' => 'Abierto',
            'signup.chip_signed_up' => 'Se registró',
            'signup.chip_expired' => 'Venció',
            'signup.link_language' => 'Idioma del enlace y del mensaje',
            'signup.lang_en' => 'English',
            'signup.lang_es' => 'Español',
            'signup.send_again' => 'Enviar de nuevo',
            'signup.check_followup' => 'Revisar registro',
        ],
    ];
}

/** @return list<string> */
function bakery_sales_touch_kinds(): array
{
    return ['visit', 'call', 'text', 'sample', 'no_answer', 'not_interested'];
}

function bakery_sales_touch_kind_ready(PDO $db): bool
{
    return function_exists('column_exists') && column_exists($db, 'lead_activity', 'kind');
}

function bakery_sales_touch_kind_label(string $kind): string
{
    return bakery_sales_copy('sales_touch.kind.' . $kind);
}

/**
 * Follow-up date from a chip, or from a picked date.
 */
function bakery_sales_touch_followup_date(string $chip, string $picked, string $today): ?string
{
    $base = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$base) {
        return null;
    }
    switch ($chip) {
        case 'tomorrow':
            return $base->modify('+1 day')->format('Y-m-d');
        case 'plus3':
            return $base->modify('+3 days')->format('Y-m-d');
        case 'next_week':
            return $base->modify('+7 days')->format('Y-m-d');
        case 'plus2w':
            return $base->modify('+14 days')->format('Y-m-d');
        case 'pick':
            return bakery_sales_leads_date_only($picked);
        case '':
            return null;
        default:
            return null;
    }
}

/**
 * Today, or up to 7 days back. Future dates are refused.
 */
function bakery_sales_touch_activity_date(string $raw, string $today): ?string
{
    $day = $raw === '' ? $today : bakery_sales_leads_date_only($raw);
    if ($day === null) {
        return null;
    }
    $todayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    $dayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    if (!$todayDt || !$dayDt) {
        return null;
    }
    $oldest = $todayDt->modify('-7 days')->format('Y-m-d');
    if ($day > $today || $day < $oldest) {
        return null;
    }
    return $day;
}

/**
 * Phone digits for tel: and sms: links, or '' when none can be read.
 *
 * @param array<string, mixed> $lead
 */
function bakery_sales_touch_phone_digits(array $lead): string
{
    $phone = trim((string)($lead['phone'] ?? ''));
    if ($phone === '') {
        $phone = (string)(bakery_sales_leads_parse_phone((string)($lead['contact_channel'] ?? '')) ?? '');
    }
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (function_exists('bakery_normalize_phone')) {
        $normalized = bakery_normalize_phone($phone);
        if ($normalized !== '') {
            return $normalized;
        }
    }
    return strlen($digits) >= 7 ? $digits : '';
}

/**
 * @param array<string, mixed> $input
 * @return array{ok:bool,error?:string,id?:int,external_id?:string}
 */
function bakery_sales_touch_apply(PDO $db, array $input, int $userId): array
{
    if (!bakery_sales_leads_ready($db)) {
        return ['ok' => false, 'error' => 'schema_missing'];
    }
    $leadId = (int)($input['internal_id'] ?? 0);
    if ($leadId <= 0) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $kind = strtolower(trim((string)($input['kind'] ?? '')));
    if (!in_array($kind, bakery_sales_touch_kinds(), true)) {
        return ['ok' => false, 'error' => 'bad_kind'];
    }
    $today = date('Y-m-d');
    $activityDate = bakery_sales_touch_activity_date(trim((string)($input['activity_date'] ?? '')), $today);
    if ($activityDate === null) {
        return ['ok' => false, 'error' => 'bad_touch_date'];
    }
    $note = bakery_sales_leads_text($input['note'] ?? '');
    if ($kind === 'not_interested' && $note === null) {
        return ['ok' => false, 'error' => 'missing_reason'];
    }

    $stageRaw = trim((string)($input['stage'] ?? ''));
    $followChip = trim((string)($input['followup'] ?? ''));
    $followPicked = trim((string)($input['next_action_date'] ?? ''));
    $followDate = bakery_sales_touch_followup_date($followChip, $followPicked, $today);
    if ($kind !== 'not_interested' && $followChip !== '' && $followDate === null) {
        return ['ok' => false, 'error' => 'bad_next_action_date'];
    }
    if ($kind !== 'not_interested' && $followChip === '') {
        return ['ok' => false, 'error' => 'followup_required'];
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM leads WHERE id = ? FOR UPDATE');
        $stmt->execute([$leadId]);
        $lead = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lead)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'not_found'];
        }
        $fromStage = (string)($lead['stage'] ?? 'New');
        if (!in_array($fromStage, bakery_sales_leads_stages(), true)) {
            $fromStage = 'New';
        }
        $toStage = $fromStage;
        if ($kind === 'not_interested') {
            $toStage = 'Lost';
            $followDate = null;
        } elseif ($stageRaw !== '') {
            $matched = null;
            foreach (bakery_sales_leads_stages() as $candidate) {
                if (strcasecmp($stageRaw, $candidate) === 0) {
                    $matched = $candidate;
                    break;
                }
            }
            if ($matched === null) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'bad_stage'];
            }
            $toStage = $matched;
        }
        $linked = !empty($lead['customer_id']);
        if ($linked && $fromStage === 'Won' && $toStage !== 'Won') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'linked_won'];
        }

        $kindReady = bakery_sales_touch_kind_ready($db);
        if ($kindReady) {
            $insert = $db->prepare(
                'INSERT INTO lead_activity (lead_id, activity_date, user_id, note, stage_from, stage_to, kind)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $leadId,
                $activityDate,
                $userId > 0 ? $userId : null,
                $note,
                $fromStage !== $toStage ? $fromStage : null,
                $fromStage !== $toStage ? $toStage : null,
                $kind,
            ]);
        } else {
            $fallbackNote = $note;
            $kindLabel = bakery_sales_touch_kind_label($kind);
            if ($fallbackNote === null) {
                $fallbackNote = $kindLabel;
            } elseif (stripos($fallbackNote, $kindLabel) !== 0) {
                $fallbackNote = $kindLabel . ': ' . $fallbackNote;
            }
            bakery_sales_leads_log(
                $db,
                $leadId,
                $userId,
                $fallbackNote,
                $fromStage !== $toStage ? $fromStage : null,
                $fromStage !== $toStage ? $toStage : null,
                $activityDate
            );
        }

        $status = bakery_sales_leads_stage_to_status($toStage);
        if ($kind === 'not_interested') {
            $update = $db->prepare(
                'UPDATE leads
                 SET stage = ?, status = ?, next_action = NULL, next_action_date = NULL, last_updated = ?
                 WHERE id = ?'
            );
            $update->execute([$toStage, $status, $today, $leadId]);
        } else {
            $update = $db->prepare(
                'UPDATE leads
                 SET stage = ?, status = ?, next_action_date = ?, last_updated = ?
                 WHERE id = ?'
            );
            $update->execute([$toStage, $status, $followDate, $today, $leadId]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('sales touch: ' . $error->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }

    $external = trim((string)($lead['external_id'] ?? ''));
    return [
        'ok' => true,
        'id' => $leadId,
        'external_id' => $external,
    ];
}
