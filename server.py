"""Filter Formasi SSCASN - server lokal (untuk dipakai di komputer sendiri).

Mengambil data formasi dari API portal SSCASN (yang hanya bisa diakses
dari domain sscasn.bkn.go.id), menyimpannya di folder data/, lalu
menyajikannya ke halaman index.html di http://127.0.0.1:8765

Jalankan:  python server.py   (atau klik dua kali Jalankan.bat)
Hanya memakai pustaka bawaan Python (tanpa pip install).

Catatan: di hosting PHP peran file ini digantikan oleh api.php, dengan
alamat dan format data yang sama (api.php?a=events / api.php?a=formasi).
"""
import gzip
import json
import os
import re
import sys
import threading
import time
import urllib.request
import webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, quote, urlparse

HOST = "127.0.0.1"
PORT = 8765
API = "https://api-rekrutmen.bkn.go.id/portal/api"
BASE_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_DIR = os.path.join(BASE_DIR, "data")
CACHE_MAX_AGE = 60 * 60  # detik; setelah ini data diambil ulang otomatis
UUID_RE = re.compile(r"^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$")

# Kolom yang dikirim ke halaman (persyaratan & jobdesc dibuang supaya ringan:
# data mentah event nasional ~55 MB, setelah dirampingkan < 1 MB terkompresi).
COLS = [
    "instansi", "jenis_pengadaan", "nama_jabatan", "nama_pendidikan",
    "lokasi_formasi", "jenis_formasi", "usia_min", "usia_max", "jumlah",
    "penghasilan_min", "penghasilan_max",
]

HEADERS = {
    "Origin": "https://sscasn.bkn.go.id",
    "Referer": "https://sscasn.bkn.go.id/",
    "Accept": "application/json",
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
                  "(KHTML, like Gecko) Chrome/130.0 Safari/537.36",
}

_locks = {}
_locks_guard = threading.Lock()
_events_cache = {"at": 0, "data": None}


def upstream(path, timeout=300):
    req = urllib.request.Request(API + path, headers=HEADERS)
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        body = json.loads(resp.read().decode("utf-8-sig"))
    if not isinstance(body, dict) or body.get("error") is not False \
            or not isinstance(body.get("data"), list):
        msg = body.get("message") if isinstance(body, dict) else None
        raise RuntimeError(msg or "Respons API SSCASN tidak sesuai format.")
    return body["data"]


def get_events():
    if _events_cache["data"] and time.time() - _events_cache["at"] < 900:
        return _events_cache["data"]
    path = os.path.join(DATA_DIR, "events.json")
    try:
        data = [{"event_id": e["event_id"], "nama_event": e["nama_event"]}
                for e in upstream("/event", timeout=60)
                if e.get("event_id") and e.get("nama_event")]
        with open(path, "w", encoding="utf-8") as f:
            json.dump(data, f, ensure_ascii=False)
    except Exception:
        if not os.path.exists(path):
            raise
        with open(path, encoding="utf-8") as f:  # pakai salinan terakhir
            data = json.load(f)
    _events_cache.update(at=time.time(), data=data)
    return data


def get_formasi(event_id, refresh):
    """Kembalikan (bytes gzip JSON, pesan_peringatan)."""
    path = os.path.join(DATA_DIR, "formasi_%s.json.gz" % event_id.lower())
    with _locks_guard:
        lock = _locks.setdefault(event_id, threading.Lock())
    with lock:
        exists = os.path.exists(path)
        fresh = exists and time.time() - os.path.getmtime(path) < CACHE_MAX_AGE
        if fresh and not refresh:
            with open(path, "rb") as f:
                return f.read(), None
        try:
            print("  mengunduh formasi event %s ..." % event_id, flush=True)
            rows = upstream("/spf/" + event_id)
            payload = {
                "event_id": event_id,
                "fetched_at": int(time.time() * 1000),
                "cols": COLS,
                "rows": [[r.get(c) for c in COLS] for r in rows],
            }
            raw = json.dumps(payload, ensure_ascii=False,
                             separators=(",", ":")).encode("utf-8")
            blob = gzip.compress(raw, 6)
            tmp = path + ".tmp"
            with open(tmp, "wb") as f:
                f.write(blob)
            os.replace(tmp, path)
            print("  selesai: %d formasi" % len(rows), flush=True)
            return blob, None
        except Exception as exc:
            if not exists:
                raise
            with open(path, "rb") as f:
                return f.read(), "Gagal memperbarui dari SSCASN (%s). " \
                                 "Menampilkan data tersimpan." % exc


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt, *args):
        pass

    def _send(self, code, body, ctype, extra=None):
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        for k, v in (extra or {}).items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(body)

    def _json(self, code, obj):
        self._send(code, json.dumps(obj, ensure_ascii=False).encode("utf-8"),
                   "application/json; charset=utf-8")

    def do_GET(self):
        url = urlparse(self.path)
        qs = parse_qs(url.query)
        action = (qs.get("a") or [""])[0]
        try:
            if url.path in ("/", "/index.html"):
                with open(os.path.join(BASE_DIR, "index.html"), "rb") as f:
                    self._send(200, f.read(), "text/html; charset=utf-8")
            elif url.path == "/api.php" and action == "events":
                self._json(200, {"error": False, "data": get_events()})
            elif url.path == "/api.php" and action == "formasi":
                event_id = (qs.get("event") or [""])[0]
                if not UUID_RE.match(event_id):
                    self._json(400, {"error": True, "message": "event tidak valid"})
                    return
                blob, warn = get_formasi(event_id, (qs.get("refresh") or ["0"])[0] == "1")
                extra = {"Content-Encoding": "gzip"}
                if warn:
                    extra["X-Peringatan"] = quote(warn)
                self._send(200, blob, "application/json; charset=utf-8", extra)
            else:
                self._json(404, {"error": True, "message": "tidak ditemukan"})
        except (BrokenPipeError, ConnectionError):
            pass
        except Exception as exc:
            try:
                self._json(502, {"error": True, "message":
                                 "Gagal mengambil data dari SSCASN: %s" % exc})
            except Exception:
                pass


def update_all():
    """Mode `python server.py --update`: segarkan berkas di data/ lalu selesai.

    Dipakai oleh penerbitan otomatis situs statis (GitHub Actions). Bila SSCASN
    tidak bisa dihubungi, salinan lama dibiarkan apa adanya.
    """
    try:
        events = get_events()
    except Exception as exc:
        print("Daftar event gagal diambil: %s" % exc)
        return 1
    failed = 0
    for e in events:
        try:
            blob, warn = get_formasi(e["event_id"], True)
            print("%s: %d byte%s" % (e["nama_event"], len(blob), " | " + warn if warn else ""))
            failed += 1 if warn else 0
        except Exception as exc:
            print("%s: GAGAL (%s)" % (e["nama_event"], exc))
            failed += 1
    return 1 if failed else 0


def main():
    os.makedirs(DATA_DIR, exist_ok=True)
    if "--update" in sys.argv:
        sys.exit(update_all())
    try:
        server = ThreadingHTTPServer((HOST, PORT), Handler)
    except OSError as exc:
        print("Tidak bisa membuka port %d (%s)." % (PORT, exc))
        print("Kemungkinan aplikasi versi sebelumnya masih berjalan di jendela lain.")
        print("Tutup jendela itu dulu, lalu jalankan lagi.")
        sys.exit(1)
    server.daemon_threads = True
    url = "http://%s:%d/" % (HOST, PORT)
    print("Filter Formasi SSCASN berjalan di %s" % url)
    print("Biarkan jendela ini terbuka. Tekan Ctrl+C untuk berhenti.")
    if "--no-browser" not in sys.argv:
        threading.Timer(0.8, lambda: webbrowser.open(url)).start()
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        print("\nBerhenti.")


if __name__ == "__main__":
    main()
