/**
 * bluetoothPrinter.js
 * Shared Web Bluetooth ESC/POS printer module for Biestro POS.
 * Auto-reconnects on page load using navigator.bluetooth.getDevices()
 */

// ──────────────────────────────────────────────
// ESC/POS Builder
// ──────────────────────────────────────────────
const ESC = 0x1B, GS = 0x1D, LF = 0x0A;

// Paper width (mm) -> characters per line in Font A.
// Stored per-device in localStorage because each cashier PC/tablet may use a different printer.
const PAPER_COLUMNS = { '58': 32, '80': 48 };
const PAPER_SIZE_KEY = 'printerPaperSize';

function getPaperSize() {
    try {
        const v = localStorage.getItem(PAPER_SIZE_KEY);
        if (PAPER_COLUMNS[v]) return v;
    } catch (_) {}
    return '58';
}

function setPaperSize(size) {
    if (!PAPER_COLUMNS[size]) return;
    try { localStorage.setItem(PAPER_SIZE_KEY, size); } catch (_) {}
    document.dispatchEvent(new CustomEvent('printerPaperSizeChanged', { detail: { size } }));
}

// ──────────────────────────────────────────────
// Jenis printer PER PERANGKAT (localStorage), bukan per user: printer menempel
// ke tablet/komputernya, jadi ganti kasir tidak perlu mengatur ulang.
//   'bridge' → komputer Windows, lewat Print Bridge
//   'rawbt'  → tablet Android, lewat aplikasi RawBT (printer Bluetooth).
//              Web Bluetooth tidak dipakai karena butuh HTTPS.
// ──────────────────────────────────────────────
const PRINTER_TYPE_KEY = 'printerType';
const RAWBT_READY_KEY = 'printerRawbtReady'; // diisi setelah tes cetak berhasil
const RAWBT_PACKAGE = 'ru.a402d.rawbtprinter';
const RAWBT_STORE_URL = `https://play.google.com/store/apps/details?id=${RAWBT_PACKAGE}`;

function isAndroidDevice() {
    const ua = navigator.userAgent || '';
    // Chrome tablet dalam mode "Situs desktop" mengaku sebagai Linux biasa.
    return /Android/i.test(ua) || (/X11; Linux/i.test(ua) && navigator.maxTouchPoints > 0);
}

function getPrinterType() {
    try {
        const v = localStorage.getItem(PRINTER_TYPE_KEY);
        if (v === 'bridge' || v === 'rawbt') return v;
    } catch (_) {}
    return isAndroidDevice() ? 'rawbt' : 'bridge';
}

function isRawbtReady() {
    try { return localStorage.getItem(RAWBT_READY_KEY) === '1'; } catch (_) { return false; }
}

// SweetAlert dengan gaya tombol yang sama seperti halaman kasir lainnya
function printerDialog(options) {
    return Swal.fire({
        buttonsStyling: false,
        customClass: {
            confirmButton: 'btn btn-primary waves-effect waves-light me-2',
            cancelButton: 'btn btn-outline-secondary',
            denyButton: 'd-none',
        },
        ...options,
    });
}

class EscPos {
    constructor(cols = PAPER_COLUMNS[getPaperSize()]) { this.buffer = []; this.cols = cols; }
    init()               { this.buffer.push(ESC, 0x40); return this; }
    lf(n = 1)            { for (let i = 0; i < n; i++) this.buffer.push(LF); return this; }
    cut()                { this.buffer.push(GS, 0x56, 0x41, 0x05); return this; }
    align(a)             { this.buffer.push(ESC, 0x61, a); return this; }
    bold(on)             { this.buffer.push(ESC, 0x45, on ? 1 : 0); return this; }
    doubleWidth(on)      { this.buffer.push(ESC, 0x21, on ? 0x20 : 0x00); return this; }
    doubleSize(on)       { this.buffer.push(GS, 0x21, on ? 0x11 : 0x00); return this; }

    text(str) {
        // Support both real newlines and escaped \n (e.g. from DB settings)
        const lines = String(str).split(/\\n|\n/);
        lines.forEach((line, idx) => {
            const bytes = new TextEncoder().encode(line);
            bytes.forEach(b => this.buffer.push(b));
            if (idx < lines.length - 1) this.buffer.push(LF);
        });
        return this;
    }
    textLine(str)        { return this.text(str).lf(); }
    // Print multi-line string (splits on \n) with LF after each line
    textLines(str) {
        String(str).split(/\\n|\n/).forEach(line => this.textLine(line));
        return this;
    }
    dashedLine(ch = '-', len = this.cols) { return this.textLine(ch.repeat(len)); }

    // Print a QR code (ESC/POS GS ( k command set, model 2)
    // size: module dot size, 1-16 (printer-dependent). 8 fits comfortably on
    // 58mm/80mm paper while being noticeably easier to scan than the old 5.
    qr(content, size = 8) {
        const data = new TextEncoder().encode(String(content));
        const storeLen = data.length + 3;
        const pL = storeLen & 0xFF;
        const pH = (storeLen >> 8) & 0xFF;

        this.buffer.push(GS, 0x28, 0x6B, 0x04, 0x00, 0x31, 0x41, 0x32, 0x00); // model 2
        this.buffer.push(GS, 0x28, 0x6B, 0x03, 0x00, 0x31, 0x43, size); // module size
        this.buffer.push(GS, 0x28, 0x6B, 0x03, 0x00, 0x31, 0x45, 48); // EC level L
        this.buffer.push(GS, 0x28, 0x6B, pL, pH, 0x31, 0x50, 0x30); // store data
        data.forEach(b => this.buffer.push(b));
        this.buffer.push(GS, 0x28, 0x6B, 0x03, 0x00, 0x31, 0x51, 0x30); // print
        return this;
    }

    itemRow(name, qty, price, subtotal) {
        const rp = n => 'Rp.' + Number(n).toLocaleString('id-ID');
        this.textLine(String(name).substring(0, this.cols - 2));
        const left = `  ${qty} x ${rp(price)}`;
        const right = rp(subtotal);
        const space = ' '.repeat(Math.max(0, this.cols - left.length - right.length));
        return this.textLine(left + space + right);
    }

    summaryRow(label, value) {
        const rp = n => 'Rp.' + Number(n).toLocaleString('id-ID');
        const v = rp(value);
        const space = ' '.repeat(Math.max(0, this.cols - label.length - v.length));
        return this.textLine(label + space + v);
    }

    getBytes() { return new Uint8Array(this.buffer); }
}

// ──────────────────────────────────────────────
// BLE UUIDs (common thermal printer profiles)
// ──────────────────────────────────────────────
const BLE_SERVICE_UUIDS = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
];
const BLE_CHAR_UUIDS = [
    '00002af1-0000-1000-8000-00805f9b34fb',
    'bef8d6c9-9c21-4c9e-b632-bd58c1009f9f',
    '49535343-8841-43f4-a8d4-ecbe34729bb3',
];

// ──────────────────────────────────────────────
// Global state
// ──────────────────────────────────────────────
window.BTPrinter = {
    device: null,
    characteristic: null,
    isConnected: false,
    deviceName: '',

    getPaperSize,
    setPaperSize,
    getPrinterType,

    // ── Internal: establish GATT connection to a device ──────
    async _connectDevice(device, logFn) {
        const log = logFn || (() => {});

        device.removeEventListener('gattserverdisconnected', this._disconnectHandler);
        this._disconnectHandler = () => this._onDisconnected(logFn);
        device.addEventListener('gattserverdisconnected', this._disconnectHandler);

        const server = await device.gatt.connect();

        // find service
        let service = null;
        for (const uuid of BLE_SERVICE_UUIDS) {
            try { service = await server.getPrimaryService(uuid); break; }
            catch (_) {}
        }
        if (!service) {
            const svcs = await server.getPrimaryServices();
            if (svcs.length) {
                service = svcs[0];
                log(`⚠️ Service: ${service.uuid}`, 'warn');
            } else throw new Error('Tidak ada BLE service ditemukan.');
        }

        // find writable characteristic
        this.characteristic = null;
        for (const uuid of BLE_CHAR_UUIDS) {
            try { this.characteristic = await service.getCharacteristic(uuid); break; }
            catch (_) {}
        }
        if (!this.characteristic) {
            const chars = await service.getCharacteristics();
            for (const c of chars) {
                if (c.properties.write || c.properties.writeWithoutResponse) {
                    this.characteristic = c;
                    log(`⚠️ Char: ${c.uuid}`, 'warn');
                    break;
                }
            }
        }
        if (!this.characteristic) throw new Error('Tidak ada writable characteristic.');

        this.device = device;
        this.isConnected = true;
        this.deviceName = device.name ?? 'Unknown';
        localStorage.setItem('btPrinterConnected', '1');
        localStorage.setItem('btPrinterName', this.deviceName);
        return true;
    },

    // ── Connect (manual scan — requires user gesture) ──────────
    async connect(logFn) {
        const log = logFn || (() => {});
        // Mode bridge/RawBT tidak punya popup scan Bluetooth di browser
        if (window.PRINT_MODE === 'bridge') return await this.connectOrReconnect(logFn);
        if (!navigator.bluetooth) {
            log('❌ Web Bluetooth tidak didukung. Gunakan Chrome/Edge.', 'error');
            return false;
        }
        try {
            log('🔍 Scanning BLE devices...', 'info');
            const device = await navigator.bluetooth.requestDevice({
                acceptAllDevices: true,
                optionalServices: BLE_SERVICE_UUIDS,
            });
            log(`✅ Device ditemukan: <b>${device.name ?? '(no name)'}</b>`, 'info');
            await this._connectDevice(device, logFn);
            log(`🖨️ Printer siap: <b>${this.deviceName}</b>`, 'info');
            document.dispatchEvent(new CustomEvent('btPrinterConnected'));
            return true;
        } catch (err) {
            if (err.name !== 'NotFoundError') {
                log(`❌ Connect gagal: ${err.message}`, 'error');
            } else {
                log('ℹ️ Dibatalkan.', 'warn');
            }
            this.isConnected = false;
            return false;
        }
    },

    // ── Print Bridge mode: check the local HTTP bridge instead of BLE ──────
    // bridgeStatus: 'checking' | 'ok' | 'down'. Dipantau otomatis di background
    // (lihat startBridgeMonitor) supaya kasir tidak perlu connect manual
    // setiap kali halaman di-reload.
    bridgeStatus: 'checking',
    _lastBridgeOk: 0,
    _bridgeCheckPromise: null,

    _setBridgeStatus(status) {
        const changed = this.bridgeStatus !== status;
        this.bridgeStatus = status;
        this.isConnected = status === 'ok';
        this.deviceName = status === 'ok' ? 'Print Bridge' : '';
        if (status === 'ok') this._lastBridgeOk = Date.now();
        if (changed || status === 'ok') {
            document.dispatchEvent(new CustomEvent(status === 'ok' ? 'btPrinterConnected' : 'btPrinterDisconnected'));
        }
    },

    // Satu kali cek /health. Timeout cukup longgar: di Windows, bridge melakukan
    // lookup daftar printer saat /health sehingga respons pertama bisa lambat.
    async _bridgePing(timeoutMs = 5000) {
        const baseUrl = window.PRINT_BRIDGE_URL || 'http://127.0.0.1:9100';
        const res = await fetch(`${baseUrl}/health`, { cache: 'no-store', signal: AbortSignal.timeout(timeoutMs) });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        return true;
    },

    async _bridgeHealthCheck(logFn, maxAttempts = 3) {
        const log = logFn || (() => {});
        const baseUrl = window.PRINT_BRIDGE_URL || 'http://127.0.0.1:9100';

        if (getPrinterType() === 'rawbt') {
            const ready = isRawbtReady();
            this._setBridgeStatus(ready ? 'ok' : 'down');
            return ready;
        }

        // Gabungkan pengecekan yang berjalan bersamaan (monitor + klik cetak)
        if (this._bridgeCheckPromise) return this._bridgeCheckPromise;

        this._bridgeCheckPromise = (async () => {
            if (this.bridgeStatus !== 'ok') this._setBridgeStatus('checking');
            for (let attempt = 1; attempt <= maxAttempts; attempt++) {
                try {
                    if (attempt > 1) await new Promise(r => setTimeout(r, 500 * (attempt - 1)));
                    await this._bridgePing();
                    this._setBridgeStatus('ok');
                    log('🖨️ Print Bridge terdeteksi.', 'info');
                    return true;
                } catch (_) {}
            }
            this._setBridgeStatus('down');
            throw new Error(`Print Bridge tidak terdeteksi di ${baseUrl}. Pastikan aplikasi Print Bridge (run.bat) sedang berjalan di komputer ini.`);
        })();

        try {
            return await this._bridgeCheckPromise;
        } finally {
            this._bridgeCheckPromise = null;
        }
    },

    // Teks status untuk tombol printer di halaman (mode bridge)
    bridgeLabel() {
        if (getPrinterType() === 'rawbt') return isRawbtReady() ? 'Printer Bluetooth' : 'Atur Printer';
        return { ok: 'Printer Siap', checking: 'Mengecek printer...', down: 'Bridge Tidak Aktif' }[this.bridgeStatus] || 'Mengecek printer...';
    },

    // Pantau bridge otomatis: cek saat halaman dibuka, berkala, dan saat tab
    // kembali aktif / jaringan kembali. Dipanggil otomatis di mode bridge.
    _bridgeMonitorStarted: false,
    startBridgeMonitor(intervalMs = 15000) {
        if (this._bridgeMonitorStarted) return;
        this._bridgeMonitorStarted = true;

        const check = () => this._bridgeHealthCheck(null, 2).catch(() => {});
        check();
        setInterval(() => {
            if (document.visibilityState === 'visible') check();
        }, intervalMs);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') check();
        });
        window.addEventListener('focus', check);
        window.addEventListener('online', check);
    },

    async _sendViaBridge(bytes, logFn) {
        const log = logFn || (() => {});
        if (getPrinterType() === 'rawbt') return await this._sendViaRawbt(bytes);

        const baseUrl = window.PRINT_BRIDGE_URL || 'http://127.0.0.1:9100';
        try {
            const res = await fetch(`${baseUrl}/print`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/octet-stream' },
                body: bytes,
            });
            if (!res.ok) {
                // Bridge hidup tapi printer bermasalah (mis. printer tidak ditemukan)
                this._setBridgeStatus('ok');
                const errBody = await res.json().catch(() => null);
                throw new Error(errBody?.message || `Print Bridge gagal (HTTP ${res.status})`);
            }
            this._setBridgeStatus('ok');
            return true;
        } catch (e) {
            // Gagal terhubung sama sekali → tandai bridge mati, monitor akan
            // mendeteksi otomatis begitu bridge jalan lagi.
            if (e instanceof TypeError) {
                this._setBridgeStatus('down');
                e = new Error(`Print Bridge tidak terdeteksi di ${baseUrl}. Pastikan aplikasi Print Bridge (run.bat) sedang berjalan di komputer ini.`);
            }
            log(`❌ Print via bridge gagal: ${e.message}`, 'error');
            throw e;
        }
    },

    // ── RawBT (tablet Android) ───────────────────────────────────
    // Byte ESC/POS dititipkan ke aplikasi RawBT lewat intent Android. Browser
    // tidak menerima balasan apa pun, jadi yang bisa dideteksi hanya apakah
    // aplikasinya terbuka. Kalau tidak terdeteksi, kasir yang ditanya.
    async _sendViaRawbt(bytes) {
        let bin = '';
        for (let i = 0; i < bytes.length; i += 8192) {
            bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
        }
        const opened = await this._openRawbt(
            `intent:base64,${btoa(bin)}#Intent;scheme=rawbt;package=${RAWBT_PACKAGE};end;`
        );
        if (opened) return true;

        const answer = await printerDialog({
            icon: 'question',
            title: 'Apakah kertasnya keluar?',
            text: 'Aplikasi RawBT tidak terdeteksi terbuka.',
            showCancelButton: true,
            confirmButtonText: 'Ya, keluar',
            cancelButtonText: 'Tidak keluar',
            allowOutsideClick: false,
        });
        if (answer.isConfirmed) return true;
        throw new Error('Belum tercetak. Pastikan printer menyala dan RawBT terpasang, lalu coba lagi.');
    },

    // true jika halaman sempat kehilangan fokus (RawBT terbuka). Menunggu sampai
    // halaman aktif lagi, supaya submit/navigasi berikutnya tidak membatalkannya.
    _openRawbt(url) {
        return new Promise(resolve => {
            const active = () => document.visibilityState === 'visible' && document.hasFocus();
            let opened = false;
            const onLeave = () => { opened = true; };
            const onVisibility = () => { if (document.visibilityState === 'hidden') opened = true; };
            window.addEventListener('blur', onLeave);
            document.addEventListener('visibilitychange', onVisibility);

            const startedAt = Date.now();
            const timer = setInterval(() => {
                const elapsed = Date.now() - startedAt;
                if (opened ? (active() || elapsed > 8000) : elapsed > 2500) {
                    clearInterval(timer);
                    window.removeEventListener('blur', onLeave);
                    document.removeEventListener('visibilitychange', onVisibility);
                    resolve(opened);
                }
            }, 200);

            this._launch(url);
        });
    },

    _launch(url) { window.location.href = url; },

    buildTestPage() {
        const esc = new EscPos().init().lf();
        esc.align(1).bold(true).textLine('TES PRINTER').bold(false);
        esc.textLine(`Kertas ${getPaperSize()} mm`).dashedLine();
        esc.textLine('Garis di atas harus pas satu baris').lf();
        esc.qr('TES-PRINTER');
        esc.lf(4).cut();
        return esc.getBytes();
    },

    // ── Dialog Pengaturan Printer ────────────────────────────────
    // Return true jika printer perangkat ini siap dipakai.
    async openSetup() {
        const android = getPrinterType() === 'rawbt';
        const size = getPaperSize();
        const radio = (name, value, label, checked) => `
            <label class="d-flex align-items-center gap-2 border rounded p-2 mb-2" style="cursor:pointer">
                <input type="radio" class="form-check-input m-0" name="${name}" value="${value}" ${checked ? 'checked' : ''}>
                <span>${label}</span>
            </label>`;

        const result = await printerDialog({
            title: 'Pengaturan Printer',
            html: `<div class="text-start" style="font-size:14px">
                <p class="mb-3">Berlaku untuk perangkat ini saja, siapa pun kasirnya.</p>
                <div class="fw-bold mb-1">Perangkat</div>
                ${radio('psType', 'rawbt', 'Tablet Android, printer Bluetooth', android)}
                ${radio('psType', 'bridge', 'Komputer Windows, Print Bridge', !android)}
                <div class="fw-bold mb-1 mt-3">Ukuran kertas</div>
                <div class="d-flex gap-2">
                    ${radio('psSize', '58', '58 mm', size === '58')}
                    ${radio('psSize', '80', '80 mm', size === '80')}
                </div>
                <div id="psRawbtHelp" class="mt-2" style="${android ? '' : 'display:none'}">
                    <div class="fw-bold mb-1">Persiapan tablet, cukup sekali</div>
                    <ol class="ps-3 mb-0">
                        <li>Nyalakan printer, lalu sandingkan di Pengaturan Android &gt; Bluetooth.</li>
                        <li><a href="${RAWBT_STORE_URL}" target="_blank" rel="noopener">Pasang aplikasi RawBT</a>.</li>
                        <li>Buka RawBT, pilih koneksi Bluetooth dan printer tadi.</li>
                        <li>Kembali ke sini, ketuk <b>Tes Cetak</b>.</li>
                    </ol>
                </div>
            </div>`,
            showCancelButton: true,
            confirmButtonText: 'Tes Cetak',
            cancelButtonText: 'Tutup',
            didOpen: (el) => {
                el.querySelectorAll('input[name="psType"]').forEach(i => i.addEventListener('change', () => {
                    el.querySelector('#psRawbtHelp').style.display = i.value === 'rawbt' ? '' : 'none';
                }));
            },
            preConfirm: () => ({
                type: document.querySelector('input[name="psType"]:checked').value,
                size: document.querySelector('input[name="psSize"]:checked').value,
            }),
        });
        if (!result.isConfirmed) return getPrinterType() === 'rawbt' ? isRawbtReady() : this.bridgeStatus === 'ok';

        setPaperSize(result.value.size);
        localStorage.setItem(PRINTER_TYPE_KEY, result.value.type);
        localStorage.removeItem(RAWBT_READY_KEY);

        try {
            await this._sendViaBridge(this.buildTestPage());
        } catch (e) {
            this._setBridgeStatus('down');
            await printerDialog({ icon: 'error', title: 'Tes cetak gagal', text: e.message });
            return false;
        }
        if (result.value.type === 'bridge') {
            await Swal.fire({ icon: 'success', title: 'Printer siap', timer: 1200, showConfirmButton: false });
            return true;
        }

        const ok = await printerDialog({
            icon: 'question',
            title: 'Apakah kertas tesnya keluar?',
            showCancelButton: true,
            confirmButtonText: 'Ya, keluar',
            cancelButtonText: 'Tidak',
            allowOutsideClick: false,
        });
        if (ok.isConfirmed) localStorage.setItem(RAWBT_READY_KEY, '1');
        this._setBridgeStatus(ok.isConfirmed ? 'ok' : 'down');
        return ok.isConfirmed;
    },

    // ── Smart connect: silent if paired, popup ONLY if no device known ──
    // Call this before every print action.
    async connectOrReconnect(logFn) {
        const log = logFn || (() => {});

        if (window.PRINT_MODE === 'bridge' && getPrinterType() === 'rawbt') {
            // Belum pernah diatur di tablet ini → langsung buka panduannya
            if (isRawbtReady() || await this.openSetup()) {
                this._setBridgeStatus('ok');
                return true;
            }
            throw new Error('Printer di perangkat ini belum diatur. Buka menu titik tiga > Pengaturan Printer.');
        }

        if (window.PRINT_MODE === 'bridge') {
            // Baru saja terverifikasi oleh monitor → langsung cetak tanpa cek ulang
            if (this.bridgeStatus === 'ok' && Date.now() - this._lastBridgeOk < 30000) return true;
            return await this._bridgeHealthCheck(logFn);
        }

        // Already connected — nothing to do
        if (this.isConnected && this.characteristic) return true;

        // Try silent reconnect via previously paired/granted devices (no popup)
        if (navigator.bluetooth && typeof navigator.bluetooth.getDevices === 'function') {
            const devices = await navigator.bluetooth.getDevices();

            if (devices.length > 0) {
                const savedName = localStorage.getItem('btPrinterName') ?? '';
                const target = devices.find(d => d.name === savedName) ?? devices[0];

                // Retry up to 3 times — GATT can fail transiently after page reload
                // if the printer is not yet advertising. Exponential backoff: 0ms, 600ms, 1200ms
                const MAX_ATTEMPTS = 3;
                let lastErr;
                for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
                    try {
                        if (attempt > 1) {
                            const delay = (attempt - 1) * 600;
                            log(`⏳ Retry ${attempt}/${MAX_ATTEMPTS} (menunggu ${delay}ms)...`, 'info');
                            await new Promise(r => setTimeout(r, delay));
                        }
                        log(`🔄 Menghubungkan ke <b>${target.name ?? 'printer'}</b> (attempt ${attempt})...`, 'info');
                        await this._connectDevice(target, logFn);
                        log(`🖨️ Printer siap.`, 'info');
                        document.dispatchEvent(new CustomEvent('btPrinterConnected'));
                        return true;
                    } catch (e) {
                        lastErr = e;
                        log(`⚠️ Attempt ${attempt} gagal: ${e.message}`, 'warn');
                    }
                }

                // All retries exhausted — DO NOT open scan popup.
                // Propagate error to caller (print fn will show Swal).
                // User can click 'Connect Printer' button to retry manually.
                throw new Error(`Printer tidak bisa terhubung setelah ${MAX_ATTEMPTS}x percobaan. Coba klik Reconnect Printer.`);
            }
        }

        // No previously granted device — first time, must scan.
        log('🔍 Belum ada printer. Silakan pilih printer...', 'info');
        return await this.connect(logFn);
    },

    // Uses navigator.bluetooth.getDevices() — returns previously paired devices
    async autoReconnect(logFn) {
        const log = logFn || (() => {});

        if (window.PRINT_MODE === 'bridge') {
            this.startBridgeMonitor();
            return await this._bridgeHealthCheck(logFn).catch(() => false);
        }

        if (!localStorage.getItem('btPrinterConnected')) return false;
        if (!navigator.bluetooth) return false;

        // getDevices() is available in Chrome 85+ with Web Bluetooth flag / Chrome 89+ stable
        if (typeof navigator.bluetooth.getDevices !== 'function') {
            log('ℹ️ Auto-reconnect tidak didukung versi browser ini.', 'warn');
            return false;
        }

        try {
            const devices = await navigator.bluetooth.getDevices();
            if (!devices || devices.length === 0) {
                log('ℹ️ Tidak ada device Bluetooth yang dikenal.', 'warn');
                return false;
            }

            const savedName = localStorage.getItem('btPrinterName') ?? '';
            // Prefer the previously used printer by name, else first device
            const target = devices.find(d => d.name === savedName) ?? devices[0];

            log(`🔄 Auto-reconnect ke <b>${target.name ?? '(no name)'}</b>...`, 'info');
            await this._connectDevice(target, logFn);
            log(`🖨️ Printer reconnected: <b>${this.deviceName}</b>`, 'info');
            document.dispatchEvent(new CustomEvent('btPrinterConnected'));
            return true;
        } catch (err) {
            // Silently fail — user can manually reconnect
            log(`⚠️ Auto-reconnect gagal: ${err.message}`, 'warn');
            this.isConnected = false;
            return false;
        }
    },

    // ── Disconnect ───────────────────────────────────────────────
    disconnect() {
        if (this.device?.gatt?.connected) this.device.gatt.disconnect();
        this._onDisconnected();
    },

    _disconnectHandler: null,

    _onDisconnected(logFn) {
        this.characteristic = null;
        this.isConnected = false;
        this.deviceName = '';
        localStorage.removeItem('btPrinterConnected');
        localStorage.removeItem('btPrinterName');
        if (logFn) logFn('🔌 Printer disconnected.', 'warn');
        document.dispatchEvent(new CustomEvent('btPrinterDisconnected'));
    },

    // ── Send raw bytes ────────────────────────────────────────────
    async sendData(bytes, logFn) {
        const log = logFn || (() => {});

        if (window.PRINT_MODE === 'bridge') return await this._sendViaBridge(bytes, logFn);

        if (!this.characteristic) {
            log('❌ Printer belum terkoneksi!', 'error');
            throw new Error('Printer belum terkoneksi');
        }
        
        // Printer thermal POS Bluetooth BLE 4.0 seringkali memiliki limit MTU absolut 20 bytes per paket!
        // Jika browser/OS HP tidak otomatis memecah MTU, pengiriman > 20 bytes akan langsung "GATT operation failed".
        const CHUNK = 20;
        try {
            for (let i = 0; i < bytes.length; i += CHUNK) {
                const chunk = bytes.slice(i, i + CHUNK);
                if (this.characteristic.properties.write) {
                    // writeValue mengunggu balasan konfirmasi dari printer, ini paling stabil!
                    await this.characteristic.writeValue(chunk);
                } else if (this.characteristic.properties.writeWithoutResponse) {
                    await this.characteristic.writeValueWithoutResponse(chunk);
                    // writeValueWithoutResponse() selesai begitu OS menerima paket untuk dikirim,
                    // BUKAN begitu printer selesai mencetaknya ke buffer internalnya (biasanya kecil).
                    // 10ms tidak cukup untuk printer thermal murah (~9600bps ≈ 1ms/byte); paket yang
                    // datang lebih cepat dari printer bisa mencetaknya akan didrop diam-diam tanpa error.
                    await new Promise(r => setTimeout(r, 30));
                }
            }
            return true;
        } catch (e) {
            log(`❌ Send gagal: ${e.message}`, 'error');
            // WAJIB lempar (throw) error bawaan browser agar kelihatan aslinya
            throw new Error(`Koneksi Bluetooth terputus/gagal: ${e.message}`);
        }
    },

    // ── Print one ticket with retry + reconnect + cut settle delay ─
    // Used by batch "print all tickets" flows so a single dropped GATT
    // write doesn't abort the remaining tickets in the batch.
    async printTicketWithRetry(data, logFn, maxAttempts = 3) {
        const log = logFn || (() => {});
        for (let attempt = 1; attempt <= maxAttempts; attempt++) {
            try {
                if (attempt > 1) {
                    log(`⏳ Retry cetak tiket ${data.ticket_code ?? ''} (${attempt}/${maxAttempts})...`, 'warn');
                    // A failed GATT write often means the characteristic/connection
                    // dropped — try to recover it before retrying.
                    if (!this.isConnected || !this.characteristic) {
                        await this.connectOrReconnect(logFn);
                    }
                    await new Promise(r => setTimeout(r, 500 * attempt));
                }
                const bytes = this.buildTicket(data);
                await this.sendData(bytes, logFn);
                if (window.PRINT_MODE !== 'bridge') {
                    // Paper feed + guillotine cut is a real mechanical operation;
                    // give the BLE printer time to finish it before the next ticket's
                    // init bytes arrive, or it may drop/garble them. Not needed in
                    // bridge mode — the OS print spooler already queues jobs safely.
                    await new Promise(r => setTimeout(r, 700));
                }
                return true;
            } catch (e) {
                log(`⚠️ Gagal cetak tiket ${data.ticket_code ?? ''} (percobaan ${attempt}): ${e.message}`, 'warn');
            }
        }
        return false;
    },

    // ── Print MANY tickets as ONE combined print job (bridge mode only) ────
    // Each Windows print job has its own dispatch/init overhead at the
    // spooler; sending N tickets as N separate jobs is what made batch
    // printing slow. Each ticket still ends with its own cut() (built by
    // buildTicket), so they still come out as separate pieces of paper —
    // only the transport is batched, not the physical output.
    async printTicketsBatchViaBridge(ticketsData, logFn, maxAttempts = 2) {
        const log = logFn || (() => {});
        // Tanpa ulang otomatis di RawBT: Android menolak membuka aplikasi tanpa
        // sentuhan baru, dan tiket bisa tercetak dobel.
        if (getPrinterType() === 'rawbt') maxAttempts = 1;
        const parts = ticketsData.map(t => this.buildTicket(t));
        const totalLen = parts.reduce((sum, p) => sum + p.length, 0);
        const combined = new Uint8Array(totalLen);
        let offset = 0;
        for (const p of parts) {
            combined.set(p, offset);
            offset += p.length;
        }

        for (let attempt = 1; attempt <= maxAttempts; attempt++) {
            try {
                if (attempt > 1) {
                    log(`⏳ Retry cetak batch (${attempt}/${maxAttempts})...`, 'warn');
                    await new Promise(r => setTimeout(r, 500));
                }
                await this._sendViaBridge(combined, logFn);
                return ticketsData.map(t => t.id);
            } catch (e) {
                log(`⚠️ Gagal cetak batch (percobaan ${attempt}): ${e.message}`, 'warn');
            }
        }
        return [];
    },

    // ── Build receipt ESC/POS ─────────────────────────────────────
    buildReceipt(data) {
        const esc = new EscPos().init().lf(2);
        // Header (supports \n for multi-line, e.g. "BIESTRO\nINDONESIA")
        esc.align(1).bold(true).doubleWidth(true);
        esc.textLines(data.header ?? 'RECEIPT');
        esc.doubleWidth(false).bold(false);
        if (data.subheader) esc.textLines(data.subheader);
        esc.lf().textLine('RECEIPT').lf();
        if (data.code)         esc.align(0).textLine(`Kode : ${data.code}`);
        if (data.paid_at)      esc.textLine(`Tgl  : ${data.paid_at}`);
        if (data.payment_type) esc.textLine(`Bayar: ${data.payment_type.toUpperCase()}`);
        esc.dashedLine();
        esc.align(0);
        (data.items ?? []).forEach(it => esc.itemRow(it.name, it.qty, it.price, it.subtotal));
        esc.dashedLine('=').bold(true).summaryRow('TOTAL', data.total).bold(false).dashedLine('=');
        esc.lf().align(1);
        if (data.footer) esc.textLines(data.footer);
        esc.lf(4).cut();
        return esc.getBytes();
    },

    // ── Build ticket ESC/POS ──────────────────────────────────────
    buildTicket(data) {
        const esc = new EscPos().init().lf(2);

        // ── COPY label (cetak kembali) ──────────────
        if (data.is_copy) {
            esc.align(1).bold(true).textLine('*** CETAK KEMBALI ***').bold(false);
        }

        // Header (supports \n for multi-line)
        esc.align(1).bold(true).doubleWidth(true);
        esc.textLines(data.header ?? '');
        esc.doubleWidth(false).bold(false);
        if (data.subheader) esc.textLines(data.subheader);
        esc.lf().dashedLine();
        esc.align(1).doubleSize(true).bold(true).textLine(data.wahana_name ?? '').bold(false).doubleSize(false);
        esc.textLine('-------').textLine(data.wahana_key ?? '').textLine('-------');
        esc.lf();
        esc.align(0).textLine(data.ticket_code ?? '');
        if (data.created_at) esc.textLine(data.created_at);
        esc.lf().align(1);
        if (data.ticket_code) esc.qr(data.ticket_code);
        esc.align(0).lf().dashedLine();
        esc.align(1);
        if (data.footer) esc.textLines(data.footer);
        esc.lf(4).cut();
        return esc.getBytes();
    },

    // ── Build shift recap ESC/POS ─────────────────────────────────
    buildShiftRecap(d) {
        const rp = (v) => 'Rp ' + parseInt(v || 0).toLocaleString('id-ID');
        const esc = new EscPos().init().lf();

        esc.align(1).bold(true).doubleWidth(true).textLine('REKAP SHIFT').doubleWidth(false).bold(false);
        esc.dashedLine();
        esc.align(0);
        esc.textLine(`Kasir   : ${d.cashier}`);
        esc.textLine(`Counter : ${d.counter}`);
        esc.textLine(`Buka    : ${d.opened_at}`);
        esc.textLine(`Tutup   : ${d.closed_at}`);
        esc.dashedLine();
        esc.textLine(`Opening Balance : ${rp(d.opening_balance)}`);
        esc.textLine(`System Balance  : ${rp(d.system_balance)}`);
        esc.textLine(`Closing Balance : ${rp(d.closing_balance)}`);
        esc.textLine(`Difference      : ${rp(d.difference)}`);
        esc.textLine(`Status Balance  : ${d.status_balance}`);
        esc.dashedLine();
        esc.textLine(`Total Cash      : ${rp(d.total_cash)}`);
        esc.textLine(`Total Non-Cash  : ${rp(d.total_noncash)}`);
        esc.bold(true).textLine(`Grand Total     : ${rp(d.grand_total)}`).bold(false);

        if (d.by_method && Object.keys(d.by_method).length) {
            esc.dashedLine();
            esc.textLine('Non-Cash per Metode:');
            Object.entries(d.by_method).forEach(([k, v]) => esc.textLine(`  ${k || '-'} : ${rp(v)}`));
        }
        if (d.by_channel && Object.keys(d.by_channel).length) {
            esc.dashedLine();
            esc.textLine('Non-Cash per Channel:');
            Object.entries(d.by_channel).forEach(([k, v]) => esc.textLine(`  ${k || '-'} : ${rp(v)}`));
        }

        esc.dashedLine().align(1).textLine('- TERIMA KASIH -');
        esc.lf(4).cut();
        return esc.getBytes();
    },
};

// Pages should call window.BTPrinter.autoReconnect() explicitly
// after registering their 'btPrinterConnected' event listeners.

// Mode bridge: mulai pantau otomatis begitu halaman siap, tanpa perlu klik
// "Connect Printer". Halaman yang listen 'btPrinterConnected' / 'btPrinterDisconnected'
// akan ikut memperbarui tampilan tombolnya.
(function () {
    const start = () => {
        if (window.PRINT_MODE === 'bridge') window.BTPrinter.startBridgeMonitor();
    };
    if (document.readyState === 'complete') setTimeout(start, 0);
    else window.addEventListener('load', start);
})();
