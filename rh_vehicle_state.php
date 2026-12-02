<?php
/**
 * Vehicle state for map icons — FIA Regional Rally Tracking spec, table 2-6:
 *   transport_moving  white      transport_stopped  grey
 *   stage_moving      black      stage_stopped      yellow (no button pressed)
 *   ok                green      sos                red
 * Staff-only: OK/SOS must never be shown to the public (FIA 2.3.3 / 2.3.5).
 *
 *   $states = rh_vehicle_states($pdo, [device_id => speed_kph, ...]);
 */
const RH_MOVING_KPH = 5.0;

function rh_vehicle_states(PDO $pdo, array $speedByDevice): array {
    if (!$speedByDevice) return [];
    $ids = implode(',', array_map('intval', array_keys($speedByDevice)));

    $onStage = [];
    try {
        $onStage = array_flip($pdo->query("SELECT DISTINCT device_id FROM active_section_runs
                                           WHERE status = 'in_progress' AND device_id IN ($ids)")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {}

    // Latest crew signal per car in the last 30 minutes: OK / SOS from the driver
    // panel or app (alerts table) and from tracker buttons (devices.safety_status).
    $signal = [];   // device_id => ['sos'|'ok', unix_time, acknowledged]
    try {
        $rows = $pdo->query("SELECT device_id, alert_type, is_acknowledged, UNIX_TIMESTAMP(created_at) AS t
                             FROM alerts WHERE alert_type IN ('sos','ok') AND device_id IN ($ids)
                               AND created_at >= NOW() - INTERVAL 30 MINUTE
                             ORDER BY created_at")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $signal[$r['device_id']] = [$r['alert_type'], (int)$r['t'], (int)$r['is_acknowledged']];
    } catch (Throwable $e) {}
    try {
        $rows = $pdo->query("SELECT id, safety_status, UNIX_TIMESTAMP(safety_updated_at) AS t FROM devices
                             WHERE id IN ($ids) AND safety_status IS NOT NULL
                               AND safety_updated_at >= NOW() - INTERVAL 30 MINUTE")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $kind = strpos($r['safety_status'], 'sos') === 0 ? 'sos' : (strpos($r['safety_status'], 'ok') === 0 ? 'ok' : null);
            if ($kind && (!isset($signal[$r['id']]) || $r['t'] >= $signal[$r['id']][1])) $signal[$r['id']] = [$kind, (int)$r['t'], 0];
        }
    } catch (Throwable $e) {}

    $out = [];
    foreach ($speedByDevice as $id => $speed) {
        $moving = (float)$speed >= RH_MOVING_KPH;
        $sig = $signal[$id] ?? null;
        if ($sig && $sig[0] === 'sos' && !$sig[2])      $out[$id] = 'sos';   // red until Race Control acknowledges it
        elseif ($sig && $sig[0] === 'ok' && !$moving)   $out[$id] = 'ok';    // green while the car is stopped
        elseif (isset($onStage[$id]))                    $out[$id] = $moving ? 'stage_moving' : 'stage_stopped';
        else                                             $out[$id] = $moving ? 'transport_moving' : 'transport_stopped';
    }
    return $out;
}
