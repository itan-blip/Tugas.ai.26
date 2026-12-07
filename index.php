<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/scheduler.php';
require_once __DIR__ . '/includes/layout.php';

requireLogin();
$pdo = getDB();
$today = date('Y-m-d');

// Handle quick auto-generate workplan dari dashboard
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['auto_generate'])) {
    $targetDate = $_POST['tanggal'] ?? $today;
    $res = generateWorkplanOtomatis($pdo, $targetDate);
    $countOk = count($res['scheduled']);
    $countMat = count($res['skipped_material']);
    $countCap = count($res['skipped_capacity']);
    $msg = "{$countOk} jadwal berhasil disusun ke Workplan {$targetDate}.";
    if ($countMat > 0) {
        $msg .= " {$countMat} unit tertahan karena material belum siap.";
    }
    if ($countCap > 0) {
        $msg .= " {$countCap} unit melewati batas kapasitas hari ini.";
    }
    setFlash($countOk > 0 ? 'success' : 'warning', $msg);
    redirect('workplan.php?tanggal=' . urlencode($targetDate));
}

// KPI Metrics
$stToday = $pdo->prepare("SELECT COUNT(*) FROM jadwal_customer WHERE tanggal_kedatangan = ? AND status_booking != 'Dibatalkan'");
$stToday->execute([$today]);
$totalJadwalHariIni = (int)$stToday->fetchColumn();

$totalMenunggu = (int)$pdo->query("SELECT COUNT(*) FROM jadwal_customer WHERE status_booking = 'Menunggu Jadwal'")->fetchColumn();

$stWp = $pdo->prepare("SELECT COUNT(*) FROM workplan WHERE tanggal_kerja = ? AND status_tugas IN ('Terencana', 'Berjalan')");
$stWp->execute([$today]);
$workplanAktif = (int)$stWp->fetchColumn();

$kapasitas = getKapasitasHarian($pdo, $today);
$totalCapTek = 0;
$totalUsedTek = 0;
foreach ($kapasitas['teknisi'] as $t) {
    if ($t['status'] === 'Aktif') {
        $totalCapTek += (int)$t['kapasitas_harian_menit'];
        $totalUsedTek += (int)$t['terpakai_menit'];
    }
}
$utilisasiTekPersen = $totalCapTek > 0 ? (int)round(($totalUsedTek / $totalCapTek) * 100) : 0;

$reminders = getRemindersAndAlerts($pdo);
$jumlahKendala = count($reminders['tertahan_material']) + count($reminders['tenggat_kritis']);

// Antrean Prioritas Tertinggi yang belum terjadwal
$antreanPrioritas = $pdo->query("
    SELECT jc.*, c.nama AS nama_customer, c.unit_kendaraan, c.kode_unit, jp.nama_layanan, jp.estimasi_menit
    FROM jadwal_customer jc
    JOIN customers c ON c.id = jc.customer_id
    JOIN jenis_pengerjaan jp ON jp.id = jc.jenis_pengerjaan_id
    WHERE jc.status_booking IN ('Menunggu Jadwal')
    ORDER BY jc.skor_prioritas DESC, jc.tanggal_kedatangan ASC, jc.jam_kedatangan ASC
    LIMIT 6
")->fetchAll();

// Workplan Hari Ini
$stWpList = $pdo->prepare("
    SELECT w.*, jc.kode_booking, jc.prioritas, jc.tenggat_selesai,
           c.nama AS nama_customer, c.unit_kendaraan, c.kode_unit,
           jp.nama_layanan, t.nama AS nama_teknisi, a.nama_area
    FROM workplan w
    JOIN jadwal_customer jc ON jc.id = w.jadwal_id
    JOIN customers c ON c.id = jc.customer_id
    JOIN jenis_pengerjaan jp ON jp.id = jc.jenis_pengerjaan_id
    JOIN teknisi t ON t.id = w.teknisi_id
    JOIN area_kerja a ON a.id = w.area_kerja_id
    WHERE w.tanggal_kerja = ?
    ORDER BY w.jam_mulai ASC, w.urutan_antrean ASC
");
$stWpList->execute([$today]);
$workplanHariIni = $stWpList->fetchAll();

$topbarActions = '
  <a href="jadwal_customer.php?action=new" class="btn btn-outline">+ Tambah Jadwal Customer</a>
  <form method="POST" style="display:inline;">
    <input type="hidden" name="tanggal" value="' . e($today) . '">
    <button type="submit" name="auto_generate" value="1" class="btn btn-primary">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
      Susun Workplan Otomatis
    </button>
  </form>
';

renderLayoutStart(
    'Dashboard Operasional Workshop',
    'Ringkasan jadwal kedatangan customer, reminder tenggat, dan sinkronisasi workplan harian — ' . formatTanggalIndo($today),
    'dashboard',
    $topbarActions
);
?>

<div class="grid grid-4 mb-4">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Kedatangan Hari Ini</div>
      <div class="kpi-value"><?= $totalJadwalHariIni ?></div>
      <div class="kpi-hint"><?= $totalMenunggu ?> total antrean menunggu jadwal</div>
    </div>
    <div class="kpi-icon kpi-blue">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
    </div>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Workplan Aktif Hari Ini</div>
      <div class="kpi-value"><?= $workplanAktif ?></div>
      <div class="kpi-hint">Total <?= count($workplanHariIni) ?> tugas terjadwal hari ini</div>
    </div>
    <div class="kpi-icon kpi-green">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
    </div>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Utilisasi Teknisi Aktif</div>
      <div class="kpi-value"><?= $utilisasiTekPersen ?>%</div>
      <div class="kpi-hint"><?= $totalUsedTek ?> / <?= $totalCapTek ?> menit teralokasi</div>
    </div>
    <div class="kpi-icon kpi-amber">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
    </div>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Perhatian &amp; Tenggat</div>
      <div class="kpi-value"><?= $jumlahKendala ?></div>
      <div class="kpi-hint"><?= count($reminders['tertahan_material']) ?> kendala part &bull; <?= count($reminders['tenggat_kritis']) ?> SLA kritis</div>
    </div>
    <div class="kpi-icon kpi-red">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    </div>
  </div>
</div>

<div class="grid grid-2-1 mb-4">
  <!-- Workplan Hari Ini -->
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Workplan Workshop Hari Ini (<?= formatTanggalIndo($today) ?>)</h2>
      <a href="workplan.php" class="btn btn-outline btn-sm">Buka Papan Workplan</a>
    </div>
    <div class="table-responsive">
      <table>
        <thead>
          <tr>
            <th>Jam Kerja</th>
            <th>Unit &amp; Customer</th>
            <th>Pengerjaan</th>
            <th>Teknisi &amp; Bay</th>
            <th>Progres</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($workplanHariIni)): ?>
            <tr>
              <td colspan="6" class="text-muted" style="text-align:center; padding:28px;">
                Belum ada workplan untuk hari ini. Klik <strong>Susun Workplan Otomatis</strong> untuk menjadwalkan antrean.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($workplanHariIni as $wp): ?>
              <tr>
                <td class="font-mono" style="white-space:nowrap;">
                  <strong><?= e(formatJam($wp['jam_mulai'])) ?> - <?= e(formatJam($wp['jam_selesai'])) ?></strong>
                  <div class="text-xs text-muted"><?= (int)$wp['durasi_menit'] ?> mnt</div>
                </td>
                <td>
                  <strong><?= e($wp['unit_kendaraan']) ?></strong> <span class="text-xs text-muted">(<?= e($wp['kode_unit']) ?>)</span>
                  <div class="text-xs text-muted"><?= e($wp['kode_booking']) ?> &bull; <?= e($wp['nama_customer']) ?></div>
                </td>
                <td><?= e($wp['nama_layanan']) ?></td>
                <td>
                  <strong><?= e($wp['nama_teknisi']) ?></strong>
                  <div class="text-xs text-muted"><?= e($wp['nama_area']) ?></div>
                </td>
                <td style="min-width:110px;">
                  <div class="flex justify-between text-xs mb-1">
                    <span><?= (int)$wp['progres_persen'] ?>%</span>
                  </div>
                  <div class="progress-track">
                    <div class="progress-fill <?= $wp['status_tugas'] === 'Selesai' ? 'fill-green' : ($wp['status_tugas'] === 'Berjalan' ? 'fill-amber' : 'fill-blue') ?>" style="width:<?= (int)$wp['progres_persen'] ?>%"></div>
                  </div>
                </td>
                <td><?= badgeStatusTugas($wp['status_tugas']) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Reminder & Alert Panel -->
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Asisten Reminder &amp; Peringatan</h2>
      <span class="badge badge-warning">Real-Time</span>
    </div>
    <div class="card-body">
      <h3 style="font-size:13px; margin:0 0 8px; color:var(--danger);">Tenggat Waktu Kritis / Terlambat</h3>
      <?php if (empty($reminders['tenggat_kritis'])): ?>
        <p class="text-sm text-muted mb-3">Tidak ada unit yang mendekati tenggat selesai dalam 3 jam ke depan.</p>
      <?php else: ?>
        <?php foreach ($reminders['tenggat_kritis'] as $tk): ?>
          <div class="reminder-item">
            <div>
              <strong><?= e($tk['kode_booking']) ?> — <?= e($tk['unit_kendaraan']) ?></strong>
              <div class="text-xs text-muted"><?= e($tk['nama_layanan']) ?> &bull; SLA: <?= date('d/m H:i', strtotime($tk['tenggat_selesai'])) ?></div>
            </div>
            <span class="badge <?= $tk['terlambat'] ? 'badge-danger' : 'badge-warning' ?>">
              <?= $tk['terlambat'] ? 'Lewat Tenggat' : 'Segera Selesai' ?>
            </span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <hr style="border:none; border-top:1px solid var(--border-color); margin:14px 0;">

      <h3 style="font-size:13px; margin:0 0 8px; color:var(--warning);">Kendala Kesiapan Material / Suku Cadang</h3>
      <?php if (empty($reminders['tertahan_material'])): ?>
        <p class="text-sm text-muted mb-3">Semua material pesanan aktif dalam kondisi siap.</p>
      <?php else: ?>
        <?php foreach ($reminders['tertahan_material'] as $tm): ?>
          <div class="reminder-item">
            <div>
              <strong><?= e($tm['kode_booking']) ?> — <?= e($tm['unit_kendaraan']) ?></strong>
              <div class="text-xs text-muted"><?= e($tm['keluhan_catatan'] ?: $tm['nama_layanan']) ?></div>
            </div>
            <?= badgeMaterial($tm['status_material']) ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <?php if (!empty($reminders['stok_menipis'])): ?>
        <hr style="border:none; border-top:1px solid var(--border-color); margin:14px 0;">
        <h3 style="font-size:13px; margin:0 0 8px;">Stok Part di Bawah Minimum</h3>
        <?php foreach ($reminders['stok_menipis'] as $st): ?>
          <div class="reminder-item">
            <span class="text-sm"><?= e($st['nama_material']) ?></span>
            <span class="badge badge-danger"><?= (int)$st['stok_tersedia'] ?> <?= e($st['satuan']) ?></span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="grid grid-2">
  <!-- Antrean Prioritas Menunggu Workplan -->
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Antrean Customer Prioritas (Belum Dijadwalkan)</h2>
      <a href="jadwal_customer.php" class="btn btn-outline btn-sm">Kelola Jadwal</a>
    </div>
    <div class="table-responsive">
      <table>
        <thead>
          <tr>
            <th>Skor</th>
            <th>Booking &amp; Unit</th>
            <th>Kedatangan</th>
            <th>Prioritas</th>
            <th>Material</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($antreanPrioritas)): ?>
            <tr><td colspan="5" class="text-muted" style="text-align:center; padding:24px;">Semua antrean customer sudah terjadwal ke workplan.</td></tr>
          <?php else: ?>
            <?php foreach ($antreanPrioritas as $ap): ?>
              <tr>
                <td><span class="badge badge-primary font-mono"><?= (int)$ap['skor_prioritas'] ?></span></td>
                <td>
                  <strong><?= e($ap['unit_kendaraan']) ?></strong>
                  <div class="text-xs text-muted"><?= e($ap['kode_booking']) ?> &bull; <?= e($ap['nama_layanan']) ?> (<?= (int)$ap['estimasi_menit'] ?> mnt)</div>
                </td>
                <td class="text-sm"><?= formatTanggalIndo($ap['tanggal_kedatangan']) ?><br><span class="text-xs text-muted"><?= e(formatJam($ap['jam_kedatangan'])) ?> WIB</span></td>
                <td><?= badgePrioritas($ap['prioritas']) ?></td>
                <td><?= badgeMaterial($ap['status_material']) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Kapasitas Teknisi & Bay Hari Ini -->
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Beban Kerja Teknisi &amp; Area Kerja Hari Ini</h2>
      <a href="kapasitas.php" class="btn btn-outline btn-sm">Cek Kapasitas Detail</a>
    </div>
    <div class="card-body">
      <?php foreach ($kapasitas['teknisi'] as $tek): ?>
        <div style="margin-bottom:12px;">
          <div class="flex justify-between items-center text-sm mb-1">
            <div>
              <strong><?= e($tek['nama']) ?></strong>
              <span class="text-xs text-muted">&bull; <?= e($tek['spesialisasi']) ?></span>
              <?php if ($tek['status'] !== 'Aktif'): ?>
                <span class="badge badge-danger"><?= e($tek['status']) ?></span>
              <?php endif; ?>
            </div>
            <span class="text-xs font-mono"><?= (int)$tek['terpakai_menit'] ?> / <?= (int)$tek['kapasitas_harian_menit'] ?> mnt (<?= (int)$tek['utilisasi_persen'] ?>%)</span>
          </div>
          <div class="progress-track">
            <?php $fill = $tek['utilisasi_persen'] >= 85 ? 'fill-red' : ($tek['utilisasi_persen'] >= 55 ? 'fill-amber' : 'fill-blue'); ?>
            <div class="progress-fill <?= $fill ?>" style="width:<?= (int)$tek['utilisasi_persen'] ?>%"></div>
          </div>
        </div>
      <?php endforeach; ?>

      <hr style="border:none; border-top:1px solid var(--border-color); margin:16px 0;">
      <div class="text-xs text-muted" style="font-weight:700; text-transform:uppercase; margin-bottom:10px;">Status Work Bay</div>
      <div class="flex" style="flex-wrap:wrap; gap:8px;">
        <?php foreach ($kapasitas['area'] as $bay): ?>
          <div style="border:1px solid var(--border-color); border-radius:8px; padding:8px 11px; flex:1 1 180px; background:#f8fafc;">
            <div class="flex justify-between items-center">
              <strong style="font-size:12.5px;"><?= e($bay['kode_bay']) ?></strong>
              <span class="badge <?= $bay['status'] === 'Tersedia' ? 'badge-success' : 'badge-danger' ?>"><?= (int)$bay['utilisasi_persen'] ?>%</span>
            </div>
            <div class="text-xs text-muted mt-1"><?= e($bay['nama_area']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php renderLayoutEnd(); ?>
