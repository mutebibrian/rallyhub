<?php
// ============================================================
// Rally Hub — Sprint classification (two lanes, two loops)
// Each loop is one run on Lane A and one run on Lane B. The stages are numbered in running
// order, e.g. SS1 Lane A + SS2 Lane B = Loop 1, SS3 Lane A + SS4 Lane B = Loop 2 (the nth
// stage of a lane belongs to Loop n). Total = all loops, penalties included.
// Used by the Sprint Results Sheet (sprint_sheet.php) and the on-screen sprint classification
// in admin_results.php. Needs classRows() from admin_results.php.
// Columns: Pos | No. | Crew | Vehicle | Class | Loop 1: Lane A, Lane B, Loop total |
//          Loop 2: Lane A, Lane B, Loop total | Total Time | SR | Diff Leader | Diff Previous | Status
// ============================================================

/** Stage name with its loop: "Lane A" / "Lane A 2" / "Lane A (Loop 1)" → "Lane A (Loop $loop)" */
function sprint_loop_name(string $name, int $loop): string {
    $base = trim(preg_replace(['/\s*\(\s*loop\s*\d+\s*\)\s*$/i', '/\s+\d+$/'], '', trim($name)));
    return ($base !== '' ? $base : 'Stage') . " (Loop $loop)";
}

/** Lane and loop of every stage: [sid => ['lane' => 'A', 'loop' => 1, 'code' => 'SS1']], lanes, loop count */
function sprint_plan(array $sections): array {
    $plan = []; $seen = []; $i = 0; $lanes = [];
    foreach ($sections as $s) {
        $nm = trim(($s['section_name'] ?? '') . ' ' . ($s['section_code'] ?? ''));
        $lane = preg_match('/\blane\s*([A-Z])\b/i', $nm, $m) ? strtoupper($m[1]) : chr(65 + ($i % 2));
        $loop = ($seen[$lane] = ($seen[$lane] ?? 0) + 1);
        $plan[(int)$s['id']] = ['lane' => $lane, 'loop' => $loop, 'code' => trim((string)($s['section_code'] ?? ''))];
        $lanes[$lane] = true; $i++;
    }
    ksort($lanes);
    return [$plan, array_keys($lanes), $seen ? max($seen) : 0];
}

/** SSR Art. 12.6 maximum time per lane pass = fastest time on that pass + 5 min.
 *  Returns [[car => [sid => time incl. penalties, null = DSQ]], [car => [sid => true if the maximum was given]]] */
function sprint_times(array $results, array $plan, int $extra = 300): array {
    $fast = [];
    foreach ($results as $sid => $rs) foreach ($rs as $x)
        if (($x['status'] ?? '') === 'classified' && $x['time_seconds'] !== null && empty($x['restart']) && (!isset($fast[$sid]) || (float)$x['time_seconds'] < $fast[$sid])) $fast[$sid] = (float)$x['time_seconds'];
    $runOf = []; $maxOf = [];
    foreach ($results as $sid => $rs) foreach ($rs as $x) {
        $c = trim((string)($x['car_number'] ?? '')); $sid = (int)$sid; $st = (string)($x['status'] ?? '');
        if ($c === '' || !isset($plan[$sid])) continue;
        $pen = (float)($x['penalty_seconds'] ?? 0) + (float)($x['road_penalty_seconds'] ?? 0);   // stage + road-section penalties
        $max = isset($fast[$sid]) ? $fast[$sid] + $extra : null;
        if (!empty($x['restart']) && $max !== null) {
            // restarted after failing this lane: Art. 12.6 maximum (fastest time on the lane + 5 min)
            // in place of the general restart rule; other penalties still count
            $rs = 0.0; foreach ($x['penalty_items'] ?? [] as $it) if (in_array($it['rule'] ?? '', ['restart_ss', 'restart_sss'], true)) $rs += (float)($it['seconds'] ?? 0);
            $t = $max + max(0.0, $pen - $rs); $capped = true;
        } elseif ($st === 'classified' && $x['time_seconds'] !== null) {
            $raw = (float)$x['time_seconds']; $capped = $max !== null && $raw > $max + 0.0005;
            $t = ($capped ? $max : $raw) + $pen;
        } elseif ($st === 'dnf' && $max !== null) { $t = $max + $pen; $capped = true; }   // lane not completed
        elseif ($st === 'dnf') continue;                                                    // nobody has a time yet
        elseif ($st === 'dsq') { $t = null; $capped = false; }
        else continue;                                                                      // DNS: not run
        if (!array_key_exists($sid, $runOf[$c] ?? []) || ($t !== null && ($runOf[$c][$sid] === null || $t < $runOf[$c][$sid]))) {
            $runOf[$c][$sid] = $t; $maxOf[$c][$sid] = $capped;
        }
    }
    // A lane with no record at all, before a lane the crew did run in the same loop: it did not
    // complete that lane, so it gets the maximum too (Art. 12.6). Lanes after its last one are not
    // filled, so a crew still waiting to run a lane during the event is not given a maximum.
    $order = array_keys($plan);
    foreach ($runOf as $c => $got) foreach ($order as $i => $sid) {
        if (array_key_exists($sid, $got) || !isset($fast[$sid])) continue;
        foreach (array_slice($order, $i + 1) as $later)
            if ($plan[$later]['loop'] === $plan[$sid]['loop'] && array_key_exists($later, $got)) {
                $runOf[$c][$sid] = $fast[$sid] + $extra; $maxOf[$c][$sid] = true; break;
            }
    }
    return [$runOf, $maxOf];
}

/** Returns ['rows', 'best' => [loop => fastest loop total], 'loop2Done' (all loops complete), 'loopsRun', 'loops', 'lanes', 'after', 'plan'] */
function sprint_build(PDO $pdo, int $eventId, array $sections, array $results, array $devices, array $legs): array {
    [$plan, $lanes, $loops] = sprint_plan($sections);
    $runsNeeded = count($plan);

    // --- Restart after retirement (Art. 54.2) per car → "SR"
    $restart = [];
    foreach ($results as $sid => $rows) foreach ($rows as $r) if (!empty($r['restart'])) $restart[trim((string)($r['car_number'] ?? ''))] = true;

    // --- Each car's time on each stage (time + penalties), with the maximum time of SSR Art. 12.6:
    // a car that fails to complete a lane, or is slower than the fastest time + 5 min, is given
    // the fastest time on that lane pass + 5 min and stays in the event.
    [$runOf, $maxOf] = sprint_times($results, $plan);
    $quit = [];   // DNS on a stage (withdrew) or DSQ: out of the event
    foreach ($results as $sid => $rs) foreach ($rs as $x) if (isset($plan[(int)$sid]) && in_array($x['status'] ?? '', ['dns', 'dsq'], true)) $quit[trim((string)($x['car_number'] ?? ''))] = $x['status'];

    // --- Rows: every crew with a result (CRC and 2WD included)
    $rows = classRows($results, $sections, $devices, $legs, '*');
    $loopsRun = 0;
    foreach ($rows as &$r) {
        $car = trim((string)$r['car_number']);
        $r['loops'] = []; $done = 0; $sum = 0.0; $broken = false;
        for ($L = 1; $L <= $loops; $L++) {
            $lp = ['lanes' => [], 'total' => null]; $all = true; $lt = 0.0;
            foreach ($lanes as $ln) {
                $sid = null; foreach ($plan as $id => $p) if ($p['lane'] === $ln && $p['loop'] === $L) { $sid = $id; break; }
                if ($sid === null) { $lp['lanes'][$ln] = null; continue; }
                if (array_key_exists($sid, $runOf[$car] ?? [])) {
                    $t = $runOf[$car][$sid];
                    $lp['lanes'][$ln] = ['time' => $t, 'code' => $plan[$sid]['code'], 'out' => $t === null, 'max' => !empty($maxOf[$car][$sid])];
                    if ($t === null) { $all = false; $broken = true; } else { $lt += $t; if (!$broken) { $sum += $t; $done++; } }
                } else { $lp['lanes'][$ln] = null; $all = false; }
            }
            if ($all) { $lp['total'] = $lt; $loopsRun = max($loopsRun, $L); }
            $r['loops'][$L] = $lp;
        }
        $r['runs'] = $done;                       // stages completed in order, before any retirement
        $r['run_total'] = $done ? $sum : null;
        $r['sr'] = isset($restart[$car]);
        // a lane not completed is not a retirement here (Art. 12.6): only a DSQ, or a DNS on a stage (withdrawn)
        $r['out_status'] = $quit[$car] ?? (($r['out_status'] ?? '') === 'dsq' ? 'dsq' : null);
        $r['out'] = $r['out_status'] !== null;
    }
    unset($r);

    // Fastest loop time in each loop → "FASTEST"
    $best = [];
    foreach ($rows as $r) foreach ($r['loops'] as $L => $lp) if ($lp['total'] !== null && (!isset($best[$L]) || $lp['total'] < $best[$L])) $best[$L] = $lp['total'];

    // Official only when every crew still running has a time on every stage
    $running = array_filter($rows, fn($r) => !$r['out']);
    $allDone = $rows && $runsNeeded > 0 && $running && !array_filter($running, fn($r) => $r['runs'] < $runsNeeded);
    // "after Loop n": the loops every crew still running has completed
    $minRuns = $running ? min(array_map(fn($r) => $r['runs'], $running)) : 0;
    $loopsAll = count($lanes) ? intdiv($minRuns, count($lanes)) : 0;
    $after = $allDone ? 'Loop ' . $loops : ($loopsAll >= 1 ? 'Loop ' . $loopsAll : 'Loop 1 (in progress)');

    // Ranking: crews still running and with more stages done first, then the total of those stages.
    // Retired crews are listed after, unranked (their completed loop times stay visible).
    foreach ($rows as &$r) { $r['ok'] = !$r['out'] && $r['runs'] > 0; $r['grand_total'] = $r['ok'] ? $r['run_total'] : null; }
    unset($r);
    usort($rows, fn($a, $b) => $b['ok'] <=> $a['ok']
        ?: ($a['ok'] ? ($b['runs'] <=> $a['runs'] ?: $a['grand_total'] <=> $b['grand_total']) : strnatcmp((string)$a['car_number'], (string)$b['car_number'])));
    $pos = 0; $lead = []; $prev = [];
    foreach ($rows as &$r) {
        if (!$r['ok']) { $r['pos'] = ''; continue; }
        $r['pos'] = ++$pos; $k = $r['runs'];   // gaps only between crews that have done the same stages
        $r['dfl'] = isset($lead[$k]) ? round($r['grand_total'] - $lead[$k], 3) : null;
        $r['dpv'] = isset($prev[$k]) ? round($r['grand_total'] - $prev[$k], 3) : null;
        $lead[$k] ??= $r['grand_total']; $prev[$k] = $r['grand_total'];
    }
    unset($r);
    return ['rows' => $rows, 'best' => $best, 'loop2Done' => (bool)$allDone, 'loopsRun' => $loopsRun,
            'loops' => $loops, 'lanes' => $lanes, 'after' => $after, 'plan' => $plan, 'runsNeeded' => $runsNeeded];
}

/** Rows of one class only, ranked again within that class (positions and gaps) */
function sprint_rerank(array $rows): array {
    $pos = 0; $lead = []; $prev = [];
    foreach ($rows as &$r) {
        if (!$r['ok']) { $r['pos'] = ''; continue; }
        $r['pos'] = ++$pos; $k = $r['runs'];
        $r['dfl'] = isset($lead[$k]) ? round($r['grand_total'] - $lead[$k], 3) : null;
        $r['dpv'] = isset($prev[$k]) ? round($r['grand_total'] - $prev[$k], 3) : null;
        $lead[$k] ??= $r['grand_total']; $prev[$k] = $r['grand_total'];
    }
    unset($r);
    return $rows;
}
/** Gold / silver / bronze boxes for the first three ranked crews */
function sprint_podium(array $rows): string {
    $top = array_slice(array_values(array_filter($rows, fn($r) => $r['ok'])), 0, 3);
    if (!$top) return '';
    $o = '<div class="pods">';
    foreach ($top as $i => $r) {
        $n = $i + 1; $no = trim((string)$r['car_number']);
        $o .= '<div class="podb p' . $n . '"><span class="md md' . $n . '">' . $n . '</span><div class="pn"><b>#' . h($no) . ' ' . h(sp_name($r['driver_name'] ?? '')) . '</b><span>' . h(sp_name($r['co_driver'] ?? '')) . '&nbsp;</span></div><div class="pt">' . h(sp_t($r['grand_total'])) . '</div></div>';
    }
    return $o . '</div>';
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
function sp_status($r, int $runsNeeded = 0) {
    if (!empty($r['out_status']) && isset(['dnf' => 1, 'dns' => 1, 'dsq' => 1][$r['out_status']])) return ['dnf' => 'RETIRED', 'dns' => !empty($r['runs']) ? 'RETIRED' : 'DID NOT START', 'dsq' => 'DISQUALIFIED'][$r['out_status']];
    if ($r['ok']) return ($runsNeeded && $r['runs'] >= $runsNeeded) ? 'FINISHED' : 'RUNNING';
    return 'NOT CLASSIFIED';
}

/** The classification table, exactly the sheet's columns */
function sprint_table(array $rows, array $best, array $SP = [], bool $srStatus = true): string {   // $srStatus false: no SR and Status columns
    $loops = max(1, (int)($SP['loops'] ?? 2)); $lanes = $SP['lanes'] ?? ['A', 'B']; $need = (int)($SP['runsNeeded'] ?? 0);
    $codes = [];   // [loop][lane] => 'SS1'
    foreach ($SP['plan'] ?? [] as $p) $codes[$p['loop']][$p['lane']] = $p['code'];
    ob_start(); ?>
  <table class="sprint">
    <thead>
      <tr><th rowspan="2">Pos</th><th rowspan="2">No.</th><th rowspan="2">Crew</th><th rowspan="2">Vehicle</th><th rowspan="2">Class</th>
        <?php for ($L = 1; $L <= $loops; $L++): ?><th colspan="<?= count($lanes) + 1 ?>" class="lp">Loop <?= $L ?></th><?php endfor; ?>
        <th rowspan="2">Total<br>Time</th><?php if ($srStatus): ?><th rowspan="2">SR</th><?php endif; ?><th rowspan="2">Diff<br>Leader</th><th rowspan="2">Diff<br>Previous</th><?php if ($srStatus): ?><th rowspan="2">Status</th><?php endif; ?></tr>
      <tr><?php for ($L = 1; $L <= $loops; $L++): foreach ($lanes as $ln): ?><th class="ln">Lane <?= h($ln) ?><?php if (!empty($codes[$L][$ln])): ?><small><?= h($codes[$L][$ln]) ?></small><?php endif; ?></th><?php endforeach; ?><th class="lt">Loop <?= $L ?><br>Time</th><?php endfor; ?></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $no = trim((string)$r['car_number']); $no = '#' . (ctype_digit($no) ? str_pad($no, 2, '0', STR_PAD_LEFT) : $no);
        $crew = implode(' / ', array_filter([sp_name($r['driver_name'] ?? ''), sp_name($r['co_driver'] ?? '')], fn($x) => $x !== ''));
        $veh = sp_name(trim((string)($r['car_model'] ?? '') ?: (string)($r['vehicle_name'] ?? ''))); ?>
      <tr class="<?= $r['ok'] ? ((int)$r['pos'] >= 1 && (int)$r['pos'] <= 3 ? 'pod p' . (int)$r['pos'] : '') : 'nc' ?>">
        <td class="pc"><?= $r['ok'] && (int)$r['pos'] <= 3 ? '<span class="md md' . (int)$r['pos'] . '">' . (int)$r['pos'] . '</span>' : h($r['pos']) ?></td><td><?= h($no) ?></td><td><?= h($crew) ?></td><td><?= h($veh) ?></td><td><?= h(trim((string)($r['class'] ?? ''))) ?></td>
        <?php for ($L = 1; $L <= $loops; $L++): $lp = $r['loops'][$L] ?? ['lanes' => [], 'total' => null];
            foreach ($lanes as $ln): $x = $lp['lanes'][$ln] ?? null; ?>
          <td class="t"><?= $x ? ($x['out'] ? 'DSQ' : h(sp_t($x['time'])) . (!empty($x['max']) ? '<span class="w">MAX</span>' : '')) : '' ?></td>
          <?php endforeach;
            $win = $lp['total'] !== null && isset($best[$L]) && abs($lp['total'] - $best[$L]) < 0.0005; ?>
          <td class="t lt<?= $win ? ' b' : '' ?>"><?= $lp['total'] !== null ? h(sp_t($lp['total'])) . ($win ? '<span class="w">FASTEST</span>' : '') : '' ?></td>
        <?php endfor; ?>
        <td class="t tot"><?= $r['ok'] ? h(sp_t($r['grand_total'])) : '' ?></td>
        <?php if ($srStatus): ?><td><?= $r['sr'] ? 'SR' : '' ?></td><?php endif; ?>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dfl'])) : '' ?></td>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dpv'])) : '' ?></td>
        <?php if ($srStatus): ?><td><?= h(sp_status($r, $need)) ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php
    return ob_get_clean();
}
