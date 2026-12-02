<?php
/**
 * Filter Formasi SSCASN - perantara data untuk hosting PHP (pengganti server.py).
 *
 *   api.php?a=events                      daftar event seleksi
 *   api.php?a=formasi&event=<uuid>        formasi satu event (JSON ter-gzip)
 *   api.php?a=formasi&event=<uuid>&refresh=1   minta ambil ulang dari SSCASN
 *
 * Data disimpan di folder data/. Bila pengambilan dari SSCASN gagal (mis. server
 * hosting diblokir atau kehabisan waktu), salinan terakhir di data/ tetap dipakai.
 */
error_reporting(0);
@ini_set('display_errors', '0');
@ini_set('zlib.output_compression', '0');
@set_time_limit(600);
@ignore_user_abort(true);

const API_BASE     = 'https://api-rekrutmen.bkn.go.id/portal/api';
const MAX_AGE      = 21600;  // detik (6 jam): setelah ini data dicoba diperbarui otomatis
const MIN_REFRESH  = 900;    // detik: tombol "Perbarui data" diabaikan bila data lebih baru dari ini
const EVENTS_AGE   = 900;
const COLS = ['instansi', 'jenis_pengadaan', 'nama_jabatan', 'nama_pendidikan', 'lokasi_formasi',
              'jenis_formasi', 'usia_min', 'usia_max', 'jumlah', 'penghasilan_min', 'penghasilan_max'];

$DATA = __DIR__ . '/data';
if (!is_dir($DATA)) { @mkdir($DATA, 0755, true); }

function send_json($code, $obj) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function send_gz($path, $warn = null) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Encoding: gzip');
    header('Cache-Control: no-store');
    header('Content-Length: ' . filesize($path));
    if ($warn) { header('X-Peringatan: ' . rawurlencode($warn)); }
    readfile($path);
    exit;
}

/** Unduh $url ke file $dest (tanpa memuat seluruh isi ke memori). Mengembalikan null bila sukses, atau pesan galat. */
function download($url, $dest, $timeout) {
    $headers = ['Origin: https://sscasn.bkn.go.id', 'Referer: https://sscasn.bkn.go.id/', 'Accept: application/json'];
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
    $fh = @fopen($dest, 'wb');
    if (!$fh) { return 'folder data/ tidak bisa ditulis'; }
    $err = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => $ua, CURLOPT_ENCODING => '',
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($ok === false) { $err = 'koneksi gagal: ' . curl_error($ch); }
        elseif ($code !== 200) { $err = 'SSCASN menjawab HTTP ' . $code; }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => $timeout,
            'header' => implode("\r\n", $headers) . "\r\nUser-Agent: $ua\r\n"]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if (!$in) { $err = 'koneksi gagal'; }
        else { stream_copy_to_stream($in, $fh); fclose($in); }
    }
    fclose($fh);
    if ($err) { @unlink($dest); }
    return $err;
}

/**
 * Baca JSON mentah SSCASN (bisa ~55 MB) sepotong demi sepotong, ambil hanya kolom yang
 * dipakai, dan tulis hasilnya langsung ke file gzip. Memori yang dipakai tetap kecil.
 * Bentuk JSON mentah: {"status":200,"error":false,...,"data":[ {...}, {...} ]}
 */
function slim_to_gz($src, $dest, $eventId) {
    $in = @fopen($src, 'rb');
    $gz = @gzopen($dest, 'wb6');
    if (!$in || !$gz) { return 'file sementara tidak bisa dibuka'; }
    $head = fread($in, 400);
    if (!preg_match('/"error"\s*:\s*false/', $head) || strpos($head, '"data"') === false) {
        fclose($in); gzclose($gz);
        return 'respons SSCASN tidak sesuai format';
    }
    rewind($in);
    gzwrite($gz, '{"event_id":' . json_encode($eventId) . ',"fetched_at":' . (int) round(microtime(true) * 1000)
        . ',"cols":' . json_encode(COLS) . ',"rows":[');

    $depth = 0; $inStr = false; $esc = false; $cap = false; $buf = ''; $count = 0;
    while (!feof($in)) {
        $chunk = fread($in, 1048576);
        if ($chunk === false || $chunk === '') { break; }
        $n = strlen($chunk); $i = 0; $seg = 0;
        while ($i < $n) {
            if ($inStr) {
                if ($esc) { $esc = false; $i++; continue; }
                $i += strcspn($chunk, "\"\\", $i);
                if ($i >= $n) { break; }
                if ($chunk[$i] === '\\') { $esc = true; } else { $inStr = false; }
                $i++;
                continue;
            }
            $i += strcspn($chunk, '"{}[]', $i);
            if ($i >= $n) { break; }
            $c = $chunk[$i];
            if ($c === '"') {
                $inStr = true;
            } elseif ($c === '{' || $c === '[') {
                if ($depth === 2 && $c === '{') { $cap = true; $seg = $i; $buf = ''; }   // awal satu formasi
                $depth++;
            } else {
                $depth--;
                if ($cap && $depth === 2) {                                             // akhir satu formasi
                    $buf .= substr($chunk, $seg, $i - $seg + 1);
                    $cap = false;
                    $o = json_decode($buf, true);
                    $buf = '';
                    if (is_array($o)) {
                        $row = [];
                        foreach (COLS as $k) { $row[] = isset($o[$k]) ? $o[$k] : null; }
                        gzwrite($gz, ($count ? ',' : '') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        $count++;
                    }
                }
            }
            $i++;
        }
        if ($cap) { $buf .= substr($chunk, $seg); }   // formasi terpotong di batas potongan: sambung di potongan berikutnya
    }
    gzwrite($gz, ']}');
    gzclose($gz); fclose($in);
    if ($depth !== 0 || $count === 0) { @unlink($dest); return 'data SSCASN kosong atau terpotong'; }
    return null;
}

$action = isset($_GET['a']) ? $_GET['a'] : '';

if ($action === 'events') {
    $path = $DATA . '/events.json';
    if (!is_file($path) || time() - filemtime($path) > EVENTS_AGE) {
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (download(API_BASE . '/event', $tmp, 40) === null) {
            $body = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) @file_get_contents($tmp)), true);
            @unlink($tmp);
            if (is_array($body) && isset($body['error']) && $body['error'] === false && isset($body['data']) && is_array($body['data'])) {
                $list = [];
                foreach ($body['data'] as $e) {
                    if (!empty($e['event_id']) && !empty($e['nama_event'])) {
                        $list[] = ['event_id' => $e['event_id'], 'nama_event' => $e['nama_event']];
                    }
                }
                if ($list) { @file_put_contents($path, json_encode($list, JSON_UNESCAPED_UNICODE), LOCK_EX); }
            }
        }
    }
    $list = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($list) || !$list) { send_json(502, ['error' => true, 'message' => 'Daftar event tidak bisa diambil dari SSCASN.']); }
    send_json(200, ['error' => false, 'data' => $list]);
}

if ($action === 'formasi') {
    $id = strtolower(isset($_GET['event']) ? (string) $_GET['event'] : '');
    if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id)) {
        send_json(400, ['error' => true, 'message' => 'event tidak valid']);
    }
    $path = $DATA . '/formasi_' . $id . '.json.gz';
    $exists = is_file($path);
    $age = $exists ? time() - filemtime($path) : PHP_INT_MAX;
    $wantRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
    if ($exists && ($age < MIN_REFRESH || (!$wantRefresh && $age < MAX_AGE))) { send_gz($path); }

    // Hanya satu proses yang mengunduh; permintaan lain memakai salinan yang ada.
    $lock = @fopen($DATA . '/formasi_' . $id . '.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($exists) { send_gz($path); }
        flock($lock, LOCK_EX);                       // belum ada salinan: tunggu proses lain selesai
        clearstatcache();
        if (is_file($path)) { flock($lock, LOCK_UN); send_gz($path); }
    }
    $raw = $path . '.raw';
    $tmp = $path . '.tmp';
    $err = download(API_BASE . '/spf/' . $id, $raw, 300);
    if ($err === null) { $err = slim_to_gz($raw, $tmp, $id); }
    @unlink($raw);
    if ($err === null && !@rename($tmp, $path)) { $err = 'gagal menyimpan data'; }
    @unlink($tmp);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    clearstatcache();
    if ($err === null) { send_gz($path); }
    if (is_file($path)) { send_gz($path, 'Gagal memperbarui dari SSCASN (' . $err . '). Menampilkan data tersimpan.'); }
    send_json(502, ['error' => true, 'message' => 'Gagal mengambil data dari SSCASN: ' . $err]);
}

send_json(404, ['error' => true, 'message' => 'tidak ditemukan']);
