(() => {
    'use strict';

    const { link, heartbeat, token, report } = document.currentScript.dataset;

    if (link) {
        const button = document.createElement('a');
        button.href = link;
        button.textContent = 'Pantau Aktivitas Guru';
        button.className = 'btn btn-outline-primary btn-sm m-2';
        const headings = document.querySelectorAll('h1, h2, h3, h4, h5, h6, .card-title');
        const heading = Array.from(headings).find((item) => item.textContent.trim().toLowerCase() === 'data pengguna');
        if (heading) {
            heading.after(button);
        } else {
            (document.querySelector('main, .page-body, .content-wrapper') || document.body).prepend(button);
        }
    }

    function whileVisible(interval, update) {
        let pending = false;
        let stopped = false;
        async function tick() {
            if (pending || stopped || document.visibilityState !== 'visible') return;
            pending = true;
            try {
                stopped = await update() === false;
            } finally {
                pending = false;
            }
        }
        window.setInterval(tick, interval);
        document.addEventListener('visibilitychange', tick);
        tick();
    }

    if (heartbeat && token) {
        whileVisible(20_000, async () => {
            try {
                const response = await fetch(heartbeat, {
                    method: 'POST', headers: { 'X-Erapor-Aktivitas': token }, cache: 'no-store', redirect: 'error',
                    signal: AbortSignal.timeout(8_000),
                });
                return response.status !== 403;
            } catch {
                return true;
            }
        });
    }

    if (!report) return;

    const rows = document.querySelector('#ea-rows');
    const status = document.querySelector('#ea-status');
    const search = document.querySelector('#ea-search');
    const onlineOnly = document.querySelector('#ea-online');
    let data = [];

    function render() {
        const term = search.value.trim().toLocaleLowerCase('id-ID');
        const filtered = data.filter((teacher) => (!onlineOnly.checked || teacher.online)
            && (teacher.nama || '').toLocaleLowerCase('id-ID').includes(term));
        const fragment = document.createDocumentFragment();
        for (const teacher of filtered) {
            const row = document.createElement('tr');
            for (const value of [teacher.nama, teacher.online ? 'Online' : 'Offline', teacher.halaman,
                teacher.waktu_halaman, teacher.terakhir_aktif]) {
                row.insertCell().textContent = value || '—';
            }
            row.cells[1].className = teacher.online ? 'online' : 'offline';
            fragment.append(row);
        }
        if (!filtered.length) {
            const empty = document.createElement('tr').insertCell();
            empty.colSpan = 5;
            empty.textContent = data.length ? 'Tidak ada guru yang cocok dengan filter.' : 'Belum ada aktivitas guru yang tercatat.';
            fragment.append(empty.parentElement);
        }
        rows.replaceChildren(fragment);
    }

    search.addEventListener('input', render);
    onlineOnly.addEventListener('change', render);
    whileVisible(10_000, async () => {
        try {
            const response = await fetch(report, { cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8_000) });
            if (response.status === 403) {
                data = [];
                rows.replaceChildren();
                search.disabled = true;
                onlineOnly.disabled = true;
                status.textContent = 'Sesi admin berakhir. Masuk kembali ke e-Rapor.';
                return false;
            }
            if (!response.ok) throw new Error();
            const payload = await response.json();
            data = payload.guru;
            const summary = `${data.filter((teacher) => teacher.online).length} online dari ${data.length} guru tercatat`;
            if (status.textContent !== summary) status.textContent = summary;
            render();
        } catch {
            status.textContent = 'Pembaruan tertunda. Halaman akan mencoba lagi.';
        }
        return true;
    });
})();
