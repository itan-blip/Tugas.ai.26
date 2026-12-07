<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/scheduler.php';

requireLogin();
header('Content-Type: application/json; charset=utf-8');

$pdo = getDB();
$mode = $_GET['mode'] ?? 'slot';

if ($mode === 'konflik') {
    $tanggal = $_GET['tanggal'] ?? date('Y-m-d');
    $jamMulai = $_GET['jam_mulai'] ?? '08:00';
    $jamSelesai = $_GET['jam_selesai'] ?? '09:00';
    $teknisiId = (int)($_GET['teknisi_id'] ?? 0);
    $areaId = (int)($_GET['area_kerja_id'] ?? 0);
    $excludeId = isset($_GET['exclude_id']) && $_GET['exclude_id'] !== '' ? (int)$_GET['exclude_id'] : null;

    if (strlen($jamMulai) === 5) $jamMulai .= ':00';
    if (strlen($jamSelesai) === 5) $jamSelesai .= ':00';

    if ($teknisiId <= 0 || $areaId <= 0) {
        echo json_encode(['ok' => false, 'errors' => ['Pilih teknisi dan area kerja terlebih dahulu.'], 'warnings' => []]);
        exit;
    }

    echo json_encode(cekKonflikJadwal($pdo, $tanggal, $jamMulai, $jamSelesai, $teknisiId, $areaId, $excludeId));
    exit;
}

// Mode: cari rekomendasi slot untuk jenis pengerjaan tertentu
$tanggal = $_GET['tanggal'] ?? date('Y-m-d');
$jam = $_GET['jam'] ?? '08:00';
$jenisId = (int)($_GET['jenis_id'] ?? 0);
if (strlen($jam) === 5) $jam .= ':00';

$st = $pdo->prepare("SELECT * FROM jenis_pengerjaan WHERE id = ?");
$st->execute([$jenisId]);
$jp = $st->fetch();

if (!$jp) {
    echo json_encode(['found' => false, 'message' => 'Pilih jenis pengerjaan terlebih dahulu.']);
    exit;
}

$slot = cariSlotTersedia(
    $pdo,
    $tanggal,
    (int)$jp['estimasi_menit'],
    $jp['spesialisasi_dibutuhkan'],
    $jp['tipe_area_dibutuhkan'],
    $jam
);

if (!$slot) {
    echo json_encode([
        'found' => false,
        'estimasi_menit' => (int)$jp['estimasi_menit'],
        'message' => 'Kapasitas teknisi / bay pada tanggal tersebut penuh untuk durasi ' . $jp['estimasi_menit'] . ' menit.'
    ]);
    exit;
}

echo json_encode([
    'found' => true,
    'estimasi_menit' => (int)$jp['estimasi_menit'],
    'slot' => $slot,
    'message' => sprintf(
        'Slot tersedia: %s - %s | Teknisi: %s | Area: %s',
        substr($slot['jam_mulai'], 0, 5),
        substr($slot['jam_selesai'], 0, 5),
        $slot['teknisi_nama'],
        $slot['area_nama']
    ),
]);
