<?php
// === ERROR DISPLAY (per your standard) ===
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');

/*
AWOTMAN + BTC 12m Log-Return Rolling Z (Shifted +Nd) + Recession Bars
- AWOTMAN (Monthly) on primary y-axis
- BTC: ln(P[t]/P[t-365]) rolling Z-score, plotted at t+SHIFT_DAYS on y2
- Recession bars from JHDUSRGDPBR (1 = recession), shaded red
- Extra: red horizontal line at y=4.0; orange vertical bars when AWOTMAN<4 and not in recession
- Plot only from PLOT_CUTOFF onward; calculations use full history
*/

// -------------------- CONFIG --------------------
$CFG = [
  // Labels & titles
  'label_awot'   => "Average Weekly Overtime Hours of Production and Nonsupervisory Employees, Manufacturing",
  'title'        => "AWOTMAN & BTC 12m Log-Return Rolling Z (Shifted +%SHIFT%d) + Recession Bars",

  // Data & plotting controls
  'plot_cutoff'  => "2012-10-01",                                   // visible plot start (no calc impact)
  'shift_days'   => isset($_GET['shift']) ? intval($_GET['shift']) : 486,  // forward shift for BTC (days)
  'roll_days'    => isset($_GET['roll_days']) ? max(50, intval($_GET['roll_days'])) : 1000, // trailing window
  'min_obs_cap'  => 252,                                            // minimum obs required (capped by roll_days)

  // Sources
  'fred_base'    => "https://fred.stlouisfed.org/graph/fredgraph.csv",

  // DB
  'db_host'      => 'xxx',
  'db_user'      => 'xxx',
  'db_pass'      => 'xxx',
  'db_name'      => 'xxx',
];

$today   = date('Y-m-d');
$min_obs = min($CFG['min_obs_cap'], $CFG['roll_days']);

// Helper
function dateAddDays($dateStr, $days) {
  $dt = new DateTime($dateStr);
  $dt->modify(($days >= 0 ? '+' : '') . $days . ' days');
  return $dt->format('Y-m-d');
}

// -------------------- FRED: AWOTMAN (Monthly) --------------------
$fredUrlAwot = $CFG['fred_base'] . '?' . http_build_query([
  'id' => 'AWOTMAN',
  'cosd' => '1956-01-01',
  'coed' => $today,             // dynamic end date
  'fq'   => 'Monthly',
  'fam'  => 'avg',
  'transformation' => 'lin',
  'vintage_date'   => $today,
  'revision_date'  => $today,
  'nd'   => '1956-01-01'
]);
$fredCsvAwot = @file_get_contents($fredUrlAwot);
if ($fredCsvAwot === false) {
  $err = error_get_last();
  die("Failed to fetch AWOTMAN from FRED." . ($err ? " ".$err['message'] : ""));
}

// Parse AWOTMAN → keep only >= cutoff for plotting
$awot_dates_plot = [];
$awot_vals_plot  = [];
$fp = fopen('php://memory', 'r+');
fwrite($fp, $fredCsvAwot);
rewind($fp);
$header = fgetcsv($fp); // expect DATE,AWOTMAN
while (($row = fgetcsv($fp)) !== false) {
  if (count($row) < 2) continue;
  $d = trim($row[0]);
  $v = trim($row[1]);
  if ($d === '' || $v === '.' || !is_numeric($v)) continue;
  if ($d >= $CFG['plot_cutoff']) {
    $awot_dates_plot[] = $d;
    $awot_vals_plot[]  = (float)$v;
  }
}
fclose($fp);

// -------------------- FRED: JHDUSRGDPBR (Quarterly recession indicator) --------------------
$fredUrlRecess = $CFG['fred_base'] . '?' . http_build_query([
  'id' => 'JHDUSRGDPBR',
  'cosd' => '1967-10-01',
  'coed' => $today,             // dynamic end date
  'fq'   => 'Quarterly',
  'fam'  => 'avg',
  'transformation' => 'lin',
  'vintage_date'   => $today,
  'revision_date'  => $today,
  'nd'   => '1967-10-01'
]);
$fredCsvRecess = @file_get_contents($fredUrlRecess);
if ($fredCsvRecess === false) {
  $err = error_get_last();
  die("Failed to fetch JHDUSRGDPBR from FRED." . ($err ? " ".$err['message'] : ""));
}

// Parse recession series → contiguous [start,end) ranges where value==1
$rec_dates = [];  // all dates
$rec_vals  = [];  // 0/1 values
$fp = fopen('php://memory', 'r+');
fwrite($fp, $fredCsvRecess);
rewind($fp);
$header = fgetcsv($fp); // expect DATE,JHDUSRGDPBR
while (($row = fgetcsv($fp)) !== false) {
  if (count($row) < 2) continue;
  $d = trim($row[0]);
  $v = trim($row[1]);
  if ($d === '' || ($v !== '0' && $v !== '1')) continue;
  $rec_dates[] = $d;
  $rec_vals[]  = intval($v);
}
fclose($fp);

// Merge contiguous 1's into ranges (shade within plot window)
$recession_ranges = [];
$in = false;
$start = null;
for ($i=0; $i<count($rec_dates); $i++) {
  $d = $rec_dates[$i];
  $v = $rec_vals[$i];
  if (!$in && $v === 1) { $in = true; $start = $d; }
  if ($in && ($v === 0 || $i === count($rec_dates)-1)) {
    // end = next stamp if available else today; this shades until next period start
    $end = ($i+1 < count($rec_dates)) ? $rec_dates[$i+1] : $today;
    if ($start <= $today && $end >= $CFG['plot_cutoff']) {
      $recession_ranges[] = ['start' => max($start, $CFG['plot_cutoff']), 'end' => $end];
    }
    $in = false; $start = null;
  }
}

// Quick helper to test if a date is inside any recession range
function inRecession($date, $ranges) {
  foreach ($ranges as $r) {
    if ($date >= $r['start'] && $date < $r['end']) return true;
  }
  return false;
}

// -------------------- BTC: daily → 12m log return → rolling Z → shift +SHIFT_DAYS --------------------
$mysqli = new mysqli($CFG['db_host'], $CFG['db_user'], $CFG['db_pass'], $CFG['db_name']);
if ($mysqli->connect_error) die("DB connection failed: " . $mysqli->connect_error);

$res = $mysqli->query("SELECT date, value FROM `Bitcoin-USD` WHERE value > 0 ORDER BY date ASC");
if (!$res) die("BTC query failed: " . $mysqli->error);

$btcAll = []; // date => close
while ($row = $res->fetch_assoc()) {
  $d = substr($row['date'], 0, 10);
  $btcAll[$d] = (float)$row['value'];
}
$res->free();
$mysqli->close();

$btc_dates = array_keys($btcAll);
sort($btc_dates);
$btc_prices = [];
foreach ($btc_dates as $d) $btc_prices[] = $btcAll[$d];
$date_to_idx = array_flip($btc_dates);

// 12m log return: lr[t] = ln(P[t]/P[t-365])
$logret_dates = [];
$logret_vals  = [];
for ($i = 0; $i < count($btc_dates); $i++) {
  $d = $btc_dates[$i];
  $d_lookback = dateAddDays($d, -365);
  if (!isset($date_to_idx[$d_lookback])) continue;
  $j = $date_to_idx[$d_lookback];
  $p_now = $btc_prices[$i];
  $p_prv = $btc_prices[$j];
  if ($p_prv <= 0) continue;
  $logret_dates[] = $d;
  $logret_vals[]  = log($p_now / $p_prv);
}

// Rolling Z over trailing window
$z_by_date = [];
$eps = 1e-12;
for ($i=0; $i<count($logret_vals); $i++) {
  $start = max(0, $i - $CFG['roll_days'] + 1);
  $n     = $i - $start + 1;
  if ($n < $min_obs) continue;
  $sum = 0.0; for ($k=$start; $k<=$i; $k++) $sum += $logret_vals[$k];
  $mu  = $sum / $n;
  $acc = 0.0; for ($k=$start; $k<=$i; $k++) { $dlt = $logret_vals[$k]-$mu; $acc += $dlt*$dlt; }
  $sigma = sqrt($acc / $n);
  $z = ($logret_vals[$i] - $mu) / max($sigma, $eps);
  $z_by_date[$logret_dates[$i]] = $z;
}

// Shift forward +SHIFT_DAYS and apply cutoff on shifted date
$btc_dates_shifted = [];
$btc_z_shifted     = [];
foreach ($z_by_date as $d_unshifted => $zval) {
  $d_shift = dateAddDays($d_unshifted, $CFG['shift_days']);
  if ($d_shift >= $CFG['plot_cutoff']) {
    $btc_dates_shifted[] = $d_shift;
    $btc_z_shifted[]     = $zval;
  }
}

// -------------------- Build shapes --------------------
// 1) Recession rectangles (red)
$shapes = [];
foreach ($recession_ranges as $r) {
  $shapes[] = [
    'type' => 'rect',
    'xref' => 'x',
    'yref' => 'paper',
    'x0'   => $r['start'],
    'x1'   => $r['end'],
    'y0'   => 0,
    'y1'   => 1,
    'fillcolor' => 'rgba(255,0,0,0.12)',
    'line' => ['width' => 0],
    'layer' => 'below'
  ];
}

// 2) Horizontal threshold line at y=4.0 on AWOTMAN axis (red)
$shapes[] = [
  'type' => 'line',
  'xref' => 'paper',   // span full x range
  'yref' => 'y',
  'x0'   => 0,
  'x1'   => 1,
  'y0'   => 4.0,
  'y1'   => 4.0,
  'line' => ['color' => 'rgba(255,0,0,0.9)', 'width' => 1.5, 'dash' => 'dash'],
  'layer'=> 'above'
];

// 3) Orange vertical bars: AWOTMAN < 4.0 and NOT in recession
//    Merge contiguous months into spans
$orange_ranges = [];
$in_orange = false;
$start_orange = null;
for ($i=0; $i<count($awot_dates_plot); $i++) {
  $d = $awot_dates_plot[$i];
  $v = $awot_vals_plot[$i];
  $cond = ($v < 4.0) && !inRecession($d, $recession_ranges);
  if (!$in_orange && $cond) { $in_orange = true; $start_orange = $d; }
  $next_d = ($i+1 < count($awot_dates_plot)) ? $awot_dates_plot[$i+1] : dateAddDays($d, 31);
  if ($in_orange && (!$cond || $i === count($awot_dates_plot)-1)) {
    $end_orange = $next_d; // shade up to the next month (exclusive)
    $orange_ranges[] = ['start' => $start_orange, 'end' => $end_orange];
    $in_orange = false; $start_orange = null;
  }
}
// Add orange shapes
foreach ($orange_ranges as $r) {
  $shapes[] = [
    'type' => 'rect',
    'xref' => 'x',
    'yref' => 'paper',
    'x0'   => $r['start'],
    'x1'   => $r['end'],
    'y0'   => 0,
    'y1'   => 1,
    'fillcolor' => 'rgba(255,165,0,0.18)', // orange with a bit more opacity
    'line' => ['width' => 0],
    'layer' => 'below'
  ];
}

// Front-end title
$title_text = str_replace('%SHIFT%', (string)$CFG['shift_days'], $CFG['title']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title><?=htmlspecialchars($title_text)?></title>
  <script src="https://cdn.plot.ly/plotly-2.35.2.min.js"></script>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <style>
    body { margin:0; background:#0b0f14; color:#e5e5e5; font-family: system-ui, -apple-system, Segoe UI, Roboto, "Helvetica Neue", Arial, "Noto Sans", "Liberation Sans", sans-serif; }
    .wrap { max-width: 1480px; margin: 24px auto; padding: 0 12px; }
    h1 { font-size: 18px; font-weight: 600; margin: 6px 0 14px; color:#e5e5e5; }
    .chart { width: 100%; height: 900px; }
    .note { font-size: 12px; color:#9aa4af; margin-top:10px; line-height:1.5; }
    .pill { display:inline-block; padding:2px 8px; border-radius:12px; background:#15202b; margin-right:8px; font-size:11px; color:#cbd5e1; }
    .toolbar { margin-bottom:10px; font-size:12px; color:#cbd5e1; }
    .toolbar a { color:#8ab4ff; text-decoration:none; margin-right:10px; }
  </style>
</head>
<body>
  <div class="wrap">
    <h1><?=htmlspecialchars($title_text)?></h1>

    <div class="toolbar">
      <span class="pill">Shift: <?=intval($CFG['shift_days'])?> days</span>
      <span class="pill">Rolling window: <?=intval($CFG['roll_days'])?> days</span>
      <span class="pill">Min obs: <?=intval($min_obs)?></span>
      <span class="pill">Plot from: <?=htmlspecialchars($CFG['plot_cutoff'])?></span>
      <a href="?shift=365&roll_days=<?=$CFG['roll_days']?>">shift=365</a>
      <a href="?shift=486&roll_days=<?=$CFG['roll_days']?>">shift=486</a>
      <a href="?shift=<?=$CFG['shift_days']?>&roll_days=750">roll_days=750</a>
      <a href="?shift=<?=$CFG['shift_days']?>&roll_days=1000">roll_days=1000</a>
    </div>

    <div id="chart" class="chart"></div>

    <div class="note">
      AWOTMAN: <?=htmlspecialchars($CFG['label_awot'])?><br/>
      BTC: 12m log return ln(P[t]/P[t-365]) → rolling Z (<?=intval($CFG['roll_days'])?>d), plotted at t+<?=intval($CFG['shift_days'])?> days.<br/>
      Recessions: JHDUSRGDPBR=1 shaded red. Orange bars: AWOTMAN&lt;4.0 and not in recession. FRED coed: <?=htmlspecialchars($today)?>.
    </div>
  </div>

  <script>
  (function() {
    const awotDates = <?=json_encode($awot_dates_plot, JSON_UNESCAPED_SLASHES)?>;
    const awotVals  = <?=json_encode($awot_vals_plot,  JSON_UNESCAPED_SLASHES)?>;

    const btcDatesS = <?=json_encode($btc_dates_shifted, JSON_UNESCAPED_SLASHES)?>;
    const btcZRoll  = <?=json_encode($btc_z_shifted,     JSON_UNESCAPED_SLASHES)?>;

    const shapes = <?=json_encode($shapes, JSON_UNESCAPED_SLASHES)?>;

    const awotTrace = {
      name: <?=json_encode($CFG['label_awot'])?>,
      x: awotDates,
      y: awotVals,
      mode: 'lines',
      line: { width: 2.4 },
      hovertemplate: '%{x}<br>AWOTMAN: %{y:.2f}<extra></extra>',
      yaxis: 'y'
    };

    const btcTrace = {
      name: 'BTC 12m Log-Return Rolling Z (shifted +<?=intval($CFG['shift_days'])?>d)',
      x: btcDatesS,
      y: btcZRoll,
      mode: 'lines',
      line: { width: 1.8, dash: 'dot' },
      hovertemplate: '%{x}<br>BTC 12m log Z: %{y:.2f}<extra></extra>',
      yaxis: 'y2'
    };

    const layout = {
      paper_bgcolor: '#0b0f14',
      plot_bgcolor:  '#0b0f14',
      font: { color:'#e5e5e5', size:12 },
      margin: { l: 68, r: 68, t: 30, b: 50 },
      showlegend: true,
      legend: { orientation: 'h', yanchor: 'bottom', y: 1.02, xanchor: 'left', x: 0 },

      xaxis: {
        gridcolor: '#1b2733',
        zeroline: false,
        showspikes: true,
        spikemode: 'across',
        spikecolor: '#6b7785',
        spikethickness: 1
      },

      yaxis: {
        title: <?=json_encode($CFG['label_awot'])?>,
        gridcolor: '#1b2733',
        zeroline: false,
        tickformat: '.2f'
      },

      yaxis2: {
        title: 'BTC 12m Log-Return Rolling Z [shifted +<?=intval($CFG['shift_days'])?>d]',
        overlaying: 'y',
        side: 'right',
        gridcolor: '#1b2733',
        zeroline: true,
        zerolinewidth: 1
      },

      shapes: shapes
    };

    const config = {
      responsive: true,
      displaylogo: false,
      modeBarButtonsToRemove: ['lasso2d', 'select2d']
    };

    Plotly.newPlot('chart', [awotTrace, btcTrace], layout, config);
  })();
  </script>
</body>
</html>
