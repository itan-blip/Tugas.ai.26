<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/scheduler.php';
require_once __DIR__ . '/includes/layout.php';

requireLogin();
$pdo = getDB();

function tanggalValid(?string $t): string
{
    $d = $t ? DateTime::createFromFormat('Y-m-d', $t) : false;
    return ($d && $d->format('Y-m-d') === $t) ? $t : date('Y-m-d');
}

$tanggal = tanggalValid($_GET['tanggal'] ?? $_POST['tanggal'] ?? null);

/* ---------- Aksi POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Susun otomatis
    if (isset($_POST['auto_generate'])) {
        $res = generateWorkplanOtomatis($pdo, $tanggal);
        $ok = count($res['scheduled']);
        $msg = "{$ok} jadwal berhasil disusun ke Workplan " . formatTanggalIndo($tanggal) . '.';
        if ($res['skipped_material']) $msg .= ' ' . count($res['skipped_material']) . ' unit tertahan karena material belum siap.';
        if ($res['skipped_capacity']) $msg .= ' ' . count($res['skipped_capacity']) . ' unit tidak muat di kapasitas teknisi/bay.';
        setFlash($ok > 0 ? 'success' : 'warning', $msg);
        redirect('workplan.php?tanggal=' . urlencode($tanggal));
    }

    // 2. Update progres tugas
    if (isset($_POST['update_task'])) {
        $status = (string)($_POST['status_tugas'] ?? 'Terencana');
        if (in_array($status, ['Terencana', 'Berjalan', 'Tertahan Material', 'Selesai'], true)) {
            updateStatusWorkplan($pdo, (int)$_POST['wp_id'], $status, (int)($_POST['progres_persen'] ?? 0), trim((string)($_POST['catatan_teknisi'] ?? '')));
            setFlash('success', 'Progres workplan diperbarui.');
        }
        redirect('workplan.php?tanggal=' . urlencode($tanggal));
    }

    // 3. Penjadwalan manual
    if (isset($_POST['assign_manual'])) {
        $jadwalId = (int)$_POST['jadwal_id'];
        $teknisiId = (int)$_POST['teknisi_id'];
        $areaId = (int)$_POST['area_kerja_id'];
        $jamMulai = (string)($_POST['jam_mulai'] ?? '08:00');
        if (strlen($jamMulai) === 5) $jamMulai .= ':00';

        $st = $pdo->prepare("
            SELECT jc.*, jp.estimasi_menit FROM jadwal_customer jc
            JOIN jenis_pengerjaan jp ON jp.id = jc.jenis_pengerjaan_id WHERE jc.id = ?");
        $st->execute([$jadwalId]);
        $jc = $st->fetch();

        if (!$jc || !in_array($jc['status_booking'], ['Menunggu Jadwal', 'Ditunda'], true)) {
            setFlash('danger', 'Booking tidak ditemukan atau sudah dijadwalkan.');
            redirect('workplan.php?tanggal=' . urlencode($tanggal));
        }

        if (sinkronkanStatusMaterialBooking($pdo, $jadwalId) === 'Menunggu Part') {
            setFlash('danger', "Booking {$jc['kode_booking']} belum bisa dijadwalkan: material masih menunggu part.");
            redirect('workplan.php?tanggal=' . urlencode($tanggal));
        }

        $durasi = (int)$jc['estimasi_menit'];
        $jamSelesai = menitKeWaktu(waktuKeMenit($jamMulai) + $durasi);
        $cek = cekKonflikJadwal($pdo, $tanggal, $jamMulai, $jamSelesai, $teknisiId, $areaId);

        if (!$cek['ok']) {
            setFlash('danger', 'Tidak dapat dijadwalkan: ' . implode(' ', $cek['errors']));
            redirect('workplan.php?assign_jadwal=' . $jadwalId . '&tanggal=' . urlencode($tanggal));
        }
        buatWorkplan($pdo, $jadwalId, $teknisiId, $areaId, $tanggal, $jamMulai, $jamSelesai, $durasi, 'Dijadwalkan manual.');
        $pesan = "Booking {$jc['kode_booking']} masuk Workplan (" . formatJam($jamMulai) . ' - ' . formatJam($jamSelesai) . ').';
        if ($cek['warnings']) $pesan .= ' Peringatan: ' . implode(' ', $cek['warnings']);
        setFlash($cek['warnings'] ? 'warning' : 'success', $pesan);
        redirect('workplan.php?tanggal=' . urlencode($tanggal));
    }
}

/* ---------- Hapus dari workplan ---------- */
if (isset($_GET['hapus_wp'])) {
    $wpId = (int)$_GET['hapus_wp'];
    $st = $pdo->prepare("SELECT jadwal_id, status_tugas FROM workplan WHERE id = ?");
    $st->execute([$wpId]);
    if ($wp = $st->fetch()) {
        $pdo->prepare("DELETE FROM workplan WHERE id = ?")->execute([$wpId]);
        if ($wp['status_tugas'] !== 'Selesai') {
            $pdo->prepare("UPDATE jadwal_customer SET status_booking = 'Menunggu Jadwal' WHERE id = ?")->execute([$wp['jadwal_id']]);
        }
        setFlash('success', 'Tugas dihapus dari workplan dan booking kembali ke antrean.');
    }
    redirect('workplan.php?tanggal=' . urlencode($tanggal));
}

/* ---------- Data tampilan ---------- */
$st = $pdo->prepare("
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
    ORDER BY w.jam_mulai ASC, w.urutan_antrean ASC");
$st->execute([$tanggal]);
$tugas = $st->fetchAll();

$kap = getKapasitasHarian($pdo, $tanggal);
$tekAktif = array_values(array_filter($kap['teknisi'], fn($t) => $t['status'] === 'Aktif'));

$assign = null;
$saran = null;
if (isset($_GET['assign_jadwal'])) {
    $st = $pdo->prepare("
        SELECT jc.*, c.nama AS nama_customer, c.unit_kendaraan, c.kode_unit,
               jp.nama_layanan, jp.estimasi_menit, jp.spesialisasi_dibutuhkan, jp.tipe_area_dibutuhkan
        FROM jadwal_customer jc
        JOIN customers c ON c.id = jc.customer_id
        JOIN jenis_pengerjaan jp ON jp.id = jc.jenis_pengerjaan_id
        WHERE jc.id = ?");
    $st->execute([(int)$_GET['assign_jadwal']]);
    $assign = $st->fetch() ?: null;
    if ($assign) {
        $jamCari = $assign['tanggal_kedatangan'] === $tanggal ? $assign['jam_kedatangan'] : '00:00:00';
        $saran = cariSlotTersedia($pdo, $tanggal, (int)$assign['estimasi_menit'], $assign['spesialisasi_dibutuhkan'], $assign['tipe_area_dibutuhkan'], $jamCari);
    }
}
$areaList = $pdo->query("SELECT * FROM area_kerja WHERE status = 'Tersedia' ORDER BY kode_bay")->fetchAll();

$topbarActions = '
  <form method="GET" class="inline-form">
    <input type="date" name="tanggal" value="' . e($tanggal) . '" class="form-control" onchange="this.form.submit()">
  </form>
  <form method="POST" style="display:inline;">
    <input type="hidden" name="tanggal" value="' . e($tanggal) . '">
    <button type="submit" name="auto_generate" value="1" class="btn btn-primary">Susun Workplan Otomatis</button>
  </form>';

renderLayoutStart('Papan Workplan Harian', 'Penugasan teknisi dan bay untuk ' . formatTanggalIndo($tanggal) . ', lengkap dengan progres pengerjaan', 'workplan', $topbarActions);

$awalMenit = 8 * 60;
$totalMenit = BAY_MENIT_OPERASIONAL;
?>

<?php if ($assign): ?>
<div class="card mb-4">
  <div class="card-header">
    <h2 class="card-title">Jadwalkan <?= e($assign['kode_booking']) ?> — <?= e($assign['unit_kendaraan']) ?> (<?= e($assign['kode_unit']) ?>)</h2>
    <a href="workplan.php?tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-sm">Tutup</a>
  </div>
  <div class="card-body">
    <p class="text-sm text-muted" style="margin-top:0;">
      <?= e($assign['nama_layanan']) ?> &bull; <?= (int)$assign['estimasi_menit'] ?> menit &bull;
      butuh teknisi <strong><?= e($assign['spesialisasi_dibutuhkan']) ?></strong> di area <strong><?= e($assign['tipe_area_dibutuhkan']) ?></strong>
    </p>
    <?php if ($assign['status_material'] === 'Menunggu Part'): ?>
      <div class="alert alert-danger">Material masih menunggu part, booking ini belum bisa masuk bay.</div>
    <?php endif; ?>
    <?php if ($saran): ?>
      <div class="alert alert-success">Saran slot: <?= e(formatJam($saran['jam_mulai'])) ?> - <?= e(formatJam($saran['jam_selesai'])) ?>, <?= e($saran['teknisi_nama']) ?> di <?= e($saran['area_nama']) ?>.</div>
    <?php else: ?>
      <div class="alert alert-warning">Tidak ada slot otomatis yang cocok pada tanggal ini. Anda masih bisa memilih manual atau pindah tanggal.</div>
    <?php endif; ?>
    <form method="POST">
      <input type="hidden" name="jadwal_id" value="<?= (int)$assign['id'] ?>">
      <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Teknisi</label>
          <select name="teknisi_id" class="form-control" required>
            <?php foreach ($tekAktif as $t): ?>
              <option value="<?= (int)$t['id'] ?>" <?= $saran && $saran['teknisi_id'] === (int)$t['id'] ? 'selected' : '' ?>>
                <?= e($t['nama']) ?> — <?= e($t['spesialisasi']) ?> (sisa <?= (int)$t['sisa_menit'] ?> mnt)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Area Kerja / Bay</label>
          <select name="area_kerja_id" class="form-control" required>
            <?php foreach ($areaList as $a): ?>
              <option value="<?= (int)$a['id'] ?>" <?= $saran && $saran['area_kerja_id'] === (int)$a['id'] ? 'selected' : '' ?>>
                <?= e($a['nama_area']) ?> (<?= e($a['tipe_area']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Jam Mulai</label>
          <input type="time" name="jam_mulai" class="form-control" value="<?= e($saran ? formatJam($saran['jam_mulai']) : formatJam($assign['jam_kedatangan'])) ?>" required>
        </div>
      </div>
      <div class="mt-3"><button type="submit" name="assign_manual" value="1" class="btn btn-primary">Masukkan ke Workplan</button></div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card mb-4">
  <div class="card-header"><h2 class="card-title">Lini Waktu Teknisi (08:00 - 18:00)</h2></div>
  <div class="card-body">
    <div class="timeline-scale">
      <div></div>
      <div><?php for ($h = 8; $h <= 18; $h += 2): ?><span><?= sprintf('%02d:00', $h) ?></span><?php endfor; ?></div>
    </div>
    <?php foreach ($tekAktif as $t): ?>
      <div class="timeline-row">
        <div class="text-sm"><strong><?= e($t['nama']) ?></strong><div class="text-xs text-muted"><?= (int)$t['utilisasi_persen'] ?>% terpakai</div></div>
        <div class="timeline-track">
          <?php foreach ($tugas as $w): if ((int)$w['teknisi_id'] !== (int)$t['id']) continue;
            $left = max(0, (waktuKeMenit($w['jam_mulai']) - $awalMenit) / $totalMenit * 100);
            $width = min(100 - $left, $w['durasi_menit'] / $totalMenit * 100);
            $kelas = $w['status_tugas'] === 'Tertahan Material' ? 'Tertahan' : $w['status_tugas']; ?>
            <div class="timeline-block s-<?= e($kelas) ?>" style="left:<?= round($left, 2) ?>%; width:<?= round($width, 2) ?>%;"
                 title="<?= e($w['kode_booking'] . ' • ' . $w['nama_layanan'] . ' • ' . formatJam($w['jam_mulai']) . '-' . formatJam($w['jam_selesai'])) ?>">
              <?= e($w['kode_booking']) ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <div class="card-header"><h2 class="card-title">Daftar Tugas Workplan (<?= count($tugas) ?>)</h2></div>
  <div class="table-responsive">
    <table>
      <thead>
        <tr><th>Jam</th><th>Unit &amp; Customer</th><th>Pengerjaan</th><th>Teknisi &amp; Bay</th><th>Status</th><th>Perbarui Progres</th><th></th></tr>
      </thead>
      <tbody>
        <?php if (!$tugas): ?>
          <tr><td colspan="7" class="text-muted" style="text-align:center; padding:28px;">Belum ada workplan pada tanggal ini. Gunakan <strong>Susun Workplan Otomatis</strong> atau jadwalkan dari halaman Jadwal Customer.</td></tr>
        <?php endif; ?>
        <?php foreach ($tugas as $w): ?>
          <tr>
            <td class="font-mono" style="white-space:nowrap;"><strong><?= e(formatJam($w['jam_mulai'])) ?> - <?= e(formatJam($w['jam_selesai'])) ?></strong><div class="text-xs text-muted"><?= (int)$w['durasi_menit'] ?> mnt</div></td>
            <td><strong><?= e($w['unit_kendaraan']) ?></strong> <span class="text-xs text-muted">(<?= e($w['kode_unit']) ?>)</span>
              <div class="text-xs text-muted"><?= e($w['kode_booking']) ?> &bull; <?= e($w['nama_customer']) ?></div>
              <div style="margin-top:4px;"><?= badgePrioritas($w['prioritas']) ?></div></td>
            <td><?= e($w['nama_layanan']) ?><div class="text-xs text-muted">SLA: <?= e(date('d/m H:i', strtotime($w['tenggat_selesai']))) ?></div></td>
            <td><strong><?= e($w['nama_teknisi']) ?></strong><div class="text-xs text-muted"><?= e($w['nama_area']) ?></div></td>
            <td><?= badgeStatusTugas($w['status_tugas']) ?>
              <div class="progress-track mt-1" style="min-width:90px;"><div class="progress-fill <?= $w['status_tugas'] === 'Selesai' ? 'fill-green' : 'fill-amber' ?>" style="width:<?= (int)$w['progres_persen'] ?>%"></div></div>
              <div class="text-xs text-muted"><?= (int)$w['progres_persen'] ?>%</div></td>
            <td>
              <form method="POST" class="inline-form">
                <input type="hidden" name="wp_id" value="<?= (int)$w['id'] ?>">
                <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
                <select name="status_tugas" class="form-control">
                  <?php foreach (['Terencana', 'Berjalan', 'Tertahan Material', 'Selesai'] as $s): ?>
                    <option <?= $w['status_tugas'] === $s ? 'selected' : '' ?>><?= e($s) ?></option>
                  <?php endforeach; ?>
                </select>
                <input type="number" name="progres_persen" min="0" max="100" value="<?= (int)$w['progres_persen'] ?>" class="form-control" style="width:68px;" title="Progres %">
                <input type="text" name="catatan_teknisi" value="<?= e($w['catatan_teknisi'] ?? '') ?>" class="form-control" style="width:180px;" placeholder="Catatan teknisi">
                <button type="submit" name="update_task" value="1" class="btn btn-outline btn-sm">Simpan</button>
              </form>
            </td>
            <td><a href="workplan.php?hapus_wp=<?= (int)$w['id'] ?>&tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-sm" style="color:var(--danger);" data-confirm="Keluarkan <?= e($w['kode_booking']) ?> dari workplan?">Lepas</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php renderLayoutEnd(); ?>
