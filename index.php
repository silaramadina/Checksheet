<?php
require_once __DIR__ . '/includes/session.php';
require_login();
//require_package_device(); // wajib sudah pilih Package Type & Device Name (lihat select_package.php)
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/shift_operator.php';
require_once __DIR__ . '/includes/approval_helper.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/lang.php';

require_once __DIR__ . '/includes/pr_helper.php';
require_once __DIR__ . '/includes/machine_lock.php';
if (!empty($_SESSION['operator_id']) && ($prId = pr_pending_entry($pdo, $_SESSION['operator_id']))) {
    header('Location: production_request.php?entry_id=' . $prId);
    exit;
}

$pageTitle = t('dashboard_title');

// ---------- Daftar Leader per Group (ID otomatis terisi saat leader dipilih) ----------
$leaderOptions = [
    'Dindin' => ['group' => 'Group A', 'id' => '63091458'],
    'Ririn'  => ['group' => 'Group B', 'id' => '63091480'],
    'Jajang' => ['group' => 'Group C', 'id' => '63091258'],
];

// ---------- Daftar Reject Code (0 = tidak ada reject) ----------
$rejectCodes = [
    '0' => 'Good',
    '1' => 'Double Mark',
    '2' => 'Illegible Mark',
    '3' => 'Mark Miss Oriented',
    '4' => 'Inclination',
    '5' => 'Upside Down Mark',
    '6' => 'Wrong Marking',
    '7' => 'No Mark',
    '8' => 'Others',
];

// ---------- Mode "Selesaikan Draft" ----------
// Kalau URL-nya index.php?complete_id=X, form di-prefill dari draft tsb,
// dan submit-nya nanti akan UPDATE (bukan INSERT baris baru) di save_entry.php
$completeId = (int)($_GET['complete_id'] ?? 0);
$completeEntry = null;
if ($completeId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM checksheet_entries WHERE id = ? AND status = 'draft'");
    $stmt->execute([$completeId]);
    $completeEntry = $stmt->fetch();
    if ($completeEntry && !empty($_SESSION['operator_id'])
    && $completeEntry['operator_id'] != $_SESSION['operator_id']) {
      $completeEntry = false;
    }
}

function cf($completeEntry, $key, $default = '') {
    if (!$completeEntry) return $default;
    $v = $completeEntry[$key] ?? $default;
    // Normalisasi Good/NG supaya 'ng' / 'Ng' / ' NG ' tetap terbaca 'NG'
    if (is_string($v) && strtoupper(trim($v)) === 'NG') return 'NG';
    return $v;
}

// ---------- Cek draft pending milik operator ini (belum di-Time Out) ----------
// Kalau ada, operator TIDAK BOLEH input lot baru sampai draft ini diselesaikan (time_out diisi).
// Kalau operator sedang berada di mode "Selesaikan Draft" untuk draft ini sendiri, tidak diblokir.
$pendingDraft = null;
if (!empty($_SESSION['operator_id'])) {
    $pendStmt = $pdo->prepare("SELECT * FROM checksheet_entries WHERE operator_id = ? AND status = 'draft' ORDER BY id DESC LIMIT 1");
    $pendStmt->execute([$_SESSION['operator_id']]);
    $pendingDraft = $pendStmt->fetch();
}

$blockNewEntry = false;

// ---------- Statistik ----------
$today = date('Y-m-d');

// Operator hanya melihat datanya sendiri
$filter = 'tanggal = ?';
$params = [$today];
if (!empty($_SESSION['operator_id'])) {
    $filter  .= ' AND operator_id = ?';
    $params[] = $_SESSION['operator_id'];
}

$statToday = $pdo->prepare("SELECT 
    COUNT(*) AS jml, 
    COALESCE(SUM(reject_qty),0) AS rej, 
    COALESCE(SUM(quantity_wip),0) AS wip,
    COALESCE(SUM(sample_quantity),0) AS smp
    FROM checksheet_entries WHERE $filter");
$statToday->execute($params);
$rowToday = $statToday->fetch();

$totalWip    = $rowToday['wip'];
$totalSample = $rowToday['smp'];
$totalReject = $rowToday['rej'];
$rejectRate  = $rowToday['wip'] > 0 ? round(($totalReject / $rowToday['wip']) * 100, 2) : 0;
// Yield = (WIP - Reject) / WIP x 100. Kalau belum ada WIP hari ini, tampilkan '-' (bukan 0%).
$yield       = $rowToday['wip'] > 0 ? round((($rowToday['wip'] - $totalReject) / $rowToday['wip']) * 100, 2) : null;

$hariKey = [
    'Sunday'=>'idx_day_sunday','Monday'=>'idx_day_monday','Tuesday'=>'idx_day_tuesday',
    'Wednesday'=>'idx_day_wednesday','Thursday'=>'idx_day_thursday','Friday'=>'idx_day_friday','Saturday'=>'idx_day_saturday'
];
$namaHari = t($hariKey[date('l')]);

$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$countStmt = $pdo->prepare("SELECT COUNT(*) AS c FROM checksheet_entries WHERE $filter");
$countStmt->execute($params);
$totalRows = $countStmt->fetch()['c'];
$totalPages = max(1, ceil($totalRows / $perPage));

$logStmt = $pdo->prepare("SELECT * FROM checksheet_entries WHERE $filter ORDER BY id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset);
$logStmt->execute($params);
$logs = $logStmt->fetchAll();

// ---------- Ambil status approval PC untuk baris-baris di Log Entri Hari Ini ----------
// Sekarang dibaca langsung dari checksheet_entries (sistem trigger), bukan lagi dari
// tabel shift_approvals yang lama.
// Return: null = tidak bisa dihitung (time_in kosong), false = menunggu approval,
// array = sudah di-approve (keys: stamp_status, note, by, at)
function pcApprovalStatus($pdo, $row) {
    if (empty($row['time_in'])) return null;
    $status = getApprovalStatusForEntry($pdo, $row);
    if ($status['pc'] === null) return false;
    $checks = $status['pc']['checks'] ?? [];
    $noteSummary = 'Mark: ' . ($checks['mark_appearance'] ?? '-')
        . ' | Content: ' . ($checks['marking_content'] ?? '-')
        . ' | Lead Frame: ' . ($checks['lead_frame'] ?? '-');
    return [
        'stamp_status' => $status['pc']['status'],
        'note'         => $noteSummary,
        'by'           => $status['pc']['by'],
        'at'           => $status['pc']['at'],
    ];
}

// ---------- Status tiket PE untuk draft yang sedang diselesaikan ----------
$peTickets = [];
if ($completeEntry) {
    try {
        $peStmt = $pdo->prepare("SELECT criterion_label, status, taken_by, done_by, action_note
                                 FROM pe_actions WHERE entry_id = ? ORDER BY id");
        $peStmt->execute([(int)$completeEntry['id']]);
        $peTickets = $peStmt->fetchAll();
    } catch (Throwable $e) {
        // Tabel pe_actions belum dibuat: abaikan, panel PE tidak ditampilkan
        $peTickets = [];
    }
}
$flashPe = (int)($_GET['pe'] ?? 0);

$flashSuccess = $_GET['success'] ?? '';
$flashError   = $_GET['error'] ?? '';
$flashErrorMsg = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="<?= current_lang() ?>">
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($pageTitle) ?> - Digital Checksheet</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<link href="assets/css/dashboard.css?v=1" rel="stylesheet">
</head>
<body>

<script>
  // Kamus bahasa aktif, dipakai oleh script di bagian bawah halaman ini
  // (approval panel realtime) supaya teksnya ikut bahasa yang dipilih saat login.
  window.LANG_JS = window.LANG_JS || <?= lang_to_json() ?>;
</script>

<?php include __DIR__ . '/includes/header.php'; ?>

<div class="app-body">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>

  <div class="main-content">

    <?php if ($flashSuccess): ?>
      <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bi bi-check-circle-fill me-1"></i>
        <?= $flashSuccess === 'add' ? t('idx_alert_draft_saved') : ($flashSuccess === 'complete' ? t('idx_alert_entry_completed') : ($flashSuccess === 'edit' ? t('idx_alert_entry_updated') : ($flashSuccess === 'delete' ? t('idx_alert_entry_deleted') : t('idx_alert_success_generic')))) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <?php if ($flashError === 'approval'): ?>
      <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <strong><?= t('idx_alert_cannot_save') ?></strong>
        <?= htmlspecialchars($flashErrorMsg ?: t('idx_alert_approval_default')) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php elseif ($flashError === 'validasi'): ?>
      <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <?= t('idx_alert_validation') ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <?php if ($completeEntry): ?>
      <div class="alert alert-info">
        <i class="bi bi-info-circle-fill me-1"></i>
        <?= t('idx_complete_draft_pre') ?> <strong><?= htmlspecialchars($completeEntry['lot_id']) ?></strong>.
        <?= t('idx_complete_draft_mid') ?> <strong><?= t('idx_time_out_label') ?></strong>
        <?= t('idx_complete_draft_end') ?>
      </div>
    <?php endif; ?>

    <?php if ($flashPe > 0): ?>
      <div class="alert alert-warning alert-dismissible fade show" role="alert">
        <i class="bi bi-tools me-1"></i>
        <strong>Ada sampel NG.</strong> <?= $flashPe ?> tiket sudah dikirim ke Dashboard PE / Technician untuk ditindaklanjuti.
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <?php if ($completeEntry && !empty($peTickets)): ?>
      <div class="alert alert-light border">
        <div class="fw-semibold mb-1"><i class="bi bi-tools text-primary me-1"></i> Status tindakan PE untuk lot ini</div>
        <?php
          $peLabel = ['open' => ['Menunggu PE', 'bg-danger'], 'in_progress' => ['Sedang dikerjakan', 'bg-warning text-dark'], 'done' => ['Selesai', 'bg-success']];
          foreach ($peTickets as $pt):
            $lbl = $peLabel[$pt['status']] ?? [$pt['status'], 'bg-secondary'];
            $who = $pt['status'] === 'done' ? $pt['done_by'] : $pt['taken_by'];
        ?>
          <div class="small mb-1">
            <?= htmlspecialchars($pt['criterion_label']) ?>:
            <span class="badge <?= $lbl[1] ?>"><?= $lbl[0] ?></span>
            <?php if ($who): ?><span class="text-muted">oleh <?= htmlspecialchars($who) ?></span><?php endif; ?>
            <?php if (!empty($pt['action_note'])): ?><div class="text-muted ms-2">Catatan: <?= htmlspecialchars($pt['action_note']) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php include __DIR__ . '/includes/op_confirm_panel.php'; ?>

    <?php if ($blockNewEntry): ?>
      <div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2" id="alarmBanner">
        <div>
          <i class="bi bi-exclamation-triangle-fill me-1"></i>
          <?= t('idx_block_lot') ?> <strong><?= htmlspecialchars($pendingDraft['lot_id']) ?></strong> (<?= t('idx_time_in_label') ?> <?= substr($pendingDraft['time_in'], 0, 5) ?>)
          <?= t('idx_block_not_filled') ?> <strong><?= t('idx_block_time_out') ?></strong><?= t('idx_block_cannot_new') ?>
        </div>
        <div class="d-flex gap-2">
          <a href="index.php?complete_id=<?= (int)$pendingDraft['id'] ?>" class="btn btn-light btn-sm fw-bold">
            <i class="bi bi-clock-fill me-1"></i> <?= t('idx_btn_fill_timeout_now') ?>
          </a>
          <button type="button" class="btn btn-outline-light btn-sm" id="btnMuteAlarm" onclick="muteAlarm()">
            <i class="bi bi-volume-mute-fill me-1"></i> <?= t('idx_btn_mute_alarm') ?>
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- STAT CARDS -->
    <div class="row g-3 mb-3">
      <div class="col-6 col-md">
        <div class="stat-card">
          <div class="stat-icon" style="background:var(--blue)"><i class="bi bi-camera-fill"></i></div>
          <div>
            <div class="value"><?= number_format($totalWip) ?></div>
            <div class="label"><?= t('idx_stat_total_wip') ?></div>
            <div class="sub"><?= t('idx_stat_total_wip_sub') ?></div>
          </div>
        </div>
      </div>
      <div class="col-6 col-md">
        <div class="stat-card">
          <div class="stat-icon" style="background:var(--red)"><i class="bi bi-x-octagon-fill"></i></div>
          <div>
            <div class="value"><?= number_format($totalReject) ?></div>
            <div class="label"><?= t('idx_stat_total_reject') ?></div>
            <div class="sub"><?= t('idx_stat_total_reject_sub') ?></div>
          </div>
        </div>
      </div>
      <div class="col-6 col-md">
        <div class="stat-card">
          <div class="stat-icon" style="background:var(--orange)"><i class="bi bi-percent"></i></div>
          <div>
            <div class="value"><?= $rejectRate ?>%</div>
            <div class="label"><?= t('idx_stat_reject_rate') ?></div>
            <div class="sub"><?= t('idx_stat_reject_rate_sub') ?></div>
          </div>
        </div>
      </div>
      <div class="col-6 col-md">
        <div class="stat-card">
          <div class="stat-icon" style="background:#0d9488"><i class="bi bi-check2-circle"></i></div>
          <div>
            <div class="value"><?= $yield !== null ? $yield . '%' : '-' ?></div>
            <div class="label">Yield</div>
            <div class="sub">(WIP &minus; Reject) / WIP</div>
          </div>
        </div>
      </div>
      <div class="col-6 col-md">
        <div class="stat-card">
          <div class="stat-icon" style="background:var(--navy)"><i class="bi bi-calendar-event-fill"></i></div>
          <div>
            <div class="value"><?= date('d M Y') ?></div>
            <div class="label"><?= t('date') ?></div>
            <div class="sub"><?= $namaHari ?></div>
          </div>
        </div>
      </div>
    </div>

    <!-- ENTRY FORM -->
    <form id="entryForm" method="POST" action="save_entry.php">
    <input type="hidden" name="id" id="entry_id" value="<?= $completeEntry ? (int)$completeEntry['id'] : '' ?>">

    <div class="panel mb-3">
      <h5><i class="bi bi-database-fill text-primary"></i> <?= t('idx_panel_camstar_title') ?></h5>
      <p class="panel-sub"><?= t('idx_panel_camstar_sub') ?></p>
      <div class="row g-3">
        <div class="col-md-3">
          <label><?= t('idx_label_lot_id') ?></label>
          <div class="input-group">
            <input type="text" name="lot_id" id="lot_id" class="form-control" placeholder="Scan / ketik Lot ID"
                   value="<?= htmlspecialchars(cf($completeEntry, 'lot_id')) ?>"
                   autocomplete="off" autocapitalize="characters" spellcheck="false"
                   <?= (!$completeEntry && !$blockNewEntry) ? 'autofocus' : '' ?>
                   <?= $completeEntry ? 'readonly' : ($blockNewEntry ? 'disabled' : '') ?> required>
            <?php if (!$completeEntry && !$blockNewEntry): ?>
            <button type="button" class="btn btn-outline-primary" id="btnTarikCamstar" title="Tarik data dari Camstar">
              <i class="bi bi-cloud-download-fill"></i>
            </button>
            <button type="button" class="btn btn-warning" id="btnTarikCamstarCadangan" title="Tarik dari Camstar Cadangan">
              <i class="bi bi-cloud-arrow-down"></i>
            </button>
            <?php endif; ?>
          </div>
          <div id="camstarStatus" class="form-text"></div>
          <div id="camstarCadanganStatus" class="form-text"></div>
          <?php if (!$completeEntry && !$blockNewEntry): ?>
          <div id="scannerIndicator" class="mt-1" role="button" title="Klik untuk mengaktifkan scanner"></div>
          <?php endif; ?>
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_qty_wip') ?></label>
          <input type="number" name="quantity_wip" id="quantity_wip" class="form-control camstar-locked" placeholder="0"
                 value="<?= htmlspecialchars(cf($completeEntry, 'quantity_wip')) ?>" readonly required tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_date') ?></label>
          <input type="date" name="tanggal" id="tanggal" class="form-control"
                 value="<?= $completeEntry ? htmlspecialchars($completeEntry['tanggal']) : $today ?>" <?= $blockNewEntry ? 'disabled' : '' ?> required>
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_package') ?></label>
          <input type="text" name="package" id="package" class="form-control camstar-locked" placeholder="Contoh: ABOV"
                 value="<?= htmlspecialchars(cf($completeEntry, 'package')) ?>" readonly required tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_device_name') ?></label>
          <input type="text" name="device_name" id="device_name" class="form-control camstar-locked" placeholder="Contoh: MOLD-01"
                 value="<?= htmlspecialchars(cf($completeEntry, 'device_name')) ?>" readonly required tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_date_code') ?></label>
          <input type="text" name="date_code" id="date_code" class="form-control camstar-locked" placeholder="Contoh: 2881MIA"
                 value="<?= htmlspecialchars(cf($completeEntry, 'date_code')) ?>" readonly required tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_machine_no') ?></label>
          <input type="text" name="machine_no" id="machine_no" class="form-control camstar-locked" placeholder="MOLD-01"
                 value="<?= htmlspecialchars(cf($completeEntry, 'machine_no')) ?>" readonly required tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_magazine_no') ?></label>
          <input type="text" name="magazine_no" id="magazine_no" class="form-control camstar-locked" placeholder="MAG-001"
                 value="<?= htmlspecialchars(cf($completeEntry, 'magazine_no')) ?>" readonly tabindex="-1">
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_time_in') ?></label>
          <div class="d-flex gap-2">
          <input type="time" step="1" name="time_in" id="time_in" class="form-control camstar-locked"
                 value="<?= $completeEntry ? substr($completeEntry['time_in'], 0, 8) : '' ?>" readonly required tabindex="-1">
          </div>
        </div>
        <div class="col-md-3">
          <label><?= t('idx_label_stage') ?></label>
          <input type="text" name="stage" id="stage" class="form-control camstar-locked" placeholder="Contoh: PACKING"
                 value="<?= htmlspecialchars(cf($completeEntry, 'stage')) ?>" readonly tabindex="-1">
        </div>
        <!-- CHECK ( OK ) pada baris MAGAZINE NO di form produksi, diisi operator -->
        <div class="col-md-3">
          <label>11. Magazine Check</label>
          <input type="radio" name="magazine_check" id="mag_check_ok" value="OK" class="d-none" <?= cf($completeEntry,'magazine_check','OK')!=='NG'?'checked':'' ?>>
          <input type="radio" name="magazine_check" id="mag_check_ng" value="NG" class="d-none" <?= cf($completeEntry,'magazine_check','OK')==='NG'?'checked':'' ?>>
          <div class="sample-toggle" id="mag_check_toggle">
            <span class="sample-badge sample-good <?= cf($completeEntry,'magazine_check','OK')!=='NG'?'active':'' ?>" onclick="selectSample(this,'mag_check_ok')">OK</span>
            <span class="sample-badge sample-ng <?= cf($completeEntry,'magazine_check','OK')==='NG'?'active':'' ?>" onclick="selectSample(this,'mag_check_ng')">NG</span>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3">
      <div class="col-lg-5">
        <div class="panel h-100">
          <h5><i class="bi bi-people-fill text-primary"></i> <?= t('idx_panel_shift_info') ?></h5>
          <div class="row g-2">
            <div class="col-6">
              <label><?= t('idx_leader') ?></label>
              <?php
                // Leader yang tersimpan di draft (kalau ada). Kalau namanya tidak ada di daftar group,
                // tetap ditampilkan sebagai opsi tambahan supaya data lama tidak hilang.
                $curLeader   = trim((string)cf($completeEntry, 'leader'));
                $curLeaderId = trim((string)cf($completeEntry, 'leader_id'));
                $curInList   = false;
                foreach ($leaderOptions as $lname => $_lo) {
                    if (strcasecmp($lname, $curLeader) === 0) { $curInList = true; break; }
                }
              ?>
              <select name="leader" id="leader" class="form-select" required>
                <option value="" data-id="">-- Pilih Leader --</option>
                <?php /* Group hanya sebagai judul kelompok di daftar; setelah dipilih, yang tampil & tersimpan hanya nama leader */ ?>
                <?php foreach ($leaderOptions as $lname => $lo): ?>
                  <optgroup label="<?= htmlspecialchars($lo['group']) ?>">
                    <option value="<?= htmlspecialchars($lname) ?>" data-id="<?= htmlspecialchars($lo['id']) ?>"
                      <?= strcasecmp($lname, $curLeader) === 0 ? 'selected' : '' ?>>
                      <?= htmlspecialchars($lname) ?>
                    </option>
                  </optgroup>
                <?php endforeach; ?>
                <?php if ($curLeader !== '' && !$curInList): ?>
                  <option value="<?= htmlspecialchars($curLeader) ?>" data-id="<?= htmlspecialchars($curLeaderId) ?>" selected>
                    <?= htmlspecialchars($curLeader) ?>
                  </option>
                <?php endif; ?>
              </select>
              <label><?= t('id_label') ?></label>
              <input type="text" name="leader_id" id="leader_id" class="form-control camstar-locked" placeholder="ID Leader (otomatis)"
                     value="<?= htmlspecialchars($curLeaderId) ?>" readonly tabindex="-1">
            </div>
            <div class="col-6">
              <label><?= t('idx_operator') ?></label>
              <input type="text" name="operator" id="operator" class="form-control" value="<?= $completeEntry? htmlspecialchars($completeEntry['operator']): htmlspecialchars($_SESSION['operator_name'] ?? $_SESSION['username']) ?>">
              <label><?= t('id_label') ?></label>
              <input type="text" name="operator_id" id="operator_id" class="form-control" placeholder="ID OPR" value="<?= $completeEntry? htmlspecialchars(cf($completeEntry, 'operator_id')): htmlspecialchars($_SESSION['operator_id'] ?? '') ?>">
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-3">
        <div class="panel h-100">
          <h5><i class="bi bi-clock-fill text-primary"></i> <?= t('idx_panel_time_process') ?></h5>
          <div class="col-md-15">
          <label> <?= t('idx_time_out_label') ?></label>
          <div class="time_out">
            <input type="time" name="time_out" id="time_out" class="form-control fw-bold text-center" <?= $completeEntry ? 'required' : '' ?>>
          </div>
        </div>
          <div class="row g-2">
            <div class="col-12">
              <label><?= t('idx_duration') ?></label>
              <input type="text" id="duration_display" name="duration_display" class="form-control fw-bold text-center" readonly placeholder="00:00:00">
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="panel h-100">
          <h5><i class="bi bi-x-octagon-fill text-danger"></i> <?= t('idx_panel_reject_title') ?></h5>
          <label><?= t('idx_reject_qty') ?></label>
          <input type="number" name="reject_qty" id="reject_qty" class="form-control mb-2"
                 value="<?= $completeEntry ? (int)$completeEntry['reject_qty'] : 0 ?>" min="0">
          <label><?= t('idx_reject_code') ?></label>
          <?php
            // Nilai yang tersimpan (mode "Selesaikan Draft"). Form baru: default 0 (tidak ada reject).
            $curRejCode = trim((string)cf($completeEntry, 'reject_code'));
            $curRejQty  = $completeEntry ? (int)$completeEntry['reject_qty'] : 0;
            if ($curRejCode === '' && $curRejQty === 0) $curRejCode = '0';
            $rejInList = array_key_exists($curRejCode, $rejectCodes);
          ?>
          <select name="reject_code" id="reject_code" class="form-select" required>
            <option value="">-- Pilih Reject Code --</option>
            <?php foreach ($rejectCodes as $rc => $rlabel): ?>
              <option value="<?= $rc ?>" <?= ((string)$rc === $curRejCode) ? 'selected' : '' ?>>
                <?= $rc . '. ' . htmlspecialchars($rlabel) ?>
              </option>
            <?php endforeach; ?>
            <?php if ($curRejCode !== '' && !$rejInList): ?>
              <option value="<?= htmlspecialchars($curRejCode) ?>" selected><?= htmlspecialchars($curRejCode) ?></option>
            <?php endif; ?>
          </select>
        </div>
      </div>
    </div>

    <div class="row g-3 mt-0">
      <div class="col-lg-8">
        <div class="panel h-100">
          <h5><i class="bi bi-search text-primary"></i> <?= t('idx_panel_sample_title') ?> <small class="text-muted fw-normal"><?= t('idx_panel_sample_by') ?></small></h5>
          <p class="panel-sub"><?= t('idx_panel_sample_sub') ?></p>
          <div class="row g-2 mb-3">
            <div class="col-md-4">
              <label><?= t('idx_sample_qty') ?></label>
              <input type="number" name="sample_quantity" class="form-control" placeholder="Contoh: 2" min="0"
                     value="<?= $completeEntry ? (int)$completeEntry['sample_quantity'] : 2 ?>">
            </div>
          </div>
          <style>
            .sample-toggle { display:inline-flex; gap:6px; }
            .sample-badge { padding:4px 12px; border-radius:14px; font-size:12px; font-weight:600; cursor:pointer; border:1px solid #dee2e6; color:#6c757d; background:#f8f9fa; user-select:none; }
            .sample-badge.sample-good.active { background:#0d6efd; border-color:#0d6efd; color:#fff; }
            .sample-badge.sample-ng.active { background:#dc3545; border-color:#dc3545; color:#fff; }
          </style>
          <table class="table table-sample mb-0">
            <thead>
              <tr><th><?= t('idx_th_criteria') ?></th><th class="text-center"><?= t('idx_th_reject') ?></th><th class="text-center"><?= t('idx_th_sample1') ?></th><th class="text-center"><?= t('idx_th_sample2') ?></th><th class="text-center"><?= t('action') ?></th></tr>
            </thead>
            <tbody>
              <tr>
                <td><?= t('idx_row_mark_appearance') ?></td>
                <td class="text-center">
                  <select name="reject_mark_appearance" id="reject_mark_appearance" class="form-select"
                    onchange="updateAction(this,'action_mark_appearance','s1_mark','s2_mark')">
                    <option value=""><?= t('idx_opt_choose') ?></option>
                    <option value="no_mark"><?= t('idx_opt_no_mark') ?></option>
                    <option value="mark_position"><?= t('idx_opt_mark_position') ?></option>
                    <option value="illegible_mark"><?= t('idx_opt_illegible_mark') ?></option>
                    <option value="double_mark"><?= t('idx_opt_double_mark') ?></option>
                    <option value="good"><?= t('idx_opt_good') ?></option>
                  </select>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample1_mark_appearance" id="s1_mark_good" value="Good" class="d-none" <?= cf($completeEntry,'sample1_mark_appearance','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample1_mark_appearance" id="s1_mark_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample1_mark_appearance','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s1_mark_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample1_mark_appearance','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s1_mark_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample1_mark_appearance','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s1_mark_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample2_mark_appearance" id="s2_mark_good" value="Good" class="d-none" <?= cf($completeEntry,'sample2_mark_appearance','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample2_mark_appearance" id="s2_mark_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample2_mark_appearance','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s2_mark_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample2_mark_appearance','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s2_mark_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample2_mark_appearance','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s2_mark_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="hidden" name="action_mark_appearance" id="action_mark_appearance_value">
                  <span id="action_mark_appearance" class="badge bg-light text-muted border">-</span>
                </td>
              </tr>
              <tr>
                <td><?= t('idx_row_marking_content') ?></td>
                <td class="text-center">
                  <select name="reject_marking_content" id="reject_marking_content" class="form-select"
                    onchange="updateAction(this,'action_marking_content','s1_molding','s2_molding')">
                    <option value=""><?= t('idx_opt_choose') ?></option>
                    <option value="device_name"><?= t('idx_opt_device_name') ?></option>
                    <option value="mark_code"><?= t('idx_opt_mark_code') ?></option>
                    <option value="date_code"><?= t('idx_opt_date_code') ?></option>
                    <option value="good"><?= t('idx_opt_good') ?></option>
                  </select>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample1_molding_content" id="s1_molding_good" value="Good" class="d-none" <?= cf($completeEntry,'sample1_molding_content','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample1_molding_content" id="s1_molding_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample1_molding_content','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s1_molding_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample1_molding_content','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s1_molding_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample1_molding_content','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s1_molding_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample2_molding_content" id="s2_molding_good" value="Good" class="d-none" <?= cf($completeEntry,'sample2_molding_content','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample2_molding_content" id="s2_molding_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample2_molding_content','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s2_molding_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample2_molding_content','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s2_molding_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample2_molding_content','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s2_molding_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="hidden" name="action_marking_content" id="action_marking_content_value">
                  <span id="action_marking_content" class="badge bg-light text-muted border">-</span>
                </td>
              </tr>
              <tr>
                <td><?= t('idx_row_leadframe_check') ?></td>
                <td class="text-center">
                  <select name="reject_lead_frame" id="reject_lead_frame" class="form-select"
                    onchange="updateAction(this,'action_lead_frame','s1_leadframe','s2_leadframe')">
                    <option value=""><?= t('idx_opt_choose') ?></option>
                    <option value="leadframe_deformed"><?= t('idx_opt_leadframe_deformed') ?></option>
                    <option value="good"><?= t('idx_opt_good') ?></option>
                  </select>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample1_lead_frame" id="s1_leadframe_good" value="Good" class="d-none" <?= cf($completeEntry,'sample1_lead_frame','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample1_lead_frame" id="s1_leadframe_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample1_lead_frame','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s1_leadframe_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample1_lead_frame','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s1_leadframe_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample1_lead_frame','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s1_leadframe_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="radio" name="sample2_lead_frame" id="s2_leadframe_good" value="Good" class="d-none" <?= cf($completeEntry,'sample2_lead_frame','Good')!=='NG'?'checked':'' ?>>
                  <input type="radio" name="sample2_lead_frame" id="s2_leadframe_ng" value="NG" class="d-none" <?= cf($completeEntry,'sample2_lead_frame','Good')==='NG'?'checked':'' ?>>
                  <div class="sample-toggle" id="s2_leadframe_toggle">
                    <span class="sample-badge sample-good <?= cf($completeEntry,'sample2_lead_frame','Good')!=='NG'?'active':'' ?>" onclick="selectSample(this,'s2_leadframe_good')"><?= t('idx_opt_good') ?></span>
                    <span class="sample-badge sample-ng <?= cf($completeEntry,'sample2_lead_frame','Good')==='NG'?'active':'' ?>" onclick="selectSample(this,'s2_leadframe_ng')">NG</span>
                  </div>
                </td>
                <td class="text-center">
                  <input type="hidden" name="action_lead_frame" id="action_lead_frame_value">
                  <span id="action_lead_frame" class="badge bg-light text-muted border">-</span>
                </td>
              </tr>
            </tbody>
          </table>
          <script>
            function selectSample(el, radioId) {
              const wrapper = el.parentElement;
              wrapper.querySelectorAll('.sample-badge').forEach(b => b.classList.remove('active'));
              el.classList.add('active');
              document.getElementById(radioId).checked = true;
              // Hanya untuk baris tabel sampel (Magazine Check dilewati)
              const row = el.closest('tr');
              const sel = row && row.querySelector('select');
              if (sel) {
                const ng = !!row.querySelector('input[value="NG"]:checked');
                sel.required = ng;
                el.closest('form').addEventListener('reset', () => sel.required = false, { once: true });
                if ((ng && sel.value === 'good') || (!ng && sel.value !== 'good')) sel.value = ng ? '' : 'good';
                const span = row.querySelector('span[id^="action_"]');
                const text = ng ? LANG_JS.idx_action_repair : LANG_JS.idx_action_no_repair;
                span.textContent = text;
                span.className = 'badge ' + (ng ? 'bg-danger' : 'bg-success');
                document.getElementById(span.id + '_value').value = text;
                }
                if (typeof refreshApprovalPanels === 'function') refreshApprovalPanels();
                }
            // Set radio Good/NG untuk satu sample (mis. prefix 's1_mark' -> id 's1_mark_good' / 's1_mark_ng')
            // dan ikut mewarnai badge Good/NG di sebelahnya.
            function setSampleResult(prefix, result) {
              const goodRadio = document.getElementById(prefix + '_good');
              const ngRadio   = document.getElementById(prefix + '_ng');
              const wrapper   = document.getElementById(prefix + '_toggle');

              if (!goodRadio || !ngRadio || !wrapper) {
                console.warn('setSampleResult: elemen tidak ditemukan untuk prefix', prefix);
                return;
              }

              if (result === 'good') {
                goodRadio.checked = true;
              } else {
                ngRadio.checked = true;
              }

              wrapper.querySelectorAll('.sample-badge').forEach(b => b.classList.remove('active'));
              const target = result === 'good'
                ? wrapper.querySelector('.sample-good')
                : wrapper.querySelector('.sample-ng');
              if (target) target.classList.add('active');
            }

            // Mapping: hasil pilihan Reject -> Action, dan ikut set Sample 1 & Sample 2
            // "good" = tidak ada reject -> Tidak Ada Repair, Sample 1 & 2 otomatis Good
            // selain itu (ada jenis reject) -> Repair, Sample 1 & 2 otomatis NG
            function updateAction(selectEl, actionSpanId, sample1Prefix, sample2Prefix) {
              const val = selectEl.value;
              let mapped;

              if (val === '') {
                mapped = { text: '-', class: 'bg-light text-muted border' };
              } else if (val === 'good') {
                mapped = { text: LANG_JS.idx_action_no_repair, class: 'bg-success' };
                setSampleResult(sample1Prefix, 'good');
                setSampleResult(sample2Prefix, 'good');
              } else {
                mapped = { text: LANG_JS.idx_action_repair, class: 'bg-danger' };
                setSampleResult(sample1Prefix, 'ng');
                setSampleResult(sample2Prefix, 'ng');
              }

              const span = document.getElementById(actionSpanId);
              span.textContent = mapped.text;
              span.className = 'badge ' + mapped.class;

              const hidden = document.getElementById(actionSpanId + '_value');
              if (hidden) hidden.value = mapped.text;

              if (typeof refreshApprovalPanels === 'function') refreshApprovalPanels();
            }
          </script>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="panel h-100 d-flex flex-column">
          <h5 class="mb-1"><i class="bi bi-arrow-repeat text-primary"></i> <?= t('idx_panel_2ndcheck_title') ?></h5>
          <p class="text-muted small mb-3"><?= t('idx_panel_2ndcheck_sub') ?></p>
          <div class="flex-grow-1 d-flex flex-column align-items-center justify-content-center text-center" id="panel_second_check">
            <span class="badge bg-light text-muted border fs-6 px-3 py-2" id="badge_second_check">
              <i class="bi bi-dash-circle"></i> <?= t('idx_badge_no_data') ?>
            </span>
            <div class="text-muted small mt-2" id="info_second_check"></div>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3 mt-0">
      <div class="col-lg-4">
        <div class="panel h-100 d-flex flex-column">
          <h5 class="mb-1"><i class="bi bi-person-badge-fill text-primary"></i> <?= t('idx_panel_pc_title') ?></h5>
          <p class="text-muted small mb-3"><?= t('idx_panel_pc_sub') ?></p>
          <div class="flex-grow-1 d-flex flex-column align-items-center justify-content-center text-center" id="panel_pc">
            <span class="badge bg-light text-muted border fs-6 px-3 py-2" id="badge_pc">
              <i class="bi bi-dash-circle"></i> <?= t('idx_badge_no_data') ?>
            </span>
            <div class="text-muted small mt-2" id="info_pc"></div>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="panel h-100 d-flex flex-column">
          <h5 class="mb-1"><i class="bi bi-person-badge-fill text-primary"></i> <?= t('idx_panel_leader_title') ?></h5>
          <p class="text-muted small mb-3"><?= t('idx_panel_pc_sub') ?></p>
          <div class="flex-grow-1 d-flex flex-column align-items-center justify-content-center text-center" id="panel_leader">
            <span class="badge bg-light text-muted border fs-6 px-3 py-2" id="badge_leader">
              <i class="bi bi-dash-circle"></i> <?= t('idx_badge_no_data') ?>
            </span>
            <div class="text-muted small mt-2" id="info_leader"></div>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="panel h-100">
          <h5><i class="bi bi-lightning-fill text-primary"></i> <?= t('idx_panel_action_title') ?></h5>
          <div class="alert alert-warning d-none py-2 px-3 small mb-2" id="approvalWarning"></div>
          <button type="submit" class="btn btn-navy w-100 mb-2" <?= (!$completeEntry && $blockNewEntry) ? 'disabled' : '' ?>>
            <i class="bi bi-save-fill me-1"></i> <?= $completeEntry ? t('idx_btn_complete_entry') : t('idx_btn_save_draft') ?>
          </button>
          <button type="reset" class="btn btn-outline-secondary w-100"><i class="bi bi-arrow-clockwise me-1"></i> <?= t('idx_btn_reset_form') ?></button>
          <?php if ($completeEntry): ?>
          <a href="draft.php" class="btn btn-outline-secondary w-100 mt-2"><i class="bi bi-x-circle me-1"></i> <?= t('cancel') ?></a>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <script>
      function toggleStampGood(el, checkboxId) {
        const cb = document.getElementById(checkboxId);
        cb.checked = !cb.checked;
        el.classList.toggle('active', cb.checked);
      }
    </script>
    </form>

    <!-- LOG TABLE -->
    <div class="panel mt-3">
      <h5><i class="bi bi-journal-text text-primary"></i> <?= t('idx_panel_log_title') ?></h5>
      <p class="panel-sub"><?= t('idx_panel_log_sub') ?></p>
      <div class="table-responsive">
        <table class="table log-table table-hover align-middle">
          <thead>
            <tr>
              <th><?= t('idx_th_no') ?></th><th><?= t('date') ?></th><th><?= t('stage') ?></th><th><?= t('idx_th_machine_no') ?></th><th><?= t('idx_th_qty_wip') ?></th><th><?= t('idx_th_magazine_no') ?></th>
              <th><?= t('idx_th_device_name') ?></th><th><?= t('idx_th_date_code') ?></th><th><?= t('idx_th_package') ?></th><th><?= t('lot_id') ?></th>
              <th><?= t('idx_th_time_in') ?></th><th><?= t('idx_th_time_out') ?></th>
              <th><?= t('idx_th_time_process') ?></th><th><?= t('idx_th_operator') ?></th><th><?= t('idx_panel_reject_title') ?></th><th><?= t('status') ?></th><th><?= t('idx_th_pc_approval') ?></th><th><?= t('action') ?></th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($logs)): ?>
              <tr><td colspan="18" class="text-center text-muted py-4"><?= t('idx_no_data_today') ?></td></tr>
            <?php else: $no = $offset + 1; foreach ($logs as $row): $pcAppr = pcApprovalStatus($pdo, $row); ?>
              <tr>
                <td><?= $no++ ?></td>
                <td><?= date('d/m/Y', strtotime($row['tanggal'])) ?></td>
                <td><?= htmlspecialchars($row['stage'] ?? '') ?></td>
                <td><?= htmlspecialchars($row['machine_no']) ?></td>
                <td><?= number_format($row['quantity_wip']) ?></td>
                <td><?= htmlspecialchars($row['magazine_no']) ?></td>
                <td><?= htmlspecialchars($row['device_name']) ?></td>
                <td><?= htmlspecialchars($row['date_code']) ?></td>
                <td><?= htmlspecialchars($row['package']) ?></td>
                <td><?= htmlspecialchars($row['lot_id']) ?></td>
                <td><?= substr($row['time_in'],0,5) ?></td>
                <td><?= substr($row['time_out'],0,5) ?></td>
                <td><?= $row['duration'] ?></td>
                <td><?= htmlspecialchars($row['operator']) ?></td>
                <td><span class="badge <?= $row['reject_qty']>0 ? 'bg-danger':'bg-secondary' ?>"><?= $row['reject_qty'] ?></span></td>
                <td>
                  <?php if (($row['status'] ?? 'complete') === 'draft'): ?>
                    <span class="badge bg-warning text-dark"><?= t('idx_status_draft') ?></span>
                  <?php else: ?>
                    <span class="badge bg-success"><?= t('idx_status_complete') ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($pcAppr === null): ?>
                    <span class="badge bg-light text-muted border">-</span>
                  <?php elseif ($pcAppr === false): ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split"></i> <?= t('idx_pc_waiting_approval') ?></span>
                  <?php elseif ($pcAppr['stamp_status'] === 'NG'): ?>
                    <span class="badge bg-danger" title="<?= htmlspecialchars($pcAppr['note'] ?? '') ?>"><i class="bi bi-x-circle"></i> <?= t('idx_pc_ng') ?></span>
                  <?php else: ?>
                    <span class="badge bg-success"><i class="bi bi-check-circle"></i> <?= t('idx_pc_approved') ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <a href="edit_entry.php?id=<?= $row['id'] ?>" class="btn btn-sm btn-primary"><i class="bi bi-pencil-fill"></i></a>
                  <a href="delete_entry.php?id=<?= $row['id'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('<?= htmlspecialchars(t('idx_confirm_delete_entry')) ?>')"><i class="bi bi-trash-fill"></i></a>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

      <?php if ($totalPages > 1): ?>
      <nav>
        <ul class="pagination pagination-sm justify-content-end mb-0">
          <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="?page=<?= $page-1 ?>">&laquo;</a></li>
          <?php for ($p=1; $p<=$totalPages; $p++): ?>
            <li class="page-item <?= $p==$page?'active':'' ?>"><a class="page-link" href="?page=<?= $p ?>"><?= $p ?></a></li>
          <?php endfor; ?>
          <li class="page-item <?= $page>=$totalPages?'disabled':'' ?>"><a class="page-link" href="?page=<?= $page+1 ?>">&raquo;</a></li>
        </ul>
      </nav>
      <?php endif; ?>
      <div class="text-muted small mt-2"><?= t('idx_showing') ?> <?= $offset+1 ?> <?= t('idx_showing_to') ?> <?= min($offset+$perPage, $totalRows) ?> <?= t('idx_showing_of') ?> <?= $totalRows ?> <?= t('idx_showing_entries') ?></div>
    </div>

  </div>
</div>

<?php if ($blockNewEntry): ?>
<script>
// ---------- Alarm suara berulang: "Time out, Time out, Time out" ----------
// Berhenti otomatis saat operator berpindah/menutup halaman ini.
// Bisa dibisukan manual lewat tombol "Bisukan Alarm" (berlaku untuk draft ini saja, per tab/browser).
(function () {
  const draftId = <?= (int)$pendingDraft['id'] ?>;
  const muteKey = 'alarm_muted_draft_' + draftId;

  if (sessionStorage.getItem(muteKey) === '1') {
    return;
  }

  function speakAlarm() {
    if (sessionStorage.getItem(muteKey) === '1') return;
    if (!('speechSynthesis' in window)) return;
    window.speechSynthesis.cancel(); // hindari antrian menumpuk
    const utter = new SpeechSynthesisUtterance('Time out, Time out, Time out');
    utter.lang = 'en-US';
    utter.rate = 1;
    utter.pitch = 1;
    window.speechSynthesis.speak(utter);
  }

  // Bunyi pertama kali saat halaman dibuka, lalu ulang tiap 8 detik
  speakAlarm();
  const alarmInterval = setInterval(speakAlarm, 8000);

  window.muteAlarm = function () {
    sessionStorage.setItem(muteKey, '1');
    clearInterval(alarmInterval);
    if (window.speechSynthesis) window.speechSynthesis.cancel();
    const btn = document.getElementById('btnMuteAlarm');
    if (btn) btn.innerHTML = '<i class="bi bi-volume-mute-fill me-1"></i> ' + LANG_JS.idx_btn_alarm_muted;
  };

  window.addEventListener('beforeunload', function () {
    clearInterval(alarmInterval);
  });
})();
</script>
<?php endif; ?>

<script>
// =========================================================================
// LEADER -> ID otomatis
// Pilih leader (Group A/B/C) -> kolom ID langsung terisi dari atribut data-id.
// =========================================================================
(function () {
  const leaderSel = document.getElementById('leader');
  const leaderIdInput = document.getElementById('leader_id');
  if (!leaderSel || !leaderIdInput) return;

  function fillLeaderId() {
    const opt = leaderSel.options[leaderSel.selectedIndex];
    leaderIdInput.value = opt ? (opt.getAttribute('data-id') || '') : '';
  }

  leaderSel.addEventListener('change', fillLeaderId);

  // Tombol Reset: setelah form di-reset, ID ikut dikosongkan / disesuaikan
  const form = document.getElementById('entryForm');
  if (form) form.addEventListener('reset', function () { setTimeout(fillLeaderId, 0); });

  fillLeaderId(); // saat halaman dimuat (termasuk mode "Selesaikan Draft")
})();
</script>

<script>
// =========================================================================
// REJECT CODE <-> REJECT QTY
// Kode 0 (tidak ada reject): Qty otomatis 0 dan dikunci.
// Kode 1-8: Qty wajib diisi minimal 1.
// =========================================================================
(function () {
  const codeSel  = document.getElementById('reject_code');
  const qtyInput = document.getElementById('reject_qty');
  if (!codeSel || !qtyInput) return;

  function syncReject(userChanged) {
    const v = codeSel.value;
    if (v === '0') {
      qtyInput.value = 0;
      qtyInput.readOnly = true;
      qtyInput.required = false;
      qtyInput.min = 0;
    } else if (v === '') {
      qtyInput.readOnly = false;
      qtyInput.required = false;
      qtyInput.min = 0;
    } else {
      qtyInput.readOnly = false;
      qtyInput.required = true;
      qtyInput.min = 1;
      if (userChanged && (parseInt(qtyInput.value, 10) || 0) < 1) {
        qtyInput.value = '';
        qtyInput.focus();
      }
    }
  }

  codeSel.addEventListener('change', function () { syncReject(true); });

  // Tombol Reset: kembalikan keadaan Qty sesuai pilihan default
  const form = document.getElementById('entryForm');
  if (form) form.addEventListener('reset', function () { setTimeout(function () { syncReject(false); }, 0); });

  syncReject(false); // saat halaman dimuat (termasuk mode "Selesaikan Draft")
})();
</script>

<script>
// =========================================================================
// PANEL APPROVAL (2nd Check, Process Control, Leader) - READ ONLY
// Panel ini TIDAK bisa diklik operator. Isinya diambil live dari server
// (ajax_check_approval.php) berdasarkan data lot yang sedang diinput,
// mengikuti aturan trigger di includes/approval_helper.php:
//   - Lot pertama shift / ganti device / repair => LOT TRIGGER (baru, perlu di-approve PC/Leader nanti)
//   - Lot lanjutan (device sama, tidak repair) => ikut status approval lot trigger sebelumnya
// =========================================================================

function getHasRepair() {
  const ngIds = ['s1_mark_ng','s1_molding_ng','s1_leadframe_ng','s2_mark_ng','s2_molding_ng','s2_leadframe_ng'];
  return ngIds.some(id => {
    const el = document.getElementById(id);
    return el && el.checked;
  });
}

function renderApprovalBadge(badgeId, infoId, label, data, isTrigger, notRequired, allowed) {
  const badge = document.getElementById(badgeId);
  const info = document.getElementById(infoId);
  if (!badge) return;

  function showGood(infoText) {
    badge.className = 'badge bg-success fs-6 px-3 py-2';
    badge.innerHTML = '<i class="bi bi-check-circle"></i> ' + LANG_JS.idx_js_good;
    if (info) info.textContent = infoText || '';
  }
  function showWaiting(infoText) {
    badge.className = 'badge bg-warning text-dark fs-6 px-3 py-2';
    badge.innerHTML = '<i class="bi bi-hourglass-split"></i> ' + LANG_JS.idx_js_waiting_approval;
    if (info) info.textContent = infoText || '';
  }

  // 1) Kalau sudah ada data approval, tampilkan hasilnya DULU
  if (data) {
    if (data.status === 'NG') {
      badge.className = 'badge bg-danger fs-6 px-3 py-2';
      badge.innerHTML = '<i class="bi bi-x-circle"></i> ' + LANG_JS.idx_js_ng;
    } else {
      badge.className = 'badge bg-success fs-6 px-3 py-2';
      badge.innerHTML = '<i class="bi bi-check-circle"></i> ' + LANG_JS.idx_js_good;
    }
    if (info) info.textContent = LANG_JS.idx_js_by + ' ' + (data.by || '-') + (data.at ? (' • ' + data.at) : '');
    return;
  }

  // 2) Repair / After Repair / Ganti Device: approval PC saja, panel ini tidak perlu approval -> Good
  if (notRequired) {
    showGood('Tidak perlu approval');
    return;
  }

  // 3) Lot normal (bukan trigger): Good kalau sudah boleh disimpan, kalau belum ikut menunggu
  if (!isTrigger) {
    if (allowed) showGood('');
    else showWaiting('Menunggu approval lot sebelumnya');
    return;
  }

  // 4) Lot trigger yang perlu approval -> menunggu
  showWaiting(LANG_JS.idx_js_needs_approval_after_save);
}

let approvalCheckAbort = null;

function refreshApprovalPanels() {
  const machineNoEl  = document.getElementById('machine_no');
  const deviceNameEl = document.getElementById('device_name');
  const tanggalEl    = document.getElementById('tanggal');
  const timeInEl     = document.getElementById('time_in');

  const machineNo  = machineNoEl  ? machineNoEl.value.trim()  : '';
  const deviceName = deviceNameEl ? deviceNameEl.value.trim() : '';
  const tanggal     = tanggalEl   ? tanggalEl.value : '';
  const timeIn      = timeInEl    ? timeInEl.value : '';

  const entryIdEl = document.getElementById('entry_id');
  const entryId = entryIdEl ? entryIdEl.value.trim() : '';

  if (!machineNo || !deviceName || !timeIn) return;

  if (approvalCheckAbort) approvalCheckAbort.abort();
  approvalCheckAbort = new AbortController();

  fetch('ajax/check_approval.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      machine_no: machineNo,
      device_name: deviceName,
      tanggal: tanggal || '',
      time_in: timeIn,
      has_repair: getHasRepair() ? '1' : '0',
      entry_id: entryId,
    }),
    signal: approvalCheckAbort.signal,
  })
    .then(r => r.json())
    .then(res => {
      if (!res.ok) return;

      // Repair / After Repair / Ganti Device => hanya PC yang approve; 2nd Check & Leader cukup "Good"
      const PC_ONLY_REASONS = ['repair', 'after_repair', 'device_change'];
      const pcOnly = res.pc_only === true
        || PC_ONLY_REASONS.includes(res.trigger_reason)
        || (res.is_trigger && getHasRepair());

      renderApprovalBadge('badge_pc', 'info_pc', 'Process Control', res.pc, res.is_trigger, false, res.allowed);
      renderApprovalBadge('badge_second_check', 'info_second_check', '2nd Check', res.second_check, res.is_trigger, pcOnly, res.allowed);
      renderApprovalBadge('badge_leader', 'info_leader', 'Leader', res.leader, res.is_trigger, pcOnly, res.allowed);

      const submitBtn = document.querySelector('#entryForm button[type="submit"]');
      const warnBox = document.getElementById('approvalWarning');
      if (!res.allowed) {
        if (submitBtn) submitBtn.disabled = true;
        if (warnBox) {
          warnBox.classList.remove('d-none');
          warnBox.textContent = res.reason || LANG_JS.idx_js_cannot_save_default;
        }
      } else {
        if (submitBtn) submitBtn.disabled = false;
        if (warnBox) warnBox.classList.add('d-none');
      }
    })
    .catch(err => {
      if (err.name !== 'AbortError') console.error('refreshApprovalPanels error:', err);
    });
}

// Field machine_no/device_name/time_in diisi oleh script eksternal (camstar.js /
// camstar_cadangan.js) setelah tarik data. Karena bukan file ini yang mengisinya,
// kita "poll" perubahan nilainya lalu jalankan pengecekan approval sekali per perubahan.
(function () {
  let lastValue = '';
  const poll = setInterval(function () {
    const el = document.getElementById('machine_no');
    if (!el) return;
    if (el.value && el.value !== lastValue) {
      lastValue = el.value;
      refreshApprovalPanels();
    }
  }, 700);

  window.addEventListener('beforeunload', () => clearInterval(poll));

  // Auto-refresh panel approval tiap 15 detik, supaya approval PC/Leader yang
  // masuk belakangan tampil tanpa operator perlu refresh halaman.
  const approvalPoll = setInterval(function () {
    const el = document.getElementById('machine_no');
    if (el && el.value) refreshApprovalPanels();
  }, 15000);
  window.addEventListener('beforeunload', () => clearInterval(approvalPoll));

  document.addEventListener('DOMContentLoaded', function () {
    // Mode "Selesaikan Draft": data sudah terisi sejak awal, langsung cek.
    const el = document.getElementById('machine_no');
    if (el && el.value) {
      lastValue = el.value;
      refreshApprovalPanels();
    }
  });
})();
</script>

<?php if ($completeEntry): ?>
<script>
// =========================================================================
// MODE "SELESAIKAN DRAFT": kembalikan pilihan Reject & badge Action dari draft.
// Sengaja TIDAK memanggil updateAction() supaya Good/NG yang sudah tersimpan
// di draft tidak tertimpa otomatis.
// =========================================================================
document.addEventListener('DOMContentLoaded', function () {
  const saved = {
    reject_mark_appearance: <?= json_encode($completeEntry['reject_mark_appearance'] ?? '') ?>,
    reject_marking_content: <?= json_encode($completeEntry['reject_marking_content'] ?? '') ?>,
    reject_lead_frame:      <?= json_encode($completeEntry['reject_lead_frame'] ?? '') ?>
  };
  const actionIds = {
    reject_mark_appearance: 'action_mark_appearance',
    reject_marking_content: 'action_marking_content',
    reject_lead_frame:      'action_lead_frame'
  };

  Object.keys(saved).forEach(function (selectId) {
    const val = saved[selectId];
    const sel = document.getElementById(selectId);
    if (!sel || !val) return;
    sel.value = val;

    const span   = document.getElementById(actionIds[selectId]);
    const hidden = document.getElementById(actionIds[selectId] + '_value');
    if (!span) return;
    const isGood = (val === 'good');
    span.textContent = isGood ? LANG_JS.idx_action_no_repair : LANG_JS.idx_action_repair;
    span.className   = 'badge ' + (isGood ? 'bg-success' : 'bg-danger');
    if (hidden) hidden.value = span.textContent;
  });

  if (typeof refreshApprovalPanels === 'function') refreshApprovalPanels();
});
</script>
<?php endif; ?>

<?php if (!$completeEntry && !$blockNewEntry): ?>
<script>
// =========================================================================
// SUPPORT BARCODE SCANNER USB (mode keyboard / HID)
// - Fokus otomatis ke Lot ID
// - Enter dari scanner => klik "Ambil Data" (bukan submit form)
// - Scan saat fokus ada di luar input => diarahkan ke Lot ID
// =========================================================================
(function () {
  const lotInput = document.getElementById('lot_id');
  const btnPull  = document.getElementById('btnTarikCamstar');
  const form     = document.getElementById('entryForm');
  if (!lotInput || !btnPull || !form) return;

  let lastTrigger = 0;

  function focusLot(selectAll) {
    lotInput.focus();
    if (selectAll) lotInput.select(); // scan berikutnya menimpa isi lama
  }

  function triggerPull() {
    const now = Date.now();
    if (now - lastTrigger < 800) return; // cegah double-trigger
    lastTrigger = now;

    lotInput.value = lotInput.value.replace(/[\r\n\t]/g, '').trim().toUpperCase();
    if (!lotInput.value) return;

    btnPull.click();
  }

  // Enter di Lot ID (suffix dari scanner) => Ambil Data
  lotInput.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      triggerPull();
    }
  });

  // Enter di input lain tidak boleh men-submit form tanpa sengaja
  form.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target !== lotInput) {
      e.preventDefault();
    }
  });

  // Kalau fokus tidak di input mana pun lalu operator scan,
  // karakter pertama dialihkan ke kolom Lot ID.
  document.addEventListener('keydown', function (e) {
    const tag = (document.activeElement && document.activeElement.tagName) || '';
    if (['INPUT', 'TEXTAREA', 'SELECT', 'BUTTON'].includes(tag)) return;
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    if (e.key.length === 1) {
      lotInput.value = '';
      focusLot(false);
    }
  });

  // ---- Indikator visual status scanner ----
  const indicator = document.getElementById('scannerIndicator');
  function renderIndicator() {
    if (!indicator) return;
    if (document.activeElement === lotInput) {
      indicator.innerHTML = '<span class="badge bg-success"><i class="bi bi-upc-scan me-1"></i> Scanner siap - scan barcode sekarang</span>';
    } else {
      indicator.innerHTML = '<span class="badge bg-secondary"><i class="bi bi-upc-scan me-1"></i> Scanner belum aktif - klik di sini</span>';
    }
  }
  if (indicator) indicator.addEventListener('click', function () { focusLot(true); });
  lotInput.addEventListener('focus', renderIndicator);
  lotInput.addEventListener('blur', function () { setTimeout(renderIndicator, 0); });
  renderIndicator();

  // Fokus saat load, dan diulang sebentar karena script lain (dashboard_ui.js) bisa merebut fokus
  window.addEventListener('load', function () {
    focusLot(true);
    setTimeout(function () { if (!lotInput.value) focusLot(true); }, 400);
    setTimeout(function () { if (!lotInput.value && document.activeElement === document.body) focusLot(true); }, 1200);
  });
  window.addEventListener('focus', function () { if (!lotInput.value) focusLot(true); });

  // Kalau tarik data gagal (machine_no masih kosong), blok teks Lot ID agar mudah scan ulang
  const statusEl = document.getElementById('camstarStatus');
  if (statusEl) {
    new MutationObserver(function () {
      const m = document.getElementById('machine_no');
      if (m && !m.value) focusLot(true);
    }).observe(statusEl, { childList: true, subtree: true, characterData: true });
  }
})();
</script>
<?php endif; ?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/script.js?v=1.0.2"></script>
<script src="assets/js/camstar.js?v=2"></script>
<script src="assets/js/camstar_cadangan.js?v=1"></script>
<script src="assets/js/validasi_submit.js?v=2"></script>
<script src="assets/js/dashboard_ui.js?v=1"></script>
<?php if (!$completeEntry) machine_lock_script($pdo); ?>
</body>
</html>