<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/reminder-csv.php';
require_once __DIR__ . '/../lib/peserta-baru.php';

$crmTitle = 'Peserta Baru';

$pbCsvList = [];
$pbError = '';
try {
    $pbCsvList = crmReminderCsvList();
} catch (Throwable $e) {
    $pbError = $e->getMessage();
}

$pbFile = basename(trim((string)($_GET['csv_file'] ?? '')));
$pbKnown = array_map(static fn(array $i): string => (string)$i['file'], $pbCsvList);
if ($pbFile === '' || !in_array($pbFile, $pbKnown, true)) {
    $pbFile = $pbKnown[0] ?? '';
}

$pbEntries = [];
$pbStats = ['total_murid' => 0, 'total_kontak' => 0, 'tanpa_nomor' => 0, 'per_periode' => [], 'per_gender' => []];
if ($pbFile !== '' && $pbError === '') {
    try {
        $built = crmPbBuild(crmReminderCsvRead($pbFile, false));
        $pbEntries = $built['entries'];
        $pbStats = $built['stats'];
    } catch (Throwable $e) {
        $pbError = $e->getMessage();
    }
}

$pbDefaultMessage = "Assalamu'alaikum Bapak/Ibu {wali}, kami dari tim Jawwada. "
    . "Terima kasih sudah mendaftarkan {nama}. "
    . "Saat ini {nama} masih dalam antrean kelas dan kami sedang menyiapkan jadwal serta pengajar yang sesuai. "
    . "Boleh kami konfirmasi beberapa hal terlebih dahulu, ya?";

$pbCsrf = crmCsrfToken();
$pbPeriodeOptions = array_keys($pbStats['per_periode']);
sort($pbPeriodeOptions, SORT_NATURAL | SORT_FLAG_CASE);
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>

<section class="page-head">
    <span class="eyebrow">Peserta</span>
    <h1>Peserta Baru</h1>
    <p>Peserta dengan Kelas / Grup <strong>Antrean (Belum ada kelas)</strong>. Simpan kontak, lalu hubungi satu per satu.</p>
</section>

<?php if ($pbError !== ''): ?>
    <div class="crm-flash error"><i class="fa-solid fa-circle-exclamation"></i><span><?= $h($pbError) ?></span></div>
<?php endif; ?>

<?php if (!$pbCsvList): ?>
    <div class="pb-card pb-empty">
        <i class="fa-solid fa-file-csv"></i>
        <strong>Belum ada CSV di server</strong>
        <span>Unggah dulu CSV peserta lewat menu Reminder → Import CSV.</span>
        <a class="pb-btn pb-btn-primary" href="index.php?page=reminder-csv">Buka Import CSV</a>
    </div>
<?php else: ?>

<form method="get" action="index.php" class="pb-card pb-source">
    <input type="hidden" name="page" value="peserta-baru">
    <label for="pbCsv">Sumber CSV</label>
    <select id="pbCsv" name="csv_file" onchange="this.form.submit()">
        <?php foreach ($pbCsvList as $item): ?>
            <option value="<?= $h((string)$item['file']) ?>" <?= (string)$item['file'] === $pbFile ? 'selected' : '' ?>>
                <?= $h((string)($item['label'] ?? $item['file'])) ?> · <?= $h((string)($item['imported_at'] ?? '')) ?>
            </option>
        <?php endforeach; ?>
    </select>
</form>

<div class="pb-stats">
    <div class="pb-stat"><span>Total peserta baru</span><strong><?= (int)$pbStats['total_murid'] ?></strong></div>
    <div class="pb-stat"><span>Kontak (nomor WA)</span><strong><?= (int)$pbStats['total_kontak'] ?></strong></div>
    <div class="pb-stat"><span>Laki-laki</span><strong><?= (int)($pbStats['per_gender']['Laki-laki'] ?? 0) ?></strong></div>
    <div class="pb-stat"><span>Perempuan</span><strong><?= (int)($pbStats['per_gender']['Perempuan'] ?? 0) ?></strong></div>
</div>

<?php if ((int)($pbStats['per_gender']['Tidak diisi'] ?? 0) > 0 || (int)$pbStats['tanpa_nomor'] > 0): ?>
    <p class="pb-note">
        <?php if ((int)($pbStats['per_gender']['Tidak diisi'] ?? 0) > 0): ?>
            <?= (int)$pbStats['per_gender']['Tidak diisi'] ?> peserta jenis kelaminnya belum diisi.
        <?php endif; ?>
        <?php if ((int)$pbStats['tanpa_nomor'] > 0): ?>
            <?= (int)$pbStats['tanpa_nomor'] ?> kontak tanpa nomor WA yang valid (tidak bisa dipilih).
        <?php endif; ?>
    </p>
<?php endif; ?>

<?php if ($pbStats['per_periode']): ?>
<div class="pb-card">
    <h2>Total per Periode / Level</h2>
    <div class="pb-chips">
        <?php foreach ($pbStats['per_periode'] as $periode => $count): ?>
            <button type="button" class="pb-chip" data-periode-chip="<?= $h((string)$periode) ?>">
                <?= $h((string)$periode) ?> <b><?= (int)$count ?></b>
            </button>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="pb-card">
    <h2>Pesan</h2>
    <textarea id="pbMessage" class="pb-input" rows="5" placeholder="Tulis pesan..."><?= $h($pbDefaultMessage) ?></textarea>
    <small class="pb-help">Placeholder: <code>{nama}</code> nama peserta, <code>{wali}</code> nama wali (kalau kosong dipakai nama peserta).</small>
    <div class="pb-preview"><span>Preview</span><p id="pbPreview">-</p></div>

    <small class="pb-help">Pesan tersimpan otomatis di browser ini, jadi tinggal diedit kapan saja.</small>
</div>

<div class="pb-card">
    <div class="pb-toolbar">
        <input type="search" id="pbSearch" class="pb-input" placeholder="Cari nama / nomor..." autocomplete="off">
        <select id="pbPeriode" class="pb-input">
            <option value="">Semua Periode / Level</option>
            <?php foreach ($pbPeriodeOptions as $p): ?>
                <option value="<?= $h((string)$p) ?>"><?= $h((string)$p) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="pbGender" class="pb-input">
            <option value="">Semua jenis kelamin</option>
            <option value="Laki-laki">Laki-laki</option>
            <option value="Perempuan">Perempuan</option>
            <option value="Tidak diisi">Tidak diisi</option>
        </select>
    </div>

    <div class="pb-selbar">
        <label class="pb-check-all"><input type="checkbox" id="pbAll"> Pilih semua yang tampil</label>
        <span id="pbCounter" class="pb-counter">0 dipilih · 0 tampil</span>
    </div>

    <div class="pb-actions">
        <button type="button" class="pb-btn pb-btn-primary" id="pbSaveBtn" disabled><i class="fa-solid fa-address-book"></i> Simpan ke Google Kontak</button>
        <button type="button" class="pb-btn pb-btn-wa" id="pbChatBtn" disabled><i class="fa-brands fa-whatsapp"></i> Chat yang dipilih</button>
    </div>

    <div id="pbQueue" class="pb-queue" hidden>
        <div><small>Chat berikutnya</small><strong id="pbQueueName">-</strong><span id="pbQueueProgress"></span></div>
        <div class="pb-queue-btns">
            <button type="button" class="pb-btn pb-btn-wa" id="pbQueueOpen"><i class="fa-brands fa-whatsapp"></i> Buka chat</button>
            <button type="button" class="pb-btn" id="pbQueueSkip">Lewati</button>
            <button type="button" class="pb-btn" id="pbQueueStop">Stop</button>
        </div>
    </div>

    <div class="pb-list" id="pbList">
        <?php if (!$pbEntries): ?>
            <div class="pb-empty-inline">Tidak ada peserta berstatus Antrean di CSV ini.</div>
        <?php endif; ?>
        <?php foreach ($pbEntries as $e):
            $hasWa = $e['wa'] !== '';
            $periodeText = implode(', ', $e['periode']);
            $genderText = implode(', ', $e['gender']);
            $searchText = mb_strtolower($e['nama'] . ' ' . implode(' ', $e['wali']) . ' ' . $e['wa'] . ' ' . $e['wa_raw']);
        ?>
            <div class="pb-item <?= $hasWa ? '' : 'is-disabled' ?>"
                 data-key="<?= $h($e['key']) ?>"
                 data-wa="<?= $h($e['wa']) ?>"
                 data-nama="<?= $h($e['nama']) ?>"
                 data-wali="<?= $h($e['nama_wali']) ?>"
                 data-periode="<?= $h(implode('|', $e['periode'])) ?>"
                 data-gender="<?= $h(implode('|', $e['gender'])) ?>"
                 data-search="<?= $h($searchText) ?>">
                <input type="checkbox" class="pb-check" <?= $hasWa ? '' : 'disabled' ?> aria-label="Pilih <?= $h($e['nama']) ?>">
                <div class="pb-item-body">
                    <strong><?= $h($e['nama']) ?></strong>
                    <small><?= $h($periodeText) ?> · <?= $h($genderText) ?><?= $e['wali'] ? ' · wali ' . $h(implode(' & ', $e['wali'])) : '' ?></small>
                    <span class="pb-wa"><?= $hasWa ? $h($e['wa']) : 'Tanpa nomor WA valid' ?></span>
                    <span class="pb-badges" data-badges></span>
                </div>
                <?php if ($hasWa): ?>
                    <div class="pb-item-actions">
                        <button type="button" class="pb-icon" data-act="copy" title="Salin nomor" aria-label="Salin nomor"><i class="fa-regular fa-copy"></i></button>
                        <button type="button" class="pb-icon" data-act="save" title="Simpan kontak" aria-label="Simpan kontak"><i class="fa-solid fa-address-book"></i></button>
                        <button type="button" class="pb-icon pb-icon-wa" data-act="chat" title="Chat WhatsApp" aria-label="Chat WhatsApp"><i class="fa-brands fa-whatsapp"></i></button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div id="pbToasts" class="pb-toasts" aria-live="polite"></div>

<div id="pbModal" class="pb-modal" hidden>
    <div class="pb-modal-box" role="dialog" aria-modal="true" aria-labelledby="pbModalTitle">
        <div class="pb-modal-head">
            <div><small>Google Kontak</small><h3 id="pbModalTitle">Simpan kontak</h3></div>
            <button type="button" class="pb-modal-x" id="pbModalX" aria-label="Tutup">&times;</button>
        </div>
        <div class="pb-seg" id="pbSeg">
            <button type="button" data-mode="murid" class="active">Nama peserta</button>
            <button type="button" data-mode="wali">Nama wali</button>
        </div>
        <p class="pb-modal-hint" id="pbModalHint">Kontak akan disimpan dengan nama di bawah. Nama bisa diubah dulu.</p>
        <div class="pb-modal-list" id="pbModalList"></div>
        <div class="pb-modal-foot">
            <button type="button" class="pb-btn" id="pbModalCancel">Batal</button>
            <button type="button" class="pb-btn pb-btn-primary" id="pbModalSave"><i class="fa-solid fa-address-book"></i> <span>Simpan</span></button>
        </div>
    </div>
</div>

<script>
(() => {
    const CSRF = <?= json_encode($pbCsrf) ?>;
    const STORE = 'pb_state_' + <?= json_encode($pbFile) ?>;
    const MSG_KEY = 'pb_message_v1';
    const DEFAULT_MESSAGE = <?= json_encode($pbDefaultMessage, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

    const $ = id => document.getElementById(id);
    const items = [...document.querySelectorAll('.pb-item')];
    const msgEl = $('pbMessage'), previewEl = $('pbPreview');
    const searchEl = $('pbSearch'), periodeEl = $('pbPeriode'), genderEl = $('pbGender');
    const allEl = $('pbAll'), counterEl = $('pbCounter');
    const saveBtn = $('pbSaveBtn'), chatBtn = $('pbChatBtn');
    const queueBox = $('pbQueue');

    // ---- status tersimpan di browser (sudah disimpan / sudah dichat) ----
    let state = {};
    try { state = JSON.parse(localStorage.getItem(STORE) || '{}') || {}; } catch (_) { state = {}; }
    const persist = () => { try { localStorage.setItem(STORE, JSON.stringify(state)); } catch (_) {} };

    const renderBadges = item => {
        const s = state[item.dataset.key] || {};
        const box = item.querySelector('[data-badges]');
        box.innerHTML = '';
        const add = (text, cls) => {
            const b = document.createElement('em');
            b.className = 'pb-badge ' + cls;
            b.textContent = text;
            box.appendChild(b);
        };
        if (s.saved) add(s.saved, 'ok');
        if (s.error) add(s.error, 'err');
        if (s.chatted) add('Sudah dichat', 'wa');
    };
    const mark = (item, patch) => {
        const key = item.dataset.key;
        state[key] = Object.assign({}, state[key] || {}, patch);
        persist();
        renderBadges(item);
    };
    items.forEach(renderBadges);

    // ---- pesan ----
    const render = (tpl, item) => {
        const nama = item.dataset.nama || '';
        const wali = item.dataset.wali || nama;
        return tpl.replace(/[{\[]nama[}\]]/gi, () => nama).replace(/[{\[]wali[}\]]/gi, () => wali);
    };
    const firstSelectedOrVisible = () =>
        items.find(i => i.querySelector('.pb-check').checked) || items.find(i => !i.hidden && i.dataset.wa) || items[0];

    const updatePreview = () => {
        const item = firstSelectedOrVisible();
        previewEl.textContent = item ? render(msgEl.value, item) : '-';
    };
    try { msgEl.value = localStorage.getItem(MSG_KEY) || DEFAULT_MESSAGE; } catch (_) {}
    msgEl.addEventListener('input', () => {
        try { localStorage.setItem(MSG_KEY, msgEl.value); } catch (_) {}
        updatePreview();
    });
    // ---- filter ----
    const visible = () => items.filter(i => !i.hidden);
    const selected = () => items.filter(i => !i.hidden && i.querySelector('.pb-check').checked);

    const applyFilter = () => {
        const q = searchEl.value.trim().toLowerCase();
        const qDigits = q.replace(/\D+/g, '');
        const periode = periodeEl.value, gender = genderEl.value;
        items.forEach(i => {
            let ok = true;
            if (q) ok = i.dataset.search.includes(q) || (qDigits.length >= 3 && i.dataset.wa.includes(qDigits));
            if (ok && periode) ok = i.dataset.periode.split('|').includes(periode);
            if (ok && gender) ok = i.dataset.gender.split('|').includes(gender);
            i.hidden = !ok;
        });
        document.querySelectorAll('[data-periode-chip]').forEach(c =>
            c.classList.toggle('active', c.dataset.periodeChip === periode));
        sync();
    };
    [searchEl, periodeEl, genderEl].forEach(el => el.addEventListener('input', applyFilter));
    document.querySelectorAll('[data-periode-chip]').forEach(c => c.addEventListener('click', () => {
        periodeEl.value = periodeEl.value === c.dataset.periodeChip ? '' : c.dataset.periodeChip;
        applyFilter();
    }));

    // ---- pilihan ----
    const sync = () => {
        const vis = visible();
        const sel = selected();
        const selectable = vis.filter(i => i.dataset.wa);
        counterEl.textContent = sel.length + ' dipilih · ' + vis.length + ' tampil';
        allEl.checked = selectable.length > 0 && selectable.every(i => i.querySelector('.pb-check').checked);
        const busy = saveBtn.dataset.busy === '1';
        saveBtn.disabled = busy || sel.length === 0;
        chatBtn.disabled = sel.length === 0;
        updatePreview();
    };
    allEl.addEventListener('change', () => {
        visible().forEach(i => {
            if (i.dataset.wa) i.querySelector('.pb-check').checked = allEl.checked;
        });
        sync();
    });
    items.forEach(i => i.querySelector('.pb-check').addEventListener('change', sync));

    // ---- salin nomor ----
    const copyText = async text => {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
                return true;
            }
        } catch (_) {}
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.cssText = 'position:fixed;opacity:0;top:0;left:0';
        document.body.appendChild(ta);
        ta.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (_) {}
        ta.remove();
        return ok;
    };
    const flash = (btn, icon) => {
        const i = btn.querySelector('i');
        const old = i.className;
        i.className = icon;
        setTimeout(() => { i.className = old; }, 1300);
    };

    // ---- chat ----
    const chatUrl = item => 'https://wa.me/' + item.dataset.wa + '?text=' + encodeURIComponent(render(msgEl.value, item));
    const openChat = item => {
        const w = window.open(chatUrl(item), '_blank', 'noopener');
        if (!w) { toast('error', 'Pop-up diblokir browser. Izinkan pop-up untuk halaman ini.', 5200); return false; }
        mark(item, { chatted: true });
        toast('wa', 'Chat ' + item.dataset.nama + ' dibuka di WhatsApp.');
        return true;
    };

    // ---- notifikasi (toast) ----
    const toast = (type, text, ms) => {
        const icons = { success: 'fa-circle-check', error: 'fa-circle-exclamation', info: 'fa-circle-info', wa: 'fa-brands fa-whatsapp' };
        const el = document.createElement('div');
        el.className = 'pb-toast ' + type;
        const i = document.createElement('i');
        i.className = type === 'wa' ? icons.wa : 'fa-solid ' + (icons[type] || icons.info);
        const sp = document.createElement('span');
        sp.textContent = text;
        el.append(i, sp);
        $('pbToasts').appendChild(el);
        requestAnimationFrame(() => el.classList.add('show'));
        const close = () => { el.classList.remove('show'); setTimeout(() => el.remove(), 300); };
        el.addEventListener('click', close);
        setTimeout(close, ms || 3800);
    };

    // ---- simpan kontak (popup nama) ----
    const modal = $('pbModal'), modalList = $('pbModalList'), modalSave = $('pbModalSave');
    const modalCancel = $('pbModalCancel'), modalX = $('pbModalX'), modalHint = $('pbModalHint'), seg = $('pbSeg');
    let modalItems = [], modalMode = 'murid', saving = false;

    const defaultName = (item, mode) => (mode === 'wali' ? item.dataset.wali : item.dataset.nama) || item.dataset.nama;

    const buildModalRows = () => {
        modalList.innerHTML = '';
        modalItems.forEach(item => {
            const row = document.createElement('div');
            row.className = 'pb-mrow';
            const info = document.createElement('div');
            info.className = 'pb-mrow-info';
            const wa = document.createElement('small');
            wa.textContent = item.dataset.wa;
            const input = document.createElement('input');
            input.type = 'text';
            input.maxLength = 120;
            input.className = 'pb-input pb-mname';
            input.value = defaultName(item, modalMode);
            input.setAttribute('aria-label', 'Nama kontak untuk ' + item.dataset.wa);
            const res = document.createElement('div');
            res.className = 'pb-mres';
            info.append(wa, input, res);
            row.appendChild(info);
            row._item = item; row._input = input; row._res = res;
            modalList.appendChild(row);
        });
    };

    const openModal = list => {
        if (saving || !list.length) return;
        modalItems = list;
        modalMode = 'murid';
        seg.querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.mode === 'murid'));
        buildModalRows();
        modalHint.textContent = list.length === 1
            ? 'Kontak akan disimpan dengan nama di bawah. Nama bisa diubah dulu. Kalau nomor sudah ada di Google Kontak, namanya diganti.'
            : list.length + ' kontak akan disimpan dengan nama di bawah. Nama bisa diubah dulu. Kalau nomor sudah ada, namanya diganti.';
        modalSave.querySelector('span').textContent = 'Simpan ' + list.length + ' kontak';
        modalSave.disabled = false;
        finished = false;
        modalX.disabled = false;
        modalCancel.textContent = 'Batal';
        modalCancel.hidden = false;
        seg.hidden = false;
        modal.hidden = false;
        requestAnimationFrame(() => modal.classList.add('open'));
        const first = modalList.querySelector('input');
        if (first) first.focus();
    };
    const closeModal = () => {
        if (saving) return;
        modal.classList.remove('open');
        setTimeout(() => { modal.hidden = true; modalList.innerHTML = ''; }, 220);
    };
    modalCancel.addEventListener('click', closeModal);
    modalX.addEventListener('click', closeModal);
    modal.addEventListener('mousedown', ev => { if (ev.target === modal) closeModal(); });
    document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && !modal.hidden) closeModal(); });

    seg.addEventListener('click', ev => {
        const b = ev.target.closest('button[data-mode]');
        if (!b || saving) return;
        modalMode = b.dataset.mode;
        seg.querySelectorAll('button').forEach(x => x.classList.toggle('active', x === b));
        [...modalList.children].forEach(row => { row._input.value = defaultName(row._item, modalMode); });
    });

    const saveOne = async (item, name) => {
        const body = new URLSearchParams({ csrf: CSRF, wa: item.dataset.wa, name });
        let data;
        try {
            const res = await fetch('index.php?page=peserta-baru&ajax_action=save_contact', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body,
                cache: 'no-store'
            });
            const text = await res.text();
            try { data = JSON.parse(text); } catch (_) { data = { status: 'error', message: 'Respons server tidak valid (HTTP ' + res.status + ').' }; }
        } catch (err) {
            data = { status: 'error', message: 'Jaringan terputus.' };
        }
        if (data.status === 'success') {
            const label = data.result === 'created' ? 'Tersimpan' : (data.result === 'updated' ? 'Nama diperbarui' : 'Sudah ada');
            mark(item, { saved: label + ': ' + name, error: '' });
            return { ok: true, message: data.message };
        }
        mark(item, { error: 'Gagal simpan' });
        return { ok: false, message: data.message || 'Gagal.' };
    };

    let finished = false;
    modalSave.addEventListener('click', async () => {
        if (finished) { finished = false; closeModal(); return; }
        if (saving) return;
        const rows = [...modalList.children];
        if (rows.some(r => !r._input.value.trim())) {
            toast('error', 'Nama kontak tidak boleh kosong.');
            const empty = rows.find(r => !r._input.value.trim());
            empty._input.focus();
            return;
        }
        saving = true;
        saveBtn.dataset.busy = '1';
        modalSave.disabled = true;
        modalCancel.hidden = true;
        modalX.disabled = true;
        seg.hidden = true;
        rows.forEach(r => { r._input.disabled = true; r._res.className = 'pb-mres'; r._res.textContent = 'Menunggu...'; });

        let ok = 0, fail = 0, stop = false;
        for (let n = 0; n < rows.length; n++) {
            const r = rows[n];
            const name = r._input.value.trim();
            modalSave.querySelector('span').textContent = 'Menyimpan ' + (n + 1) + ' / ' + rows.length + '...';
            r.classList.add('busy');
            r._res.className = 'pb-mres run';
            r._res.textContent = '';
            const sp = document.createElement('i');
            sp.className = 'fa-solid fa-spinner fa-spin';
            r._res.append(sp, document.createTextNode(' Menyimpan sebagai "' + name + '"...'));
            const out = await saveOne(r._item, name);
            r.classList.remove('busy');
            r._res.textContent = '';
            const ic = document.createElement('i');
            ic.className = 'fa-solid ' + (out.ok ? 'fa-circle-check' : 'fa-circle-xmark');
            r._res.className = 'pb-mres ' + (out.ok ? 'ok' : 'err');
            r._res.append(ic, document.createTextNode(' ' + out.message + (out.ok ? ' — nama: "' + name + '"' : '')));
            r.classList.add(out.ok ? 'done' : 'failed');
            if (out.ok) ok++; else { fail++; if (/belum diatur|CSRF|Sesi/i.test(out.message)) { stop = true; break; } }
        }

        saving = false;
        saveBtn.dataset.busy = '0';
        modalX.disabled = false;
        modalSave.querySelector('span').textContent = 'Selesai';
        modalSave.disabled = false;
        finished = true;
        if (fail === 0) toast('success', ok + ' kontak berhasil disimpan.');
        else toast('error', ok + ' berhasil, ' + fail + ' gagal' + (stop ? ' (proses dihentikan)' : '') + '.', 5200);
        sync();
    });

    saveBtn.addEventListener('click', () => openModal(selected()));

    // ---- antrean chat ----
    let queue = [], qi = 0;
    const showQueue = () => {
        if (qi >= queue.length) {
            if (!queueBox.hidden && queue.length) toast('success', 'Semua chat terpilih sudah diproses.');
            queueBox.hidden = true;
            queue = []; qi = 0;
            return;
        }
        queueBox.hidden = false;
        queueBox.classList.remove('pop'); void queueBox.offsetWidth; queueBox.classList.add('pop');
        $('pbQueueName').textContent = queue[qi].dataset.nama;
        $('pbQueueProgress').textContent = (qi + 1) + ' / ' + queue.length;
    };
    chatBtn.addEventListener('click', () => {
        queue = selected();
        qi = 0;
        showQueue();
    });
    $('pbQueueOpen').addEventListener('click', () => {
        if (qi >= queue.length) return;
        if (openChat(queue[qi])) { qi++; showQueue(); }
    });
    $('pbQueueSkip').addEventListener('click', () => { qi++; showQueue(); });
    $('pbQueueStop').addEventListener('click', () => { queue = []; qi = 0; showQueue(); });

    // ---- aksi per baris ----
    $('pbList').addEventListener('click', async ev => {
        const btn = ev.target.closest('[data-act]');
        if (!btn) return;
        const item = btn.closest('.pb-item');
        const act = btn.dataset.act;
        if (act === 'copy') {
            const copied = await copyText(item.dataset.wa);
            flash(btn, copied ? 'fa-solid fa-check' : 'fa-solid fa-xmark');
            toast(copied ? 'success' : 'error', copied ? 'Nomor ' + item.dataset.wa + ' disalin.' : 'Gagal menyalin nomor.', 2200);
        } else if (act === 'chat') {
            openChat(item);
        } else if (act === 'save') {
            openModal([item]);
        }
    });

    applyFilter();
})();
</script>

<?php endif; ?>
