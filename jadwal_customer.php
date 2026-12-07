<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/scheduler.php';
require_once __DIR__ . '/includes/layout.php';

requireLogin();
$pdo = getDB();

// Hapus jadwal
if (isset($_GET['hapus'])) {
    $id = (int)$_GET['hapus'];
    $stmt = $pdo->prepare("DELETE FROM jadwal_customer WHERE id = ?");
    $stmt->execute([$id]);
    setFlash('success', 'Jadwal customer berhasil dihapus.');
    redirect('jadwal_customer.php');
}

// Tambah jadwal customer baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_jadwal'])) {
    $customerMode = $_POST['customer_mode'] ?? 'baru';
    $customerId = (int)($_POST['customer_id'] ?? 0);

    if ($customerMode === 'baru' || $customerId <= 0) {
        $namaCust = trim((string)($_POST['nama_customer'] ?? ''));
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $unit = trim((string)($_POST['unit_kendaraan'] ?? ''));
        $kodeUnit = trim((string)($_POST['kode_unit'] ?? ''));

        if ($namaCust === '' || $unit === '' || $kodeUnit === '') {
            setFlash('danger', 'Nama customer, tipe unit, dan nomor polisi/seri wajib diisi.');
            redirect('jadwal_customer.php?action=new');
        }

        $insC = $pdo->prepare("INSERT INTO customers (nama, no_hp, email, unit_kendaraan, kode_unit) VALUES (?, ?, ?, ?, ?)");
        $insC->execute([$namaCust, $noHp ?: '-', $email ?: null, $unit, $kodeUnit]);
        $customerId = (int)$pdo->lastInsertId();
    }

    $jenisId = (int)($_POST['jenis_pengerjaan_id'] ?? 0);
    $tglDatang = $_POST['tanggal_kedatangan'] ?? date('Y-m-d');
    $jamDatang = $_POST['jam_kedatangan'] ?? '08:00';
    if (strlen($jamDatang) === 5) $jamDatang .= ':00';

    $tenggatTgl = $_POST['tenggat_tanggal'] ?? $tglDatang;
    $tenggatJam = $_POST['tenggat_jam'] ?? '17:00';
    if (strlen($tenggatJam) === 5) $tenggatJam .= ':00';
    $tenggatSelesai = "{$tenggatTgl} {$tenggatJam}";

    $prioritas = $_POST['prioritas'] ?? 'Normal';
    $keluhan = trim((string)($_POST['keluhan_catatan'] ?? ''));
    $kodeBooking = 'BK-' . date('Y') . '-' . str_pad((string)random_int(100, 999), 3, '0', STR_PAD_LEFT);

    // Pastikan kode booking unik
    $chk = $pdo->prepare("SELECT COUNT(*) FROM jadwal_customer WHERE kode_booking = ?");
    $chk->execute([$kodeBooking]);
    if ((int)$chk->fetchColumn() > 0) {
        $kodeBooking .= '-' . random_int(10, 99);
    }

    $skorAwal = hitungSkorPrioritas($prioritas, 'Siap', $tenggatSelesai);

    $insJ = $pdo->prepare("
        INSERT INTO jadwal_customer (kode_booking, customer_id, jenis_pengerjaan_id, tanggal_kedatangan, jam_kedatangan, tenggat_selesai, prioritas, skor_prioritas, status_material, keluhan_catatan, status_booking)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Siap', ?, 'Menunggu Jadwal')
    ");
    $insJ->execute([$kodeBooking, $customerId, $jenisId, $tglDatang, $jamDatang, $tenggatSelesai, $prioritas, $skorAwal, $keluhan]);
    $jadwalId = (int)$pdo->lastInsertId();

    // Simpan kebutuhan material jika dipilih
    $matIds = $_POST['material_id'] ?? [];
    $matQtys = $_POST['material_qty'] ?? [];
    $insBm = $pdo->prepare("INSERT INTO booking_materials (jadwal_id, material_id, qty_dibutuhkan, status_alokasi) VALUES (?, ?, ?, 'Siap')");
    foreach ($matIds as $idx => $mId) {
        $mId = (int)$mId;
        $qty = max(1, (int)($matQtys[$idx] ?? 1));
        if ($mId > 0) {
            $insBm->execute([$jadwalId, $mId, $qty]);
        }
    }

    $statusMat = sinkronkanStatusMaterialBooking($pdo, $jadwalId);

    // Opsional: langsung jadwalkan ke workplan otomatis jika dicentang
    if (!empty($_POST['auto_assign']) && $statusMat !== 'Menunggu Part') {
        $stJp = $pdo->prepare("SELECT * FROM jenis_pengerjaan WHERE id = ?");
        $stJp->execute([$jenisId]);
        $jp = $stJp->fetch();
        if ($jp) {
            $slot = cariSlotTersedia($pdo, $tglDatang, (int)$jp['estimasi_menit'], $jp['spesialisasi_dibutuhkan'], $jp['tipe_area_dibutuhkan'], $jamDatang);
            if ($slot) {
                $stUrut = $pdo->prepare("SELECT COALESCE(MAX(urutan_antrean), 0) + 1 FROM workplan WHERE tanggal_kerja = ? AND teknisi_id = ?");
                $stUrut->execute([$tglDatang, $slot['teknisi_id']]);
                $urutan = (int)$stUrut->fetchColumn();

                $insWp = $pdo->prepare("
                    INSERT INTO workplan (jadwal_id, teknisi_id, area_kerja_id, tanggal_kerja, jam_mulai, jam_selesai, durasi_menit, urutan_antrean, status_tugas, progres_persen, catatan_teknisi)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Terencana', 0, ?)
                ");
                $insWp->execute([
                    $jadwalId, $slot['teknisi_id'], $slot['area_kerja_id'], $tglDatang,
                    $slot['jam_mulai'], $slot['jam_selesai'], $jp['estimasi_menit'], $urutan,
                    'Penjadwalan otomatis saat input booking.'
                ]);
                $pdo->prepare("UPDATE jadwal_customer SET status_booking = 'Terjadwal' WHERE id = ?")->execute([$jadwalId]);
                setFlash('success', "Booking {$kodeBooking} tersimpan & langsung masuk Workplan ({$slot['teknisi_nama']} di {$slot['area_nama']}, jam " . substr($slot['jam_mulai'], 0, 5) . ").");
                redirect('jadwal_customer.php');
            }
        }
    }

    $extra = $statusMat === 'Menunggu Part' ? ' Status material: Menunggu Part (belum bisa masuk bay aktif).' : '';
    setFlash('success', "Booking {$kodeBooking} berhasil ditambahkan ke antrean prioritas.{$extra}");
    redirect('jadwal_customer.php');
}

// Data dropdown
$customers = $pdo->query("SELECT * FROM customers ORDER BY nama ASC")->fetchAll();
$jenisList = $pdo->query("SELECT * FROM jenis_pengerjaan ORDER BY nama_layanan ASC")->fetchAll();
$materials = $pdo->query("SELECT * FROM material_stok ORDER BY nama_material ASC")->fetchAll();

// Filter & List Jadwal
$filterStatus = $_GET['status'] ?? '';
$filterPrioritas = $_GET['prioritas'] ?? '';
$search = trim((string)($_GET['q'] ?? ''));

$where = [];
$params = [];
if ($filterStatus !== '') {
    $where[] = 'jc.status_booking = ?';
    $params[] = $filterStatus;
}
if ($filterPrioritas !== '') {
    $where[] = 'jc.prioritas = ?';
    $params[] = $filterPrioritas;
}
if ($search !== '') {
    $where[] = '(jc.kode_booking LIKE ? OR c.nama LIKE ? OR c.unit_kendaraan LIKE ? OR c.kode_unit LIKE ?)';
    $like = "%{$search}%";
    array_push($params, $like, $like, $like, $like);
}

$sql = "
    SELECT jc.*, c.nama AS nama_customer, c.no_hp, c.unit_kendaraan, c.kode_unit,
           jp.nama_layanan, jp.estimasi_menit
    FROM jadwal_customer jc
    JOIN customers c ON c.id = jc.customer_id
    JOIN jenis_pengerjaan jp ON jp.id = jc.jenis_pengerjaan_id
";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY jc.skor_prioritas DESC, jc.tanggal_kedatangan ASC, jc.jam_kedatangan ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$jadwalList = $stmt->fetchAll();

$showForm = isset($_GET['action']) && $_GET['action'] === 'new';

$topbarActions = '<a href="#form-booking" class="btn btn-primary" onclick="document.getElementById(\'formCard\').style.display=\'block\';">+ Input Jadwal Customer</a>';

renderLayoutStart(
    'Jadwal Kedatangan Customer',
    'Kelola permintaan customer, estimasi durasi, prioritas antrean, dan kesiapan material sebelum masuk workplan',
    'jadwal',
    $topbarActions
);
?>

<div class="card mb-4" id="formCard" style="<?= $showForm ? '' : 'display:none;' ?>">
  <div class="card-header">
    <h2 class="card-title">Input Permintaan &amp; Jadwal Kedatangan Customer</h2>
    <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('formCard').style.display='none';">Tutup</button>
  </div>
  <div class="card-body">
    <form method="POST" id="bookingForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Data Customer &amp; Unit</label>
          <div class="flex gap-3">
            <label style="display:flex; align-items:center; gap:6px; cursor:pointer;">
              <input type="radio" name="customer_mode" value="baru" checked onchange="toggleCustomerMode(this.value)"> Customer / Unit Baru
            </label>
            <label style="display:flex; align-items:center; gap:6px; cursor:pointer;">
              <input type="radio" name="customer_mode" value="lama" onchange="toggleCustomerMode(this.value)"> Pilih Customer Terdaftar
            </label>
          </div>
        </div>

        <div class="form-group full" id="customerLamaBox" style="display:none;">
          <label class="form-label">Pilih Customer Terdaftar</label>
          <select name="customer_id" class="form-control">
            <option value="">-- Pilih Customer --</option>
            <?php foreach ($customers as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e($c['nama']) ?> — <?= e($c['unit_kendaraan']) ?> (<?= e($c['kode_unit']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div id="customerBaruBox" class="form-group full" style="display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; margin-bottom:0;">
          <div class="form-group">
            <label class="form-label">Nama Customer / Perusahaan *</label>
            <input type="text" name="nama_customer" class="form-control" placeholder="Contoh: Budi Santoso / PT Maju">
          </div>
          <div class="form-group">
            <label class="form-label">No. HP / WhatsApp</label>
            <input type="text" name="no_hp" class="form-control" placeholder="0812xxxx">
          </div>
          <div class="form-group">
            <label class="form-label">Tipe Unit / Kendaraan *</label>
            <input type="text" name="unit_kendaraan" class="form-control" placeholder="Contoh: Toyota Avanza / Mesin Diesel">
          </div>
          <div class="form-group">
            <label class="form-label">No. Polisi / Seri Unit *</label>
            <input type="text" name="kode_unit" class="form-control" placeholder="Contoh: B 1234 XYZ">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Jenis Pengerjaan &amp; Estimasi Durasi *</label>
          <select name="jenis_pengerjaan_id" id="jenisSelect" class="form-control" required>
            <?php foreach ($jenisList as $jp): ?>
              <option value="<?= (int)$jp['id'] ?>" data-durasi="<?= (int)$jp['estimasi_menit'] ?>">
                <?= e($jp['nama_layanan']) ?> (<?= (int)$jp['estimasi_menit'] ?> menit &bull; <?= e($jp['tingkat_kesulitan']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Tingkat Prioritas</label>
          <select name="prioritas" class="form-control">
            <option value="Normal">Normal (Antrean Reguler)</option>
            <option value="Tinggi">Tinggi (Diutamakan)</option>
            <option value="Urgent">Urgent (Armada / Darurat)</option>
            <option value="Rendah">Rendah (Fleksibel)</option>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Tanggal Kedatangan *</label>
          <input type="date" name="tanggal_kedatangan" id="tglDatang" class="form-control" value="<?= date('Y-m-d') ?>" required>
        </div>

        <div class="form-group">
          <label class="form-label">Jam Kedatangan *</label>
          <input type="time" name="jam_kedatangan" id="jamDatang" class="form-control" value="09:00" required>
        </div>

        <div class="form-group">
          <label class="form-label">Tenggat Batas Selesai (Tanggal)</label>
          <input type="date" name="tenggat_tanggal" class="form-control" value="<?= date('Y-m-d') ?>" required>
        </div>

        <div class="form-group">
          <label class="form-label">Tenggat Batas Selesai (Jam)</label>
          <input type="time" name="tenggat_jam" class="form-control" value="16:30" required>
        </div>

        <div class="form-group full">
          <label class="form-label">Kebutuhan Material / Suku Cadang (Opsional)</label>
          <div style="display:grid; grid-template-columns: 2fr 100px; gap:10px;">
            <select name="material_id[]" class="form-control">
              <option value="">-- Tidak perlu part khusus / Jasa saja --</option>
              <?php foreach ($materials as $m): ?>
                <option value="<?= (int)$m['id'] ?>">
                  <?= e($m['kode_part']) ?> — <?= e($m['nama_material']) ?> (Stok: <?= (int)$m['stok_tersedia'] ?> <?= e($m['satuan']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
            <input type="number" name="material_qty[]" class="form-control" value="1" min="1" title="Qty">
          </div>
        </div>

        <div class="form-group full">
          <label class="form-label">Keluhan / Catatan Pengerjaan</label>
          <textarea name="keluhan_catatan" class="form-control" rows="2" placeholder="Catatan keluhan customer atau instruksi khusus..."></textarea>
        </div>

        <div class="form-group full">
          <div class="flex items-center justify-between" style="flex-wrap:wrap; gap:10px; background:#f8fafc; padding:12px; border-radius:8px; border:1px solid var(--border-color);">
            <div class="flex items-center gap-2">
              <button type="button" class="btn btn-outline btn-sm" onclick="cekSlotPreview()">Cek Kapasitas &amp; Slot Tersedia</button>
              <span id="slotPreviewResult" class="text-sm text-muted">Klik untuk simulasi slot tanpa bentrok</span>
            </div>
            <label style="display:flex; align-items:center; gap:7px; font-size:13px; font-weight:600; cursor:pointer;">
              <input type="checkbox" name="auto_assign" value="1" checked>
              Langsung susun ke Workplan jika slot &amp; material siap
            </label>
          </div>
        </div>
      </div>

      <div class="flex justify-between mt-3">
        <span></span>
        <button type="submit" name="simpan_jadwal" value="1" class="btn btn-primary">Simpan Jadwal Customer</button>
      </div>
    </form>
  </div>
</div>

<!-- Filter Bar -->
<div class="card mb-4">
  <div class="card-body">
    <form method="GET" class="flex items-center gap-3" style="flex-wrap:wrap;">
      <input type="text" name="q" value="<?= e($search) ?>" class="form-control" style="max-width:260px;" placeholder="Cari booking, customer, unit...">
      <select name="status" class="form-control" style="max-width:190px;">
        <option value="">Semua Status Booking</option>
        <?php foreach (['Menunggu Jadwal', 'Terjadwal', 'Dalam Pengerjaan', 'Selesai', 'Ditunda', 'Dibatalkan'] as $st): ?>
          <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e($st) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="prioritas" class="form-control" style="max-width:160px;">
        <option value="">Semua Prioritas</option>
        <?php foreach (['Urgent', 'Tinggi', 'Normal', 'Rendah'] as $pr): ?>
          <option value="<?= e($pr) ?>" <?= $filterPrioritas === $pr ? 'selected' : '' ?>><?= e($pr) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-outline">Filter</button>
      <?php if ($search !== '' || $filterStatus !== '' || $filterPrioritas !== ''): ?>
        <a href="jadwal_customer.php" class="btn btn-outline">Reset</a>
      <?php endif; ?>
    </form>
  </div>
</div>

<!-- Tabel Daftar Jadwal Customer -->
<div class="card">
  <div class="card-header">
    <h2 class="card-title">Daftar Jadwal &amp; Antrean Terurut Berdasarkan Skor Prioritas (<?= count($jadwalList) ?>)</h2>
  </div>
  <div class="table-responsive">
    <table>
      <thead>
        <tr>
          <th>Skor</th>
          <th>Booking &amp; Customer</th>
          <th>Jenis Pengerjaan</th>
          <th>Kedatangan &amp; Tenggat</th>
          <th>Prioritas</th>
          <th>Material</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($jadwalList)): ?>
          <tr><td colspan="8" class="text-muted" style="text-align:center; padding:28px;">Tidak ada data jadwal customer yang cocok.</td></tr>
        <?php else: ?>
          <?php foreach ($jadwalList as $row): ?>
            <tr>
              <td><span class="badge badge-primary font-mono"><?= (int)$row['skor_prioritas'] ?></span></td>
              <td>
                <strong><?= e($row['kode_booking']) ?></strong> &bull; <?= e($row['nama_customer']) ?>
                <div class="text-xs text-muted"><?= e($row['unit_kendaraan']) ?> (<?= e($row['kode_unit']) ?>) &bull; <?= e($row['no_hp']) ?></div>
              </td>
              <td>
                <strong><?= e($row['nama_layanan']) ?></strong>
                <div class="text-xs text-muted">Est. <?= (int)$row['estimasi_menit'] ?> menit</div>
              </td>
              <td class="text-sm">
                Datang: <?= formatTanggalIndo($row['tanggal_kedatangan']) ?> <?= e(formatJam($row['jam_kedatangan'])) ?>
                <div class="text-xs text-muted">SLA: <?= date('d/m H:i', strtotime($row['tenggat_selesai'])) ?></div>
              </td>
              <td><?= badgePrioritas($row['prioritas']) ?></td>
              <td><?= badgeMaterial($row['status_material']) ?></td>
              <td><?= badgeStatusBooking($row['status_booking']) ?></td>
              <td style="white-space:nowrap;">
                <?php if ($row['status_booking'] === 'Menunggu Jadwal'): ?>
                  <a href="workplan.php?assign_jadwal=<?= (int)$row['id'] ?>&tanggal=<?= e($row['tanggal_kedatangan']) ?>" class="btn btn-primary btn-sm">Jadwalkan</a>
                <?php endif; ?>
                <a href="jadwal_customer.php?hapus=<?= (int)$row['id'] ?>" class="btn btn-outline btn-sm" style="color:var(--danger);" data-confirm="Hapus jadwal <?= e($row['kode_booking']) ?>?">Hapus</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function toggleCustomerMode(mode) {
  document.getElementById('customerLamaBox').style.display = mode === 'lama' ? 'block' : 'none';
  document.getElementById('customerBaruBox').style.display = mode === 'baru' ? 'grid' : 'none';
}

async function cekSlotPreview() {
  const jenis = document.getElementById('jenisSelect').value;
  const tgl = document.getElementById('tglDatang').value;
  const jam = document.getElementById('jamDatang').value;
  const out = document.getElementById('slotPreviewResult');
  out.textContent = 'Memeriksa ketersediaan teknisi dan bay...';
  try {
    const res = await fetch(`api_cek_kapasitas.php?mode=slot&jenis_id=${encodeURIComponent(jenis)}&tanggal=${encodeURIComponent(tgl)}&jam=${encodeURIComponent(jam)}`);
    const data = await res.json();
    out.textContent = data.message;
    out.style.color = data.found ? '#16a34a' : '#dc2626';
    out.style.fontWeight = '600';
  } catch (e) {
    out.textContent = 'Gagal memeriksa slot.';
  }
}
</script>

<?php renderLayoutEnd(); ?>
