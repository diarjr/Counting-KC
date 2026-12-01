<?php
date_default_timezone_set('Asia/Jakarta'); 
session_start();

$file = 'data.json';
$downtime_file = 'downtime.json';
$status_file = 'status.json'; 
$operator_file = 'operator.json';
$keterangan_file = 'downtime_keterangan.json';
$kapal_file = 'kapal.json'; // File penyimpan nama kapal

// --- LOGIKA SIMPAN OPERATOR DARI DASHBOARD ---
if (isset($_POST['set_operator'])) {
    $operator_baru = htmlspecialchars(trim($_POST['operator_nama']));
    if (!empty($operator_baru)) {
        $_SESSION['operator_nama'] = $operator_baru;
        file_put_contents($operator_file, json_encode(['operator' => $operator_baru]));
    }
    header("Location: index.php");
    exit;
}

// --- LOGIKA API AJAX SIMPAN NAMA KAPAL ---
if (isset($_POST['action_kapal'])) {
    $nama_kapal = htmlspecialchars(trim($_POST['nama_kapal'] ?? ''));
    file_put_contents($kapal_file, json_encode(['kapal' => $nama_kapal]));
    echo "OK";
    exit;
}

// Ambil Operator Aktif (Prioritas: operator.json -> Session -> 'System')
$operator_aktif = 'System';
if (file_exists($operator_file)) {
    $op_data = json_decode(file_get_contents($operator_file), true);
    if (!empty($op_data['operator'])) {
        $operator_aktif = $op_data['operator'];
    }
} elseif (isset($_SESSION['operator_nama'])) {
    $operator_aktif = $_SESSION['operator_nama'];
}

// Ambil Nama Kapal Aktif
$nama_kapal_aktif = '';
if (file_exists($kapal_file)) {
    $kapal_data = json_decode(file_get_contents($kapal_file), true);
    $nama_kapal_aktif = $kapal_data['kapal'] ?? '';
}

// --- LOGIKA API AJAX SIMPAN KETERANGAN DOWNTIME ---
if (isset($_POST['action_keterangan'])) {
    $dt_id = $_POST['dt_id'] ?? '';
    $ket_text = $_POST['keterangan'] ?? '';
    
    if ($dt_id !== '') {
        $ket_data = file_exists($keterangan_file) ? json_decode(file_get_contents($keterangan_file), true) : [];
        $ket_data[$dt_id] = htmlspecialchars($ket_text);
        file_put_contents($keterangan_file, json_encode($ket_data));
        echo "OK";
    }
    exit;
}

// --- LOGIKA 1: MENERIMA DATA DARI ESP32 / POST REQUEST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['set_operator']) && !isset($_POST['action_keterangan']) && !isset($_POST['action_kapal'])) {
    if (isset($_POST['type']) && $_POST['type'] === 'heartbeat') {
        file_put_contents($status_file, json_encode(['last_seen' => time()]));
        echo "Ping Diterima";
        exit;
    }

    $count = $_POST['count'] ?? 0;
    $jeda = $_POST['jeda'] ?? '-';
    $waktu_sekarang_str = date('Y-m-d H:i:s');
    $waktu_sekarang_ts = time();
    
    // Gunakan operator dari POST (jika dikirim ESP32) atau fallback ke $operator_aktif
    $operator = !empty($_POST['operator']) ? $_POST['operator'] : (!empty($_POST['nama']) ? $_POST['nama'] : $operator_aktif);
    
    $current_data = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    
    // Logika Cek Downtime (> 5 Menit atau 300 Detik)
    if (!empty($current_data)) {
        $last_data = $current_data[0];
        $waktu_terakhir_ts = strtotime($last_data['waktu']);
        $selisih_detik = $waktu_sekarang_ts - $waktu_terakhir_ts;
        
        if ($selisih_detik >= 300) {
            $downtime_data = file_exists($downtime_file) ? json_decode(file_get_contents($downtime_file), true) : [];
            
            $dt_jam = floor($selisih_detik / 3600);
            $dt_menit = floor(($selisih_detik % 3600) / 60);
            
            $durasi_teks = ($dt_jam > 0) ? "{$dt_jam} jam {$dt_menit} menit" : "{$dt_menit} menit";
            
            array_unshift($downtime_data, [
                'id' => 'dt_' . $waktu_terakhir_ts,
                'mulai' => date('Y-m-d H:i:s', $waktu_terakhir_ts),
                'selesai' => date('Y-m-d H:i:s', $waktu_sekarang_ts),
                'durasi' => $durasi_teks,
                'durasi_detik' => $selisih_detik
            ]);
            
            file_put_contents($downtime_file, json_encode($downtime_data));
        }
    }
    
    // Simpan data cycle utama
    array_unshift($current_data, [
        'count'    => $count,
        'operator' => $operator,
        'jeda'     => $jeda,
        'waktu'    => $waktu_sekarang_str
    ]);
    file_put_contents($file, json_encode($current_data));
    
    file_put_contents($status_file, json_encode(['last_seen' => time()]));
    echo "Data Berhasil Diterima";
    exit;
}

// --- LOGIKA HELPER & HITUNG DOWNTIME/STATISTIK ---
$log_data = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
$downtime_data = file_exists($downtime_file) ? json_decode(file_get_contents($downtime_file), true) : [];
$keterangan_data = file_exists($keterangan_file) ? json_decode(file_get_contents($keterangan_file), true) : [];

function jedaKeDetik($jedaStr) {
    if ($jedaStr == '-' || $jedaStr == 'Hitungan Pertama' || empty($jedaStr)) return null;
    $menit = 0; $detik = 0;
    if (preg_match('/(\d+)m/', $jedaStr, $matches)) $menit = (int)$matches[1];
    if (preg_match('/(\d+)s/', $jedaStr, $matches)) $detik = (int)$matches[1];
    return ($menit * 60) + $detik;
}

function detikKeFormat($totalDetik) {
    if ($totalDetik === null) return "-";
    $m = floor($totalDetik / 60);
    $s = round($totalDetik % 60);
    return "{$m}m {$s}s";
}

// Perhitungan Statistik
$total_cycle = count($log_data);

$valid_cycle_detik = [];
foreach ($log_data as $row) {
    $detik_murni = jedaKeDetik($row['jeda']);
    if ($detik_murni !== null) {
        $valid_cycle_detik[] = $detik_murni;
    }
}

$rata_cycle_teks = "-";
$tercepat_cycle_teks = "-";
$terlama_cycle_teks = "-";

if (!empty($valid_cycle_detik)) {
    $rata_cycle_teks = detikKeFormat(array_sum($valid_cycle_detik) / count($valid_cycle_detik));
    $tercepat_cycle_teks = detikKeFormat(min($valid_cycle_detik));
    $terlama_cycle_teks = detikKeFormat(max($valid_cycle_detik));
}

$total_operasional_teks = "0 jam 0 menit";
if (count($log_data) >= 2) {
    $waktu_terlama = strtotime($log_data[count($log_data) - 1]['waktu']); 
    $waktu_terbaru = strtotime($log_data[0]['waktu']);                  
    $selisih_operasional = $waktu_terbaru - $waktu_terlama;
    
    $op_jam = floor($selisih_operasional / 3600);
    $op_menit = floor(($selisih_operasional % 3600) / 60);
    $total_operasional_teks = "{$op_jam} jam {$op_menit} menit";
}

// Perhitungan Total Downtime
$total_downtime_detik = 0;
foreach ($downtime_data as $dt) {
    $total_downtime_detik += $dt['durasi_detik'] ?? 0;
}

$total_dt_jam = floor($total_downtime_detik / 3600);
$total_dt_menit = floor(($total_downtime_detik % 3600) / 60);

if ($total_dt_jam > 0) {
    $total_downtime_teks = "{$total_dt_jam} jam {$total_dt_menit} menit";
    $total_downtime_card = "{$total_dt_jam}j {$total_dt_menit}m";
} else {
    $total_downtime_teks = "{$total_dt_menit} menit";
    $total_downtime_card = "{$total_dt_menit}m";
}

// --- LOGIKA STATUS ONLINE / OFFLINE ---
$is_online = false;
if (file_exists($status_file)) {
    $status_data = json_decode(file_get_contents($status_file), true);
    $last_seen = $status_data['last_seen'] ?? 0;
    if ((time() - $last_seen) <= 8) {
        $is_online = true;
    }
}

// --- LOGIKA HAPUS DATA ---
if (isset($_GET['action'])) {
    if ($_GET['action'] === 'clear_cycle') {
        if (file_exists($file)) unlink($file);
        header("Location: index.php");
        exit;
    }
    if ($_GET['action'] === 'clear_downtime') {
        if (file_exists($downtime_file)) unlink($downtime_file);
        if (file_exists($keterangan_file)) unlink($keterangan_file);
        header("Location: index.php");
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Counting KC</title>
    <!-- Library xlsx-js-style untuk Ekspor .XLSX Bergaya/Berwarna Murni -->
    <script src="https://cdn.jsdelivr.net/npm/xlsx-js-style@1.2.0/dist/xlsx.bundle.js"></script>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; margin: 30px; background-color: #f4f7f6; color: #333; }
        .container { max-width: 1440px; margin: 0 auto; background: white; padding: 25px; border-radius: 8px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .header-wrapper { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #1F497D; padding-bottom: 15px; margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
        h2 { margin: 0; color: #1F497D; }
        
        .header-right { display: flex; align-items: center; gap: 15px; }
        .operator-box { display: flex; align-items: center; background: #eef2f7; padding: 6px 12px; border-radius: 6px; border: 1px solid #cbd5e1; }
        .operator-box input[type="text"] { border: 1px solid #94a3b8; padding: 4px 8px; border-radius: 4px; font-size: 13px; outline: none; margin-right: 6px; }
        .operator-box button { background: #1F497D; color: white; border: none; padding: 5px 10px; border-radius: 4px; cursor: pointer; font-size: 12px; font-weight: bold; }
        .operator-box button:hover { background: #153257; }

        .status-badge { padding: 6px 14px; font-weight: bold; border-radius: 20px; font-size: 13px; display: inline-flex; align-items: center; gap: 6px; }
        .online { background-color: #e2fbe8; color: #1e7e34; border: 1px solid #bbe0c3; }
        .offline { background-color: #fce8e6; color: #bd2130; border: 1px solid #f5c6cb; }
        .dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
        .online .dot { background-color: #1e7e34; animation: blink 1.5s infinite; }
        .offline .dot { background-color: #bd2130; }
        @keyframes blink { 0% { opacity: 0.3; } 50% { opacity: 1; } 100% { opacity: 0.3; } }

        /* Grid Statistik 7 Kolom Sejajar */
        .stats-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 12px; margin-bottom: 25px; }
        .stat-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; display: flex; align-items: center; gap: 10px; box-shadow: 0 2px 4px rgba(0,0,0,0.02); }
        .stat-icon { width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 18px; font-weight: bold; flex-shrink: 0; }
        .stat-info { display: flex; flex-direction: column; width: 100%; overflow: hidden; }
        .stat-label { font-size: 10px; font-weight: bold; color: #64748b; text-transform: uppercase; margin-bottom: 2px; }
        .stat-value { font-size: 18px; font-weight: bold; color: #0f172a; white-space: nowrap; }
        .stat-unit { font-size: 11px; color: #64748b; margin-top: 1px; }

        .ic-blue { background-color: #eff6ff; color: #2563eb; }
        .ic-green { background-color: #f0fdf4; color: #16a34a; }
        .ic-red { background-color: #fef2f2; color: #dc2626; }

        .input-kapal {
            width: 100%;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 4px 6px;
            font-size: 13px;
            font-weight: bold;
            color: #1F497D;
            outline: none;
            background: #f8fafc;
            box-sizing: border-box;
        }
        .input-kapal:focus {
            border-color: #1F497D;
            background: #ffffff;
        }

        .dashboard-grid { display: flex; gap: 25px; }
        .card-cycle { flex: 5; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 20px; }
        .card-downtime { flex: 5; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 20px; }
        
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .card-title { font-size: 15px; font-weight: bold; color: #1F497D; text-transform: uppercase; }

        .btn-group { display: flex; gap: 8px; }
        .btn { padding: 6px 12px; font-size: 12px; font-weight: bold; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .btn-excel { background-color: #fff; color: #217346; border: 1px solid #217346; }
        .btn-excel:hover { background-color: #eaf5ee; }
        .btn-clear { background-color: #fff; color: #d9534f; border: 1px solid #d9534f; }
        .btn-clear:hover { background-color: #fdf2f2; }
        
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px 12px; border: 1px solid #e2e8f0; font-size: 14px; }
        th { background-color: #0d233a; color: white; text-transform: uppercase; font-size: 12px; }
        tr:nth-child(even) { background-color: #f8fafc; }
        .txt-bold { font-weight: bold; color: #1F497D; }
        .txt-danger { color: #d9534f; font-weight: bold; }

        .input-keterangan {
            width: 90%;
            padding: 6px;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            font-family: inherit;
            font-size: 13px;
        }
        .input-keterangan:focus {
            border-color: #1F497D;
            outline: none;
            background-color: #f1f5f9;
        }
    </style>
</head>
<body>

<div class="container">
    <div class="header-wrapper">
        <h2>Sistem Counting & Monitoring KC</h2>
        
        <div class="header-right">
            <!-- Form Set Operator -->
            <form method="POST" class="operator-box">
                <input type="text" name="operator_nama" placeholder="Nama Operator..." value="<?= htmlspecialchars($operator_aktif !== 'System' ? $operator_aktif : '') ?>" required onfocus="pauseRefresh()" onblur="resumeRefresh()">
                <button type="submit" name="set_operator">Set Operator</button>
            </form>

            <?php if ($is_online): ?>
                <div class="status-badge online"><span class="dot"></span> ESP32 TERHUBUNG</div>
            <?php else: ?>
                <div class="status-badge offline"><span class="dot"></span> ESP32 TERPUTUS</div>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="stats-grid">
        <!-- Kartu Input Nama Kapal -->
        <div class="stat-card">
            <div class="stat-icon ic-blue">🚢</div>
            <div class="stat-info">
                <span class="stat-label">Nama Kapal</span>
                <input type="text" 
                       id="input_nama_kapal" 
                       class="input-kapal" 
                       value="<?= htmlspecialchars($nama_kapal_aktif) ?>" 
                       placeholder="Ketik Kapal..." 
                       onfocus="pauseRefresh()" 
                       onblur="resumeRefresh()" 
                       oninput="simpanNamaKapal(this.value)">
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon ic-blue">🔄</div>
            <div class="stat-info">
                <span class="stat-label">Total Cycle</span>
                <span class="stat-value" style="color: #2563eb;"><?= $total_cycle ?></span>
                <span class="stat-unit">Cycle</span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon ic-green">⏱️</div>
            <div class="stat-info">
                <span class="stat-label">Rata-Rata Cycle</span>
                <span class="stat-value" style="color: #16a34a;"><?= $rata_cycle_teks ?></span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon ic-green">⚡</div>
            <div class="stat-info">
                <span class="stat-label">Cycle Tercepat</span>
                <span class="stat-value" style="color: #16a34a;"><?= $tercepat_cycle_teks ?></span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon ic-red">🚨</div>
            <div class="stat-info">
                <span class="stat-label">Cycle Terlama</span>
                <span class="stat-value" style="color: #dc2626;"><?= $terlama_cycle_teks ?></span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon ic-blue">🕒</div>
            <div class="stat-info">
                <span class="stat-label">Total Operasional</span>
                <span class="stat-value" style="font-size: 15px; color: #1e3a8a;"><?= $total_operasional_teks ?></span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon ic-red">⏸️</div>
            <div class="stat-info">
                <span class="stat-label">Total Downtime</span>
                <span class="stat-value" style="color: #dc2626;"><?= $total_downtime_card ?></span>
            </div>
        </div>
    </div>
    
    <div class="dashboard-grid">
        <!-- CARD DATA CYCLE -->
        <div class="card-cycle">
            <div class="card-header">
                <div class="card-title">DATA CYCLE TERBARU</div>
                <div class="btn-group">
                    <button onclick="exportCycleExcel()" class="btn btn-excel">📄 Export</button>
                    <a href="?action=clear_cycle" onclick="return confirm('Hapus semua data cycle?')" class="btn btn-clear">🗑️ Hapus</a>
                </div>
            </div>
            <table>
                <tr>
                    <th style="width: 10%; text-align: center;">NO</th>
                    <th style="width: 25%; text-align: center;">OPERATOR</th>
                    <th style="width: 25%; text-align: center;">CYCLE TIME</th>
                    <th style="width: 40%; text-align: center;">WAKTU</th>
                </tr>
                <?php if (empty($log_data)): ?>
                    <tr><td colspan="4" style="text-align:center; color: #777; padding: 20px;">📭 Belum ada data masuk.</td></tr>
                <?php else: ?>
                    <?php foreach ($log_data as $row): ?>
                        <tr>
                            <td align="center" class="txt-bold"><?= $row['count'] ?></td>
                            <td align="center"><?= htmlspecialchars($row['operator'] ?? $row['nama'] ?? 'System') ?></td>
                            <td align="center"><?= $row['jeda'] ?></td>
                            <td align="center"><?= $row['waktu'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </table>
        </div>
        
        <!-- CARD DOWNTIME -->
        <div class="card-downtime">
            <div class="card-header">
                <div class="card-title">DOWNTIME (JEDA AKTIVITAS)</div>
                <div class="btn-group">
                    <button onclick="exportDowntimeExcel()" class="btn btn-excel">📄 Export</button>
                    <a href="?action=clear_downtime" onclick="return confirm('Hapus semua data downtime?')" class="btn btn-clear">🗑️ Hapus</a>
                </div>
            </div>
            <table id="tabel-downtime">
                <tr>
                    <th style="width: 6%; text-align: center;">NO</th>
                    <th style="width: 24%; text-align: center;">MULAI</th>
                    <th style="width: 24%; text-align: center;">SELESAI</th>
                    <th style="width: 20%; text-align: center;">DURASI</th>
                    <th style="width: 26%; text-align: center;">KETERANGAN</th>
                </tr>
                <?php if (empty($downtime_data)): ?>
                    <tr><td colspan="5" style="text-align:center; color: #777; padding: 20px;">🟢 Sistem lancar, belum ada downtime (> 5 mnt).</td></tr>
                <?php else: ?>
                    <?php 
                    // TAMPILKAN URUTAN DOWNTIME TERBARU DI ATAS (Sama seperti Data Cycle)
                    $total_dt_items = count($downtime_data);
                    $index = 0;
                    foreach ($downtime_data as $row):$no_tampil = $total_dt_items -$index;
                        $index++;$row_id = isset($row['id']) ?$row['id'] : 'dt_old_' . strtotime($row['mulai']);$ket_val = $keterangan_data[$row_id] ?? '';
                        
                        $durasi_tampil =$row['durasi'];
                        if (isset($row['durasi_detik'])) {$d_jam = floor($row['durasi_detik'] / 3600);$d_menit = floor(($row['durasi_detik'] % 3600) / 60);$durasi_tampil = ($d_jam > 0) ? "{$d_jam} jam {$d_menit} menit" : "{$d_menit} menit";
                        }
                    ?>
                        <tr>
                            <td align="center" class="txt-bold"><?= $no_tampil ?></td>
                            <td align="center"><?= $row['mulai'] ?></td>
                            <td align="center"><?= $row['selesai'] ?></td>
                            <td align="center" class="txt-danger"><?= $durasi_tampil ?></td>
                            <td align="center">
                                <input type="text" 
                                       id="<?= $row_id ?>" 
                                       class="input-keterangan" 
                                       value="<?= htmlspecialchars($ket_val) ?>"
                                       placeholder="Ketik keterangan..." 
                                       onfocus="pauseRefresh()"
                                       onblur="resumeRefresh()"
                                       oninput="simpanKeterangan('<?= $row_id ?>', this.value)">
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </table>
        </div>
    </div>
</div>

<script>
// --- LOGIKA REFRESH OTOMATIS ---
let refreshTimer;
const intervalRefresh = 3000; 

function startRefreshTimer() {
    clearTimeout(refreshTimer);
    refreshTimer = setTimeout(function() {
        window.location.reload();
    }, intervalRefresh);
}

function pauseRefresh() {
    clearTimeout(refreshTimer);
}

function resumeRefresh() {
    startRefreshTimer();
}

startRefreshTimer();

// --- SIMPAN NAMA KAPAL SERVER-SIDE (AJAX) ---
let timeoutKapal;
function simpanNamaKapal(teks) {
    clearTimeout(timeoutKapal);
    timeoutKapal = setTimeout(() => {
        const formData = new FormData();
        formData.append('action_kapal', '1');
        formData.append('nama_kapal', teks);

        fetch('index.php', {
            method: 'POST',
            body: formData
        }).catch(err => console.error('Gagal menyimpan nama kapal:', err));
    }, 500);
}

// --- SIMPAN KETERANGAN DOWNTIME SERVER-SIDE (AJAX) ---
let timeoutKeterangan = {};
function simpanKeterangan(id, teks) {
    clearTimeout(timeoutKeterangan[id]);
    timeoutKeterangan[id] = setTimeout(() => {
        const formData = new FormData();
        formData.append('action_keterangan', '1');
        formData.append('dt_id', id);
        formData.append('keterangan', teks);

        fetch('index.php', {
            method: 'POST',
            body: formData
        }).catch(err => console.error('Gagal menyimpan keterangan:', err));
    }, 500);
}

// --- FORMAT TANGGAL NAMA FILE EXCEL ---
function getTimestampString() {
    const date = new Date();
    return date.getFullYear() + 
           String(date.getMonth() + 1).padStart(2, '0') + 
           String(date.getDate()).padStart(2, '0') + '_' + 
           String(date.getHours()).padStart(2, '0') + 
           String(date.getMinutes()).padStart(2, '0') + 
           String(date.getSeconds()).padStart(2, '0');
}

// DEFINISI STYLES EXCEL
const borderThin = {
    top: { style: "thin", color: { rgb: "D1D5DB" } },
    bottom: { style: "thin", color: { rgb: "D1D5DB" } },
    left: { style: "thin", color: { rgb: "D1D5DB" } },
    right: { style: "thin", color: { rgb: "D1D5DB" } }
};

const styleMainTitle = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "FFFFFF" } },
    fill: { fgColor: { rgb: "1F497D" } },
    alignment: { horizontal: "left", vertical: "center" }
};

const styleTableHeader = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "FFFFFF" } },
    fill: { fgColor: { rgb: "0D233A" } },
    alignment: { horizontal: "center", vertical: "center" }
};

const styleLabelStat = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "000000" } },
    fill: { fgColor: { rgb: "F1F5F9" } },
    alignment: { horizontal: "left", vertical: "center" },
    border: borderThin
};

const styleValStatBlue = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "2563EB" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleValStatGreen = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "16A34A" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleValStatRed = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "DC2626" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleValStatDarkBlue = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "1E3A8A" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleCellNo = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "1F497D" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleCellStandard = {
    font: { name: "Calibri", sz: 12, color: { rgb: "000000" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

const styleCellRed = {
    font: { name: "Calibri", sz: 12, bold: true, color: { rgb: "DC2626" } },
    alignment: { horizontal: "center", vertical: "center" },
    border: borderThin
};

// --- 1. EXPORT DATA CYCLE TIME KE .XLSX BERWARNA ---
function exportCycleExcel() {
    const namaKapal = document.getElementById('input_nama_kapal').value || "-";
    const totalCycle = "<?= $total_cycle ?>";
    const rataCycle = "<?= $rata_cycle_teks ?>";
    const cepatCycle = "<?= $tercepat_cycle_teks ?>";
    const lamaCycle = "<?= $terlama_cycle_teks ?>";
    const totalOp = "<?= $total_operasional_teks ?>";
    const totalDt = "<?= $total_downtime_teks ?>";

    const logData = <?= json_encode($log_data) ?>;
    
    if (!logData || logData.length === 0) {
        alert("Belum ada data cycle untuk di-export!");
        return;
    }

    let rawData = [
        [ { v: "RINGKASAN STATISTIK MONITORING KC", s: styleMainTitle }, { v: "", s: styleMainTitle }, { v: "", s: styleMainTitle }, { v: "", s: styleMainTitle } ],
        [ { v: "Nama Kapal", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: namaKapal, s: styleValStatDarkBlue } ],
        [ { v: "Total Cycle", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: totalCycle + " Cycle", s: styleValStatBlue } ],
        [ { v: "Rata-Rata Cycle Time", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: rataCycle, s: styleValStatGreen } ],
        [ { v: "Cycle Tercepat", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: cepatCycle, s: styleValStatGreen } ],
        [ { v: "Cycle Terlama", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: lamaCycle, s: styleValStatRed } ],
        [ { v: "Total Operasional", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: totalOp, s: styleValStatDarkBlue } ],
        [ { v: "Total Downtime", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: totalDt, s: styleValStatRed } ],
        [ { v: "", s: {} }, { v: "", s: {} }, { v: "", s: {} }, { v: "", s: {} } ],
        [ { v: "NO", s: styleTableHeader }, { v: "OPERATOR", s: styleTableHeader }, { v: "CYCLE TIME", s: styleTableHeader }, { v: "WAKTU", s: styleTableHeader } ]
    ];

    logData.forEach(row => {
        rawData.push([
            { v: parseInt(row.count), s: styleCellNo },
            { v: row.operator || row.nama || 'System', s: styleCellStandard },
            { v: row.jeda, s: styleCellStandard },
            { v: row.waktu, s: styleCellStandard }
        ]);
    });

    const ws = XLSX.utils.aoa_to_sheet([]);

    for (let r = 0; r < rawData.length; r++) {
        for (let c = 0; c < rawData[r].length; c++) {
            const cellRef = XLSX.utils.encode_cell({ r: r, c: c });
            ws[cellRef] = rawData[r][c];
        }
    }

    ws['!ref'] = XLSX.utils.encode_range({
        s: { r: 0, c: 0 },
        e: { r: rawData.length - 1, c: 3 }
    });

    ws['!merges'] = [
        { s: { r: 0, c: 0 }, e: { r: 0, c: 3 } },
        { s: { r: 1, c: 0 }, e: { r: 1, c: 2 } },
        { s: { r: 2, c: 0 }, e: { r: 2, c: 2 } },
        { s: { r: 3, c: 0 }, e: { r: 3, c: 2 } },
        { s: { r: 4, c: 0 }, e: { r: 4, c: 2 } },
        { s: { r: 5, c: 0 }, e: { r: 5, c: 2 } },
        { s: { r: 6, c: 0 }, e: { r: 6, c: 2 } },
        { s: { r: 7, c: 0 }, e: { r: 7, c: 2 } }
    ];

    ws['!cols'] = [
        { wch: 6 },  
        { wch: 18 }, 
        { wch: 18 }, 
        { wch: 22 }  
    ];

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, "Data Counting KC");

    XLSX.writeFile(wb, `Data_Counting_KC_${getTimestampString()}.xlsx`);
}

// --- 2. EXPORT DATA DOWNTIME KE .XLSX BERWARNA (DENGAN NAMA KAPAL & URUTAN TERBARU DI ATAS) ---
function exportDowntimeExcel() {
    const namaKapal = document.getElementById('input_nama_kapal').value || "-";
    const totalDt = "<?= $total_downtime_teks ?>";
    const table = document.getElementById('tabel-downtime');
    if (!table) return;

    const cloneTable = table.cloneNode(true);
    const originalInputs = table.querySelectorAll('.input-keterangan');
    const clonedInputs = cloneTable.querySelectorAll('.input-keterangan');

    if (cloneTable.rows.length <= 1) {
        alert("Tidak ada data downtime untuk di-export!");
        return;
    }

    clonedInputs.forEach((input, index) => {
        const parentTd = input.parentNode;
        parentTd.textContent = originalInputs[index].value || ""; 
    });

    let rawData = [
        [ { v: "RINGKASAN DOWNTIME KC", s: styleMainTitle }, { v: "", s: styleMainTitle }, { v: "", s: styleMainTitle }, { v: "", s: styleMainTitle }, { v: "", s: styleMainTitle } ],
        [ { v: "Nama Kapal", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: namaKapal, s: styleValStatDarkBlue }, { v: "", s: styleValStatDarkBlue } ],
        [ { v: "Total Downtime", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: "", s: styleLabelStat }, { v: totalDt, s: styleValStatRed }, { v: "", s: styleValStatRed } ],
        [ { v: "", s: {} }, { v: "", s: {} }, { v: "", s: {} }, { v: "", s: {} }, { v: "", s: {} } ],
        [ 
            { v: "NO", s: styleTableHeader }, 
            { v: "MULAI", s: styleTableHeader }, 
            { v: "SELESAI", s: styleTableHeader }, 
            { v: "DURASI", s: styleTableHeader }, 
            { v: "KETERANGAN", s: styleTableHeader } 
        ]
    ];

    // BACA BARIS TABEL DOWNTIME (LANGSUNG TERBARU DI ATAS SESUAI DASHBOARD)
    for (let i = 1; i < cloneTable.rows.length; i++) {
        let row = cloneTable.rows[i];
        rawData.push([
            { v: parseInt(row.cells[0].textContent.trim()), s: styleCellNo },
            { v: row.cells[1].textContent.trim(), s: styleCellStandard },
            { v: row.cells[2].textContent.trim(), s: styleCellStandard },
            { v: row.cells[3].textContent.trim(), s: styleCellRed },
            { v: row.cells[4].textContent.trim(), s: styleCellStandard }
        ]);
    }

    const ws = XLSX.utils.aoa_to_sheet([]);

    for (let r = 0; r < rawData.length; r++) {
        for (let c = 0; c < rawData[r].length; c++) {
            const cellRef = XLSX.utils.encode_cell({ r: r, c: c });
            ws[cellRef] = rawData[r][c];
        }
    }

    ws['!ref'] = XLSX.utils.encode_range({
        s: { r: 0, c: 0 },
        e: { r: rawData.length - 1, c: 4 }
    });

    ws['!merges'] = [
        { s: { r: 0, c: 0 }, e: { r: 0, c: 4 } },
        { s: { r: 1, c: 0 }, e: { r: 1, c: 2 } },
        { s: { r: 1, c: 3 }, e: { r: 1, c: 4 } },
        { s: { r: 2, c: 0 }, e: { r: 2, c: 2 } },
        { s: { r: 2, c: 3 }, e: { r: 2, c: 4 } }
    ];

    ws['!cols'] = [
        { wch: 6 },  
        { wch: 22 }, 
        { wch: 22 }, 
        { wch: 22 }, 
        { wch: 30 }  
    ];

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, "Downtime KC");

    XLSX.writeFile(wb, `Downtime_KC_${getTimestampString()}.xlsx`);
}
</script>

</body>
</html>