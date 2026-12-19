<?php
// ============================================================
// Rally Hub — Sprint classification (two lanes, Loop 1 / Loop 2)
// Used by the Sprint Results Sheet (sprint_sheet.php) and the on-screen
// sprint classification in admin_results.php. Needs classRows() from admin_results.php.
// Columns: Pos | No. | Crew | Vehicle | Class | Loop 1 Time | Lane | Loop 2 Time | Lane |
//          Total Time | SR | Diff Leader | Diff Previous | Status
// ============================================================

/** Returns ['rows' => …, 'best' => [loop1, loop2], 'loop2Done' => bool, 'loopsRun' => int] */
function sprint_build(PDO $pdo, int $eventId, array $sections, array $results, array $devices, array $legs): array {
    // --- Lane of each stage: "Lane A" / "Lane B" in the stage name, else in stage order A, B, …
    $laneOf = []; $i = 0;
    foreach ($sections as $s) {
        $nm = trim(($s['section_name'] ?? '') . ' ' . ($s['section_code'] ?? ''));
        $laneOf[(int)$s['id']] = preg_match('/\blane\s*([A-Z])\b/i', $nm, $m) ? strtoupper($m[1]) : chr(65 + $i);
        $i++;
    }
    $secOrder = array_flip(array_map(fn($s) => (int)$s['id'], $sections));

    // --- When each car started each lane (its earlier run is Loop 1)
    $startAt = [];   // [car][sid] => timestamp
    try {
        $q = $pdo->prepare("SELECT d.car_number, st.section_id, st.start_time FROM section_times st JOIN devices d ON d.id = st.device_id
                            WHERE st.event_id = ? AND st.start_time IS NOT NULL");
        $q->execute([$eventId]);
        foreach ($q as $r) $startAt[trim((string)$r['car_number'])][(int)$r['section_id']] = strtotime($r['start_time']);
    } catch (Throwable $e) {}
    if ($sections) try {
        $ids = array_map(fn($s) => (int)$s['id'], $sections);
        $q = $pdo->prepare("SELECT rhs.rally_section_id AS sid, st.car_number, st.start_time FROM rhl_start_times st
                            JOIN rhl_sections rhs ON rhs.id = st.section_id
                            WHERE rhs.rally_section_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND st.start_time IS NOT NULL");
        $q->execute($ids);
        foreach ($q as $r) { $c = trim((string)$r['car_number']); $sid = (int)$r['sid']; $startAt[$c][$sid] ??= strtotime($r['start_time']); }
    } catch (Throwable $e) {}

    // --- Restart after retirement (Art. 54.2) per car → "SR"
    $restart = [];
    foreach ($results as $sid => $rows) foreach ($rows as $r) if (!empty($r['restart'])) $restart[trim((string)($r['car_number'] ?? ''))] = true;

    // --- Each car's run on each lane, straight from the times (the overall total stops at a retirement,
    //     but a crew that retires in Loop 2 still shows its Loop 1 time)
    $runOf = [];   // [car][sid] => seconds (time + penalties), or null for a run that ended DNF / DSQ
    foreach ($results as $sid => $rs) foreach ($rs as $x) {
        $c = trim((string)($x['car_number'] ?? '')); if ($c === '') continue;
        $ok = ($x['status'] ?? '') === 'classified' && $x['time_seconds'] !== null;
        if (!$ok && !in_array($x['status'] ?? '', ['dnf', 'dsq'], true)) continue;   // DNS: the lane was not run
        $t = $ok ? (float)$x['time_seconds'] + (float)($x['penalty_seconds'] ?? 0) : null;
        if (!array_key_exists((int)$sid, $runOf[$c] ?? []) || ($t !== null && ($runOf[$c][(int)$sid] === null || $t < $runOf[$c][(int)$sid]))) $runOf[$c][(int)$sid] = $t;
    }

    // --- Rows: overall order (every crew, CRC and 2WD included)
    $rows = classRows($results, $sections, $devices, $legs, '*');
    $loopsRun = 0;
    foreach ($rows as &$r) {
        $car = trim((string)$r['car_number']);
        $runs = [];
        foreach ($runOf[$car] ?? [] as $sid => $t) $runs[] = ['sid' => (int)$sid, 'time' => $t, 'at' => $startAt[$car][(int)$sid] ?? null];
        usort($runs, fn($a, $b) => ($a['at'] !== null && $b['at'] !== null && $a['at'] !== $b['at']) ? $a['at'] <=> $b['at'] : ($secOrder[$a['sid']] ?? 0) <=> ($secOrder[$b['sid']] ?? 0));
        $r['loops'] = array_map(fn($x) => ['time' => $x['time'], 'lane' => $laneOf[$x['sid']] ?? ''], array_slice($runs, 0, 2));
        $loopsRun = max($loopsRun, count($r['loops']));
        $r['sr'] = isset($restart[$car]);
    }
    unset($r);
    // Fastest Loop 1 and Loop 2 → "WINNER"
    $best = [0 => null, 1 => null];
    foreach ($rows as $r) foreach ([0, 1] as $L) if (isset($r['loops'][$L]['time']) && ($best[$L] === null || $r['loops'][$L]['time'] < $best[$L])) $best[$L] = $r['loops'][$L]['time'];
    // Official results only once Loop 2 is complete: every crew still running has both loop times
    $loop2Done = $rows && $loopsRun >= 2 && !array_filter($rows, fn($r) => !empty($r['missing']) && empty($r['out_status']));
    // Until then the crews have run different lanes, so they are ranked on their Loop 1 time
    if ($rows && !$loop2Done) {
        foreach ($rows as &$r) { $r['ok'] = isset($r['loops'][0]['time']); $r['grand_total'] = $r['ok'] ? $r['loops'][0]['time'] : null; }
        unset($r);
        usort($rows, fn($a, $b) => $b['ok'] <=> $a['ok'] ?: ($a['ok'] ? $a['grand_total'] <=> $b['grand_total'] : strnatcmp((string)$a['car_number'], (string)$b['car_number'])));
        $pos = 0; $lead = $prev = null;
        foreach ($rows as &$r) {
            if (!$r['ok']) { $r['pos'] = ''; continue; }
            $r['pos'] = ++$pos;
            $r['dfl'] = $lead === null ? null : round($r['grand_total'] - $lead, 3);
            $r['dpv'] = $prev === null ? null : round($r['grand_total'] - $prev, 3);
            $lead ??= $r['grand_total']; $prev = $r['grand_total'];
        }
        unset($r);
    }
    return ['rows' => $rows, 'best' => $best, 'loop2Done' => (bool)$loop2Done, 'loopsRun' => $loopsRun];
}

// --- Formatting
function sp_t($sec) {   // 2:43.000 / 1:02:43.000
    if ($sec === null) return '';
    $ms = (int)round($sec * 1000); $h = intdiv($ms, 3600000); $m = intdiv($ms % 3600000, 60000); $s = ($ms % 60000) / 1000;
    return $h ? sprintf('%d:%02d:%06.3f', $h, $m, $s) : sprintf('%d:%06.3f', $m, $s);
}
function sp_d($sec) { return $sec === null ? '–' : '+' . sp_t(abs($sec)); }   // +0:02.060
function sp_name($s) {   // keep names as entered; only ALL-CAPS ones are put in name case
    $s = trim(preg_replace('/\s+/', ' ', (string)$s));
    return ($s !== '' && $s === mb_strtoupper($s) && preg_match('/[A-Z]{3}/', $s)) ? mb_convert_case(mb_strtolower($s), MB_CASE_TITLE) : $s;
}
function sp_status($r) {
    if (!empty($r['out_status']) && isset(['dnf' => 1, 'dns' => 1, 'dsq' => 1][$r['out_status']])) return ['dnf' => 'RETIRED', 'dns' => 'DID NOT START', 'dsq' => 'DISQUALIFIED'][$r['out_status']];
    if ($r['ok']) return isset($r['loops'][1]['time']) ? 'FINISHED' : 'RUNNING';
    return ['dnf' => 'RETIRED', 'dns' => 'DID NOT START', 'dsq' => 'DISQUALIFIED'][$r['out_status'] ?? ''] ?? 'NOT CLASSIFIED';
}

/** The classification table, exactly the sheet's columns */
function sprint_table(array $rows, array $best): string {
    ob_start(); ?>
  <table>
    <thead><tr><th>Pos</th><th>No.</th><th>Crew</th><th>Vehicle</th><th>Class</th><th>Loop 1<br>Time</th><th>Lane</th><th>Loop 2<br>Time</th><th>Lane</th><th>Total Time</th><th>SR</th><th>Diff<br>Leader</th><th>Diff<br>Previous</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $no = trim((string)$r['car_number']); $no = '#' . (ctype_digit($no) ? str_pad($no, 2, '0', STR_PAD_LEFT) : $no);
        $crew = implode(' / ', array_filter([sp_name($r['driver_name'] ?? ''), sp_name($r['co_driver'] ?? '')], fn($x) => $x !== ''));
        $veh = sp_name(trim((string)($r['car_model'] ?? '') ?: (string)($r['vehicle_name'] ?? ''))); ?>
      <tr class="<?= $r['ok'] ? '' : 'nc' ?>">
        <td><?= h($r['pos']) ?></td><td><?= h($no) ?></td><td><?= h($crew) ?></td><td><?= h($veh) ?></td><td><?= h(trim((string)($r['class'] ?? ''))) ?></td>
        <?php foreach ([0, 1] as $L): $lp = $r['loops'][$L] ?? null; $win = $lp && $lp['time'] !== null && $best[$L] !== null && abs($lp['time'] - $best[$L]) < 0.0005; ?>
          <td class="t"><?= $lp ? h(sp_t($lp['time'])) . ($win ? '<span class="w">WINNER</span>' : '') : '' ?></td>
          <td class="ln<?= $win ? ' b' : '' ?>"><?= $lp ? h($lp['lane']) : '' ?></td>
        <?php endforeach; ?>
        <td class="t"><?= $r['ok'] ? h(sp_t($r['grand_total'])) : '' ?></td>
        <td><?= $r['sr'] ? 'SR' : '' ?></td>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dfl'])) : '' ?></td>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dpv'])) : '' ?></td>
        <td><?= h(sp_status($r)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php
    return ob_get_clean();
}
