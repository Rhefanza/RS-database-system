/*
 * Filter per grafik.
 *
 * Filter di atas halaman tetap berlaku untuk semua grafik. Setiap kartu grafik yang diberi
 * atribut data-chart-card="kunci" mendapat tombol "Filter grafik" sendiri. Isinya sama dengan
 * filter atas, ditambah pilihan "Ikut filter atas" (bawaan). Jika sebuah kolom diubah, hanya
 * grafik itu yang mengambil data baru dengan filter gabungan: filter atas + filter khusus grafik.
 *
 * Pemakaian:
 *   const cf = ChartFilters.create({ form, dataUrl, sections: {
 *       kunci: { fields: ['tahun', 'layanan'], render(payload, ctx) {...}, showWhenEmpty: false },
 *   }});
 *   cf.renderAll(payload, { globalEmpty })  // setelah filter atas dimuat
 *   cf.resetAll()                          // saat tombol Reset ditekan
 */
window.ChartFilters = (() => {
    const FOLLOW = '__ikut';

    const icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h18l-7 8.5V19l-4 2v-7.5z"/></svg>';

    const sortedQuery = (filters) =>
        new URLSearchParams(Object.entries(filters).sort(([a], [b]) => a.localeCompare(b))).toString();

    // Teks label kolom pada form filter atas, misalnya "Tahun".
    const labelText = (field) => {
        const label = field.closest('label');
        const text = label && [...label.childNodes].find((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
        return text ? text.textContent.trim() : field.name;
    };

    function create({ form, dataUrl, sections, emptyText = 'Tidak ada data untuk filter grafik ini.' }) {
        const cache = new Map();
        const state = {};

        const globalFilters = () => Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''));

        function fetchData(filters) {
            const query = sortedQuery(filters);
            if (!cache.has(query)) {
                const request = fetch(`${dataUrl}?${query}`, { headers: { Accept: 'application/json' } })
                    .then(async (response) => {
                        const payload = await response.json();
                        if (!response.ok) throw new Error(payload.message || 'Gagal memuat data.');
                        return payload;
                    });
                request.catch(() => cache.delete(query));
                cache.set(query, request);
            }
            return cache.get(query);
        }

        const overridesOf = (key) => state[key]
            ? Object.entries(state[key].selects).filter(([, select]) => select.value !== FOLLOW)
            : [];

        function effectiveFilters(key) {
            const filters = globalFilters();
            overridesOf(key).forEach(([name, select]) => {
                if (select.value === '') delete filters[name];
                else filters[name] = select.value;
            });
            return filters;
        }

        function context(key, filters) {
            const overridden = Object.fromEntries(overridesOf(key));
            return {
                filters,
                overridden: Object.keys(overridden).length > 0,
                // Nama pilihan yang berlaku (mis. "Puskesmas Asemrowo"), atau null bila "Semua".
                text(name) {
                    if (!filters[name]) return null;
                    const select = overridden[name] || form.elements[name];
                    return select?.selectedOptions[0]?.textContent.trim() ?? null;
                },
            };
        }

        function build(key, def) {
            const card = document.querySelector(`[data-chart-card="${key}"]`);
            const header = card?.querySelector('header');
            const fields = (def.fields || []).filter((name) => form.elements[name]);
            if (!header || !fields.length) return;

            const details = document.createElement('details');
            details.className = 'chart-filter';
            details.innerHTML = `<summary>${icon}<span data-cf-label>Filter grafik</span></summary><div class="chart-filter-panel" role="group"></div>`;
            const panel = details.querySelector('.chart-filter-panel');
            const title = card.querySelector('h2')?.textContent.trim();
            panel.setAttribute('aria-label', title ? `Filter khusus grafik ${title}` : 'Filter khusus grafik ini');

            const selects = {};
            fields.forEach((name) => {
                const source = form.elements[name];
                const label = document.createElement('label');
                const select = document.createElement('select');
                select.innerHTML = `<option value="${FOLLOW}">Ikut filter atas</option>${source.innerHTML}`;
                select.querySelectorAll('[selected]').forEach((option) => option.removeAttribute('selected'));
                select.value = FOLLOW;
                select.addEventListener('change', () => refresh(key));
                label.append(labelText(source), select);
                panel.append(label);
                selects[name] = select;
            });
            panel.insertAdjacentHTML('beforeend', '<p class="chart-filter-hint">Hanya mengubah grafik ini. Kolom yang tidak diubah tetap ikut filter atas.</p><button type="button" class="button ghost chart-filter-clear" hidden>Kembalikan ke filter atas</button>');
            const clear = panel.querySelector('.chart-filter-clear');
            clear.addEventListener('click', () => {
                Object.values(selects).forEach((select) => { select.value = FOLLOW; });
                details.open = false;
                refresh(key);
            });
            header.append(details);

            const note = document.createElement('p');
            note.className = 'chart-filter-note';
            note.hidden = true;
            (header.querySelector(':scope > div') || header).append(note);

            const empty = document.createElement('p');
            empty.className = 'analytics-muted chart-filter-empty';
            empty.hidden = true;
            header.after(empty);

            state[key] = { card, details, selects, note, empty, clear, token: 0 };
        }

        function updateChrome(key) {
            const s = state[key];
            if (!s) return;
            const overrides = overridesOf(key);
            const active = overrides.length > 0;
            s.details.classList.toggle('is-active', active);
            s.details.querySelector('[data-cf-label]').textContent = active ? `Filter khusus (${overrides.length})` : 'Filter grafik';
            s.clear.hidden = !active;
            s.note.hidden = !active;
            s.note.textContent = active
                ? 'Filter khusus grafik ini: ' + overrides.map(([name, select]) => {
                    const label = labelText(form.elements[name]);
                    const value = select.selectedOptions[0].textContent.trim();
                    // "Puskesmas Gubeng" sudah memuat labelnya; "Semua layanan" juga.
                    return value.toLowerCase().includes(label.toLowerCase()) ? value : `${label} ${value}`;
                }).join(' · ')
                : '';
        }

        function paint(key, payload, filters) {
            const def = sections[key];
            const s = state[key];
            const isEmpty = def.isEmpty || ((data) => data.kpi && data.kpi.total === 0);
            const empty = !def.showWhenEmpty && isEmpty(payload);
            if (s) {
                s.card.classList.toggle('is-cf-empty', empty);
                s.empty.hidden = !empty;
                s.empty.textContent = emptyText;
            }
            if (!empty) def.render(payload, context(key, filters));
        }

        async function refresh(key) {
            const s = state[key];
            updateChrome(key);
            const filters = effectiveFilters(key);
            const token = ++s.token;
            s.card.classList.add('is-cf-loading');
            try {
                const payload = await fetchData(filters);
                if (token === s.token) paint(key, payload, filters);
            } catch (error) {
                if (token === s.token) {
                    s.card.classList.add('is-cf-empty');
                    s.empty.hidden = false;
                    s.empty.textContent = error.message;
                }
            } finally {
                if (token === s.token) s.card.classList.remove('is-cf-loading');
            }
        }

        function renderAll(payload, { globalEmpty = false } = {}) {
            const filters = globalFilters();
            cache.set(sortedQuery(filters), Promise.resolve(payload));
            Object.keys(sections).forEach((key) => {
                if (globalEmpty && !sections[key].showWhenEmpty) return;
                if (overridesOf(key).length) refresh(key);
                else paint(key, payload, filters);
            });
        }

        function resetAll() {
            Object.keys(state).forEach((key) => {
                Object.values(state[key].selects).forEach((select) => { select.value = FOLLOW; });
                state[key].details.open = false;
                updateChrome(key);
            });
        }

        Object.entries(sections).forEach(([key, def]) => build(key, def));

        // Tutup panel filter saat klik di luar atau menekan Escape.
        document.addEventListener('click', (event) => {
            Object.values(state).forEach(({ details }) => { if (details.open && !details.contains(event.target)) details.open = false; });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') return;
            Object.values(state).forEach(({ details }) => {
                if (details.open) { details.open = false; details.querySelector('summary').focus(); }
            });
        });

        return { renderAll, resetAll, refresh };
    }

    return { create };
})();
