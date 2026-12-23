<?php
/**
 * Planning Console, part 7 of 16: 4.5 Row summary and sparkline.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.5 Row summary and sparkline
 * --------------------------------------------------------------------- */

function bakery_planning_row_summary(
    array $customerOrders,
    array $photoDays,
    array $underRecordedDates,
    array $standingPcsByDow,
    array $cellsForward,
    string $D,
    array $th,
    bool $partial,
    ?string $today = null
): array {
    $today = $today ?? date('Y-m-d');
    $onDemand = array_sum(array_map('intval', $standingPcsByDow)) <= 0;
    $weeks = (int)$th['sparkline_weeks'];
    $buckets = [];
    for ($k = 0; $k < $weeks; $k++) {
        $from = bakery_planning_add_days($D, -7 * ($k + 1));
        $to = bakery_planning_add_days($D, -7 * $k - 1);
        $hatched = false;
        foreach (bakery_planning_date_range($from, $to) as $d) {
            if (empty($underRecordedDates[$d])) {
                continue;
            }
            if ($onDemand || (int)($standingPcsByDow[bakery_planning_dow($d)] ?? 0) > 0) {
                $hatched = true;
                break;
            }
        }
        $ordered = 0;
        $kept = null;
        // Kept is only comparable with the pieces of the same closed stops. A stop never
        // closed out adds its pieces to ordered but nothing to kept, so it is counted apart.
        $orderedConfirmed = 0;
        $keptN = 0;
        $stopsN = 0;
        foreach ($customerOrders as $d => $o) {
            $d = (string)($o['order_date'] ?? $d);
            if ($d < $from || $d > $to || bakery_planning_is_carry($o)) {
                continue;
            }
            $ordered += (int)$o['pcs'];
            if ((int)$o['pcs'] > 0) {
                $stopsN++;
            }
            if (bakery_planning_order_confirmed($o) && ($o['delivered_pieces'] ?? null) !== null) {
                $kept = (int)($kept ?? 0) + (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
                $orderedConfirmed += (int)$o['pcs'];
                $keptN++;
            }
        }
        $noKept = $hatched || $kept === null;
        $buckets[$k] = [
            'from' => $from,
            'to' => $to,
            'ordered' => $hatched ? null : $ordered,
            'kept' => $hatched ? null : $kept,
            'ordered_confirmed' => $noKept ? null : $orderedConfirmed,
            'kept_n' => $noKept ? null : $keptN,
            'stops_n' => $hatched ? null : $stopsN,
            'hatched' => $hatched,
        ];
    }
    $clean = [];
    foreach ($buckets as $b) {
        if (!$b['hatched']) {
            $clean[] = (int)$b['ordered'];
        }
    }
    $typicalWeek = count($clean) >= (int)$th['typical_min'] ? bakery_planning_median($clean) : null;
    $trend = null;
    if ($typicalWeek !== null && $typicalWeek > 0 && count($clean) >= 2) {
        $recent = ($clean[0] + $clean[1]) / 2;
        $trend = (int)round(($recent / $typicalWeek - 1) * 100);
    }

    $histFrom = bakery_planning_add_days($D, -(int)$th['history_days']);
    $histTo = bakery_planning_add_days($D, -1);
    $keptN = 0;
    $sumKept = 0;
    $sumPcs = 0;
    $sumCredits = 0;
    $sumDelivered = 0;
    $last = null;
    $lastLimit = min($D, $today);
    foreach ($customerOrders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o)) {
            continue;
        }
        if ($d >= $histFrom && $d <= $histTo && bakery_planning_order_confirmed($o) && ($o['delivered_pieces'] ?? null) !== null) {
            $keptN++;
            $sumKept += (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
            $sumPcs += (int)$o['pcs'];
            $sumCredits += (int)($o['credits_taken_back'] ?? 0);
            $sumDelivered += (int)$o['delivered_pieces'];
        }
        if ($d < $lastLimit && (int)$o['pcs'] > 0 && ($last === null || $d > $last['date'])) {
            $outcome = 'no_driver';
            if (($o['assignment_id'] ?? null) !== null) {
                $outcome = bakery_planning_order_closed($o) ? 'closed' : 'not_closed';
            }
            $pd = $photoDays[$d] ?? null;
            $last = [
                'date' => $d,
                'pcs' => (int)$o['pcs'],
                'driver_id' => ($o['assignment_id'] ?? null) !== null ? (int)$o['driver_id'] : null,
                'outcome' => $outcome,
                'photo_id' => $pd !== null ? ($pd['after_id'] ?? $pd['any_id'] ?? null) : null,
            ];
        }
    }
    $thin = $keptN < (int)$th['kept_min_n'];
    $keptPct = (!$thin && $sumPcs > 0) ? (int)round(100 * $sumKept / $sumPcs) : null;
    $returnsPct = (!$thin && $sumDelivered > 0) ? (int)round(100 * $sumCredits / $sumDelivered) : null;

    $next = null;
    $nextFrom = max($D, $today);
    ksort($cellsForward);
    foreach ($cellsForward as $d => $cell) {
        $d = (string)($cell['date'] ?? $d);
        if ($d < $nextFrom) {
            continue;
        }
        if (in_array($cell['state'] ?? '', ['matches', 'changed', 'one_off', 'missing', 'forecast', 'unrouted', 'planned'], true)
            && (int)($cell['eff_qty'] ?? 0) > 0) {
            $next = [
                'date' => $d,
                'pcs' => (int)$cell['eff_qty'],
                'driver_id' => $cell['driver_id'] ?? null,
                'basis' => (string)$cell['state'],
            ];
            break;
        }
    }

    return [
        'buckets' => $buckets,
        'typical_week' => $typicalWeek,
        'trend_pct' => $trend,
        'kept_n' => $keptN,
        'kept_pct' => $keptPct,
        'returns_pct' => $returnsPct,
        'last' => $last,
        'next' => $next,
        'partial' => $partial,
    ];
}

/** Server-rendered 8-week bars. A hatched week is full height and never drawn as 0. */
function bakery_planning_sparkline_svg(array $buckets): string
{
    $ordered = $buckets;
    krsort($ordered);
    $ordered = array_values($ordered);
    $max = 0;
    foreach ($ordered as $b) {
        if (empty($b['hatched']) && $b['ordered'] !== null) {
            $max = max($max, (int)$b['ordered']);
        }
    }
    $e = static function ($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    };
    $svg = '<svg class="pc-spark" viewBox="0 0 88 24" width="88" height="24" role="img" aria-label="'
        . $e(bakery_t('planning_console.sparkline_label')) . '">';
    foreach ($ordered as $i => $b) {
        $x = (int)($i * 11);
        $fromLabel = bakery_planning_date_short((string)$b['from']);
        if (!empty($b['hatched'])) {
            $svg .= '<rect class="pc-spark__na" x="' . $x . '" y="2" width="10" height="22"><title>'
                . $e(bakery_t('planning_console.sparkline_bar_unrecorded', ['date' => $fromLabel])) . '</title></rect>';
            continue;
        }
        $ord = (int)$b['ordered'];
        $kept = $b['kept'];
        // Kept against the pieces of the same closed stops (older buckets carry no such field).
        $oc = array_key_exists('ordered_confirmed', $b) ? $b['ordered_confirmed'] : ($kept !== null ? $ord : null);
        $keptN = array_key_exists('kept_n', $b) ? $b['kept_n'] : null;
        $stopsN = array_key_exists('stops_n', $b) ? $b['stops_n'] : null;
        $partialWeek = $kept !== null && $keptN !== null && $stopsN !== null && (int)$keptN < (int)$stopsN;
        if ($kept === null) {
            $title = bakery_t('planning_console.sparkline_bar_no_kept', ['date' => $fromLabel, 'pieces' => bakery_planning_num($ord)]);
        } elseif ($partialWeek) {
            $title = bakery_t('planning_console.sparkline_bar_partial', [
                'date' => $fromLabel,
                'pieces' => bakery_planning_num($ord),
                'kept' => bakery_planning_num((int)$kept),
                'confirmed' => bakery_planning_num((int)$oc),
                'stops' => bakery_planning_n('closed_stops', (int)$keptN),
            ]);
        } else {
            $title = bakery_t('planning_console.sparkline_bar', [
                'date' => $fromLabel,
                'pieces' => bakery_planning_num($ord),
                'kept' => bakery_planning_num((int)$kept),
            ]);
        }
        if ($ord <= 0 || $max <= 0) {
            $svg .= '<rect class="pc-spark__zero" x="' . $x . '" y="23" width="10" height="1"><title>' . $e($title) . '</title></rect>';
            continue;
        }
        $h = max(1, (int)round($ord / $max * 22));
        $svg .= '<g><title>' . $e($title) . '</title>'
            . '<rect class="pc-spark__bar" x="' . $x . '" y="' . (int)(24 - $h) . '" width="10" height="' . $h . '"></rect>';
        if ($kept !== null && (int)$kept > 0 && $oc !== null && (int)$oc > 0) {
            // The inner bar's share of the week bar is kept / pieces of the closed stops.
            $kh = max(1, min($h, (int)round($h * min((int)$kept, (int)$oc) / (int)$oc)));
            $svg .= '<rect class="pc-spark__kept' . ($partialWeek ? ' pc-spark__kept--partial' : '') . '" x="' . ($x + 2) . '" y="' . (int)(24 - $kh) . '" width="6" height="' . $kh . '"></rect>';
        }
        $svg .= '</g>';
    }
    return $svg . '</svg>';
}

