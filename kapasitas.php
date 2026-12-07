<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/scheduler.php';
require_once __DIR__ . '/includes/layout.php';

requireLogin();
$pdo = getDB();

$tanggal = $_GET['tanggal'] ?? date('Y-m-d');
$d = DateTime::createFromFormat('Y-m-d', (string)$tanggal);
if (!$d || $d->format('Y-m-d') !== $tanggal) {
    $tanggal = date('Y-m-d');
}

$kap = getKapasitasHarian($pdo, $tanggal);
$areaList = array_values(array_filter($kap['area'], fn($a) => $a['status'] === 'Tersedia'));

$topbarActions = '
  <form method="GET" class="inline-form">
    <input type="date" name="tanggal" value="' . e($tanggal) . '" class="form-control" onchange="this.form.submit()">
  </form>';

renderLayoutStart('Kapasitas Teknisi & Area Kerja', 'Beban kerja, sisa waktu, dan jendela kosong pada ' . formatTanggalIndo($tanggal), 'kapasitas', $topbarActions);

function warnaUtilisasi(int $p): string
{
    return $p >= 85 ? 'fill-red' : ($p >= 55 ? 'fill-amber' : 'fill-blue');
}
?>

<div class="card mb-4">
  <div class="card-header"><h2 class="card-title">Kapasitas Teknisi</h2></div>
  <div class="table-responsive">
    <table>
      <thead><tr><th>Teknisi</th><th>Shift</th><th>Status</th><th style="min-width:200px;">Utilisasi</th><th>Sisa</th><th>Jendela Kosong</th></tr></thead>
      <tbody>
        <?php foreach ($kap['teknisi'] as $t): ?>
          <tr>
            <td><strong><?= e($t['nama']) ?></strong><div class="text-xs text-muted"><?= e($t['kode_teknisi']) ?> &bull; <?= e($t['spesialisasi']) ?></div></td>
            <td class="font-mono text-sm"><?= e(formatJam($t['shift_mulai'])) ?> - <?= e(formatJam($t['shift_selesai'])) ?></td>
            <td><?= $t['status'] === 'Aktif' ? badge('Aktif', 'badge-success') : badge($t['status'], 'badge-danger') ?></td>
            <td>
              <div class="text-xs font-mono mb-1"><?= (int)$t['terpakai_menit'] ?> / <?= (int)$t['kapasitas_harian_menit'] ?> mnt (<?= (int)$t['utilisasi_persen'] ?>%)</div>
              <div class="progress-track"><div class="progress-fill <?= warnaUtilisasi((int)$t['utilisasi_persen']) ?>" style="width:<?= (int)$t['utilisasi_persen'] ?>%"></div></div>
            </td>
            <td class="font-mono text-sm"><?= (int)$t['sisa_menit'] ?> mnt</td>
            <td class="text-sm">
              <?php if ($t['status'] !== 'Aktif'): ?>
                <span class="text-muted">Tidak tersedia</span>
              <?php else:
                $kosong = getSlotKosongTeknisi($pdo, $tanggal, $t);
                if (!$kosong): ?><span class="text-muted">Penuh</span>
                <?php else: foreach ($kosong as [$a, $b]): ?>
                  <span class="badge badge-muted font-mono"><?= e(formatJam($a)) ?>-<?= e(formatJam($b)) ?></span>
                <?php endforeach; endif; endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-header"><h2 class="card-title">Okupansi Work Bay</h2></div>
    <div class="card-body">
      <?php foreach ($kap['area'] as $a): ?>
        <div style="margin-bottom:12px;">
          <div class="flex justify-between items-center text-sm mb-1">
            <div><strong><?= e($a['kode_bay']) ?></strong> <span class="text-xs text-muted">&bull; <?= e($a['nama_area']) ?> (<?= e($a['tipe_area']) ?>)</span></div>
            <?= $a['status'] === 'Tersedia' ? '<span class="text-xs font-mono">' . (int)$a['terpakai_menit'] . ' mnt (' . (int)$a['utilisasi_persen'] . '%)</span>' : badge($a['status'], 'badge-danger') ?>
          </div>
          <div class="progress-track"><div class="progress-fill <?= warnaUtilisasi((int)$a['utilisasi_persen']) ?>" style="width:<?= (int)$a['utilisasi_persen'] ?>%"></div></div>
        </div>
      <?php endforeach; ?>
      <p class="text-xs text-muted" style="margin-bottom:0;">Okupansi dihitung dari <?= BAY_MENIT_OPERASIONAL ?> menit jam operasional bay (08:00 - 18:00).</p>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Cek Bentrok Jadwal</h2></div>
    <div class="card-body">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Teknisi</label>
          <select id="kTek" class="form-control">
            <?php foreach ($kap['teknisi'] as $t): if ($t['status'] !== 'Aktif') continue; ?>
              <option value="<?= (int)$t['id'] ?>"><?= e($t['nama']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Area Kerja</label>
          <select id="kArea" class="form-control">
            <?php foreach ($areaList as $a): ?>
              <option value="<?= (int)$a['id'] ?>"><?= e($a['nama_area']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Jam Mulai</label><input type="time" id="kMulai" class="form-control" value="13:00"></div>
        <div class="form-group"><label class="form-label">Jam Selesai</label><input type="time" id="kSelesai" class="form-control" value="14:30"></div>
      </div>
      <div class="mt-3 flex items-center gap-3">
        <button type="button" class="btn btn-outline" onclick="cekKonflik()">Periksa</button>
        <span id="hasilKonflik" class="text-sm text-muted">Pilih teknisi, bay, dan jam lalu klik Periksa.</span>
      </div>
    </div>
  </div>
</div>

<script>
async function cekKonflik() {
  const out = document.getElementById('hasilKonflik');
  const q = new URLSearchParams({
    mode: 'konflik',
    tanggal: <?= json_encode($tanggal) ?>,
    teknisi_id: document.getElementById('kTek').value,
    area_kerja_id: document.getElementById('kArea').value,
    jam_mulai: document.getElementById('kMulai').value,
    jam_selesai: document.getElementById('kSelesai').value
  });
  out.textContent = 'Memeriksa...';
  try {
    const data = await (await fetch('api_cek_kapasitas.php?' + q)).json();
    const pesan = [...(data.errors || []), ...(data.warnings || [])];
    out.textContent = data.ok ? ('Slot aman.' + (pesan.length ? ' ' + pesan.join(' ') : '')) : pesan.join(' ');
    out.style.color = data.ok ? (data.warnings && data.warnings.length ? '#b45309' : '#16a34a') : '#dc2626';
    out.style.fontWeight = '600';
  } catch (e) {
    out.textContent = 'Gagal memeriksa bentrok.';
  }
}
</script>

<?php renderLayoutEnd(); ?>
