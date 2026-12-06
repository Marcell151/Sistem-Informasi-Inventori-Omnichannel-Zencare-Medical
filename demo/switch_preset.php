<?php
// File: demo/switch_preset.php
// API ultra-cepat untuk mengganti preset database demo via shortcut keyboard (khusus localhost)
// Menggunakan in-place DELETE + INSERT dalam 1 transaksi InnoDB (tanpa DROP/CREATE table, tanpa spawn mysql.exe, tanpa session lock)
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Akses hanya diizinkan dari localhost.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method tidak diizinkan.']);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/sla_helper.php';

$presetNum = (int) ($_POST['preset'] ?? 0);
if ($presetNum < 1 || $presetNum > 8) {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json) && isset($json['preset'])) {
        $presetNum = (int) $json['preset'];
    }
}

$presetDir = __DIR__ . '/presets';
$backupDir = 'C:\\xampp\\backup_data';
$defaultSqlPath = file_exists(__DIR__ . '/../Demo_Bersih.sql')
    ? realpath(__DIR__ . '/../Demo_Bersih.sql')
    : ($backupDir . '\\Demo_Bersih.sql');

$presetMap = [
    1 => ['key' => 'default_demo4',          'path' => $defaultSqlPath],
    2 => ['key' => 'stok_normal',            'path' => $presetDir . '/demo_stok_normal.sql'],
    3 => ['key' => 'omnichannel',            'path' => $presetDir . '/demo_omnichannel.sql'],
    4 => ['key' => 'fefo_konversi',          'path' => $presetDir . '/demo_fefo_konversi.sql'],
    5 => ['key' => 'sudah_penerimaan',       'path' => $presetDir . '/demo_sudah_penerimaan.sql'],
    6 => ['key' => 'penerimaan_produk_baru', 'path' => $presetDir . '/demo_penerimaan_produk_baru.sql'],
    7 => ['key' => 'semhas_asli',            'path' => $presetDir . '/demo_semhas_asli.sql'],
    8 => ['key' => 'revisi_semhas',          'path' => $presetDir . '/demo_revisi_semhas.sql'],
];

if (!isset($presetMap[$presetNum])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Preset tidak valid (1-8).']);
    exit;
}

function refreshDemoRevisiTimestamps(PDO $pdo): void {
    $updates = [
        ['WEB-DEMO-24J-LEWAT',   30 * 3600, null, null],
        ['WEB-DEMO-24J-DEKAT',   21 * 3600 + 30 * 60, null, null],
        ['WEB-DEMO-24J-BARU',    2 * 3600, null, null],
        ['WEB-DEMO-EXT-PACK',    32 * 3600, null, null],
        ['WEB-DEMO-REQ-BATAL',   5 * 3600, 1 * 3600, null],
        ['WEB-DEMO-REFUND-WAIT', 8 * 3600, 2 * 3600, 1 * 3600],
        ['WEB-DEMO-AUTO-48J',    50 * 3600, null, 2 * 3600],
    ];
    $now = time();
    $st = $pdo->prepare("
        UPDATE penjualan
        SET created_at = ?, paid_at = ?, updated_at = ?,
            request_batal_waktu = COALESCE(?, request_batal_waktu),
            waktu_batal = COALESCE(?, waktu_batal)
        WHERE no_invoice = ?
    ");
    foreach ($updates as [$inv, $paidAgo, $reqAgo, $batalAgo]) {
        $paidStr  = date('Y-m-d H:i:s', $now - $paidAgo);
        $crStr    = date('Y-m-d H:i:s', $now - $paidAgo - 300);
        $reqStr   = $reqAgo   !== null ? date('Y-m-d H:i:s', $now - $reqAgo)   : null;
        $batalStr = $batalAgo !== null ? date('Y-m-d H:i:s', $now - $batalAgo) : null;
        $st->execute([$crStr, $paidStr, $paidStr, $reqStr, $batalStr, $inv]);
    }
    // Pastikan 1 transaksi Alkes terjual (POS-20261121-1130) selalu memiliki Garansi Aktif (terjual 3 hari lalu -> sisa 27 hari)
    $pdo->prepare("UPDATE penjualan SET created_at = ? WHERE no_invoice = 'POS-20261121-1130'")
        ->execute([date('Y-m-d H:i:s', $now - 3 * 86400)]);
    // Reset policy SLA ke kondisi awal Preset 8 (Mode Libur mati, 1 pesanan contoh sudah diperpanjang +24j)
    zcSaveSlaPolicy([
        'holiday' => [
            'enabled'    => false,
            'start_date' => '',
            'end_date'   => '',
            'reason'     => '',
            'updated_at' => '',
        ],
        'extensions' => [
            'WEB-DEMO-EXT-PACK' => [
                'alasan' => 'Antrean pengemasan pesanan sedang padat',
                'oleh'   => 'Admin Toko',
                'waktu'  => date('Y-m-d H:i:s', $now - 6 * 3600),
            ],
        ],
    ]);
}

function resetCleanSlaPolicy(): void {
    zcSaveSlaPolicy([
        'holiday' => [
            'enabled'    => false,
            'start_date' => '',
            'end_date'   => '',
            'reason'     => '',
            'updated_at' => '',
        ],
        'extensions' => [],
    ]);
}

$sqlFile = $presetMap[$presetNum]['path'];
if (!$sqlFile || !file_exists($sqlFile)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'File SQL preset tidak ditemukan.']);
    exit;
}

$t0 = microtime(true);
$sqlContent = file_get_contents($sqlFile);
if ($sqlContent === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Gagal membaca file SQL preset.']);
    exit;
}

// Kumpulkan daftar tabel & statement INSERT dari dump SQL
preg_match_all('/^CREATE TABLE `([^`]+)`/m', $sqlContent, $tblMatches);
$dumpTables = $tblMatches[1] ?? [];

$insertLines = [];
$lines = preg_split('/\r?\n/', $sqlContent);
foreach ($lines as $line) {
    if (strncmp($line, 'INSERT INTO ', 12) === 0) {
        $insertLines[] = $line;
    }
}

// Cek apakah seluruh tabel di dump sudah ada di database aktif (fast-path in-place DML)
$existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$existingMap = array_flip($existingTables);
$canFastSwap = !empty($dumpTables);
foreach ($dumpTables as $tbl) {
    if (!isset($existingMap[$tbl])) {
        $canFastSwap = false;
        break;
    }
}

if ($canFastSwap) {
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->exec('SET UNIQUE_CHECKS=0');
        $pdo->exec("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
        $pdo->beginTransaction();

        foreach ($dumpTables as $tbl) {
            $pdo->exec("DELETE FROM `{$tbl}`");
        }
        foreach ($insertLines as $insSql) {
            $pdo->exec($insSql);
        }

        $pdo->commit();
        $pdo->exec('SET UNIQUE_CHECKS=1');
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        if ($presetNum === 8) {
            refreshDemoRevisiTimestamps($pdo);
        } else {
            resetCleanSlaPolicy();
        }

        echo json_encode([
            'ok'     => true,
            'mode'   => 'fast_pdo',
            'preset' => $presetNum,
            'key'    => $presetMap[$presetNum]['key'],
            'ms'     => round((microtime(true) - $t0) * 1000),
        ]);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $pdo->exec('SET UNIQUE_CHECKS=1');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $ignored) {}
        // Lanjut ke fallback mysql.exe di bawah jika ada ketidaksesuaian skema
    }
}

// Fallback penuh via mysql.exe (misal jika tabel belum terbentuk)
$mysqlPath = 'C:\\xampp\\mysql\\bin\\mysql.exe';
if (!file_exists($mysqlPath)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Gagal fast-swap dan mysql.exe tidak ditemukan.']);
    exit;
}

$dbName  = defined('DB_NAME') ? DB_NAME : 'db_inventory';
$dbUser  = defined('DB_USER') ? DB_USER : 'root';
$passArg = (defined('DB_PASS') && DB_PASS !== '') ? '-p"' . DB_PASS . '"' : '';
$escaped = str_replace('\\', '/', realpath($sqlFile));

$out = [];
$ret = 0;
exec("\"$mysqlPath\" -u $dbUser $passArg $dbName -e \"source $escaped\" 2>&1", $out, $ret);

if ($ret !== 0) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => implode("\n", $out)]);
    exit;
}

if ($presetNum === 8) {
    refreshDemoRevisiTimestamps($pdo);
} else {
    resetCleanSlaPolicy();
}

echo json_encode([
    'ok'     => true,
    'mode'   => 'mysql_cli',
    'preset' => $presetNum,
    'key'    => $presetMap[$presetNum]['key'],
    'ms'     => round((microtime(true) - $t0) * 1000),
]);
