/**
 * HealthVault SPA
 *
 * Hash-based router, view renderers, mini canvas charts and AI analysis UI.
 * All data is fetched from the PHP API layer via the `api()` helper.
 */

/* ── Bootstrap ───────────────────────────────────────────────────── */
(function () {
    'use strict';

    /** Preloaded data from the PHP SPA shell */
    const App = window.__APP_DATA__ || { user: {}, tests: [], latestTest: null };

    /** Global cache: key → Promise (so duplicate in-flight requests collapse) */
    const Cache = {};

    /** Chart.js instances active on the dashboard - destroyed automatically on route change. */
    let dashCharts = [];

    /** Browser storage key for AI report medical context. */
    const AI_CONTEXT_STORAGE_KEY = 'healthvault_ai_medical_context';

    /** Browser storage keys for AI report generation preferences. */
    const AI_MODEL_STORAGE_KEY = 'healthvault_ai_report_model';
    const AI_THINKING_STORAGE_KEY = 'healthvault_ai_thinking_level';

    /** Models available for HealthVault AI reports. */
    const AI_REPORT_MODELS = [
        { id: 'gpt-5.5', label: 'GPT-5.5', detail: 'Balanced default' },
        { id: 'gpt-5.5-pro', label: 'GPT-5.5 Pro', detail: 'Highest detail' },
        { id: 'gemini-3.5-flash', label: 'Gemini 3.5 Flash', detail: 'Fast frontier' },
        { id: 'gemini-3.1-pro', label: 'Gemini 3.1 Pro', detail: 'Existing fallback' },
        { id: 'claude-sonnet-4-6', label: 'Claude Sonnet 4.6', detail: 'Careful prose' },
        { id: 'claude-opus-4-8', label: 'Claude Opus 4.8', detail: 'Deep review' },
    ];

    /** Thinking levels available for HealthVault AI reports. */
    const AI_THINKING_LEVELS = [
        { id: 'fast', label: 'Fast', detail: 'Shorter, cheaper review' },
        { id: 'standard', label: 'Standard', detail: 'Balanced report' },
        { id: 'deep', label: 'Deep', detail: 'More detailed trend review' },
    ];

    /* ── DOM helpers ─────────────────────────────────────────────── */

    /**
     * Query selector shorthand.
     * @param {string} sel
     * @param {Element} [ctx=document]
     * @returns {Element|null}
     */
    const $ = (sel, ctx = document) => ctx.querySelector(sel);

    /**
     * Query selector all shorthand.
     * @param {string} sel
     * @param {Element} [ctx=document]
     * @returns {NodeListOf<Element>}
     */
    const $$ = (sel, ctx = document) => ctx.querySelectorAll(sel);

    /**
     * Escape HTML special characters to prevent XSS.
     * @param {*} v
     * @returns {string}
     */
    const esc = v => String(v ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    /**
     * Convert a value to a safe HTML attribute id fragment.
     * @param {*} v
     * @returns {string}
     */
    const attrSlug = v => String(v ?? 'item')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '') || 'item';

    /* ── Date helpers ────────────────────────────────────────────── */

    /**
     * Format an ISO date string as "12 Aug 2024".
     * @param {string} d
     * @returns {string}
     */
    const fmtDate = d => {
        if (!d) return '';
        const dt = new Date(d + 'T00:00:00');
        return dt.toLocaleDateString('en-AU', { day: 'numeric', month: 'short', year: 'numeric' });
    };

    /**
     * Split an ISO date into { day, mon, yr } for the history list display.
     * @param {string} d
     * @returns {{ day: string, mon: string, yr: string }}
     */
    const splitDate = d => {
        const dt = new Date(d + 'T00:00:00');
        return {
            day: dt.getDate().toString(),
            mon: dt.toLocaleDateString('en-AU', { month: 'short' }),
            yr:  dt.getFullYear().toString(),
        };
    };

    /* ── API helper ──────────────────────────────────────────────── */

    /**
     * Fetch JSON from a HealthVault API endpoint.
     * GET requests are cached by URL in sessionStorage.
     *
     * @param {string} url   Relative URL, e.g. "api/trends.php?code=VITD"
     * @param {object} [options]
     * @param {string} [options.method="GET"]
     * @param {object} [options.body]
     * @param {boolean} [options.noCache=false]
     * @returns {Promise<any>}
     */
    const api = async (url, { method = 'GET', body = null, noCache = false } = {}) => {
        const cacheVersion = App.config?.cache_version || App.config?.version || '1';
        const cacheKey = `hv_${cacheVersion}_${url}`;

        if (method === 'GET' && !noCache) {
            const cached = sessionStorage.getItem(cacheKey);
            if (cached) {
                try { return JSON.parse(cached); } catch (_) { /* ignore corrupt cache */ }
            }
            // Collapse concurrent duplicate requests
            if (Cache[cacheKey]) return Cache[cacheKey];
        }

        const opts = {
            method,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
            },
        };

        if (body) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }

        const promise = fetch(url, opts).then(async res => {
            const json = await res.json();
            if (!res.ok) {
                const err = new Error(json.error || `HTTP ${res.status}`);
                err.status = res.status;
                throw err;
            }
            // Unwrap standard {success:true, data:...} envelope; pass other shapes through as-is
            const payload = ('data' in json) ? json.data : json;
            if (method === 'GET' && !noCache) {
                try { sessionStorage.setItem(cacheKey, JSON.stringify(payload)); } catch (_) { /* storage full */ }
            }
            return payload;
        }).finally(() => {
            if (method === 'GET') delete Cache[cacheKey];
        });

        if (method === 'GET') Cache[cacheKey] = promise;
        return promise;
    };

    /** Invalidate a cached API response so the next GET is fresh. */
    const bustCache = url => {
        const cacheVersion = App.config?.cache_version || App.config?.version || '1';
        sessionStorage.removeItem(`hv_${cacheVersion}_${url}`);
    };

    /**
     * Return the saved medical context used to enrich AI report prompts.
     * @returns {string}
     */
    const getAiMedicalContext = () => {
        try {
            return localStorage.getItem(AI_CONTEXT_STORAGE_KEY) || '';
        } catch (_) {
            return '';
        }
    };

    /**
     * Persist the medical context entered on the AI Reports page.
     * @param {string} value
     */
    const saveAiMedicalContext = value => {
        try {
            localStorage.setItem(AI_CONTEXT_STORAGE_KEY, value);
        } catch (_) {
            /* Ignore unavailable browser storage. */
        }
    };

    /**
     * Read a saved AI report preference.
     * @param {string} key
     * @param {string} fallback
     * @param {Array<{id:string}>} allowed
     * @returns {string}
     */
    const getAiPreference = (key, fallback, allowed) => {
        try {
            const value = localStorage.getItem(key) || fallback;
            return allowed.some(item => item.id === value) ? value : fallback;
        } catch (_) {
            return fallback;
        }
    };

    /**
     * Save an AI report preference.
     * @param {string} key
     * @param {string} value
     */
    const saveAiPreference = (key, value) => {
        try {
            localStorage.setItem(key, value);
        } catch (_) {
            /* Ignore unavailable browser storage. */
        }
    };

    /** @returns {string} */
    const getAiReportModel = () => getAiPreference(AI_MODEL_STORAGE_KEY, 'gpt-5.5', AI_REPORT_MODELS);

    /** @returns {string} */
    const getAiThinkingLevel = () => getAiPreference(AI_THINKING_STORAGE_KEY, 'standard', AI_THINKING_LEVELS);

    /* ── Toast ───────────────────────────────────────────────────── */

    /**
     * Show an error toast.
     * @param {string} msg
     */
    const toastError = msg => showToast(msg, true);

    /**
     * Show a brief toast notification at the bottom of the screen.
     * @param {string} msg
     * @param {boolean} [isError=false]
     */
    const showToast = (msg, isError = false) => {
        const container = $('#toast-container');
        if (!container) return;

        const el = document.createElement('div');
        el.className = isError ? 'toast toast-error' : 'toast';
        el.textContent = msg;
        container.appendChild(el);
        setTimeout(() => el.remove(), 3500);
    };

    /* ── Overlay / Modal ─────────────────────────────────────────── */

    const overlayEl  = $('#overlay');
    const modalEl    = $('#modal');
    const modalInner = $('#modal-inner');

    /** Show the modal sheet with arbitrary HTML content. */
    const showModal = html => {
        modalInner.innerHTML = html;
        overlayEl.hidden  = false;
        modalEl.hidden     = false;
        document.body.style.overflow = 'hidden';
    };

    /** Hide the modal sheet. */
    const hideModal = () => {
        overlayEl.hidden  = true;
        modalEl.hidden     = true;
        modalInner.innerHTML = '';
        document.body.style.overflow = '';
    };

    if (overlayEl) overlayEl.addEventListener('click', hideModal);

    /* ── Navigation active state ─────────────────────────────────── */

    /**
     * Update the bottom nav to reflect the current route.
     * @param {string} route  e.g. "home" | "history" | "trends" | "encyclopedia" | "add"
     */
    const setActiveNav = route => {
        $$('.nav-item').forEach(el => {
            el.classList.toggle('active', el.dataset.route === route);
        });
    };

    /* ── Router ──────────────────────────────────────────────────── */

    const contentEl = $('#app-content');

    /**
     * Main router — reads window.location.hash and dispatches to a view.
     */
    const route = async () => {
        const hash  = location.hash.replace(/^#\/?/, '') || '';
        const parts = hash.split('/');
        const view  = parts[0] || 'home';

        window.scrollTo(0, 0);

        // Tear down dashboard charts and wide-layout classes from previous view
        dashCharts.forEach(c => { try { c.destroy(); } catch (_) { /* ignore */ } });
        dashCharts = [];
        contentEl.classList.remove('dashboard-view');
        const _hdr = $('#app-header');
        if (_hdr) _hdr.classList.remove('dashboard-header-wide');

        try {
            switch (view) {
                case '':
                case 'home':
                    setActiveNav('home');
                    await Views.home();
                    break;
                case 'history':
                    setActiveNav('history');
                    await Views.history();
                    break;
                case 'test':
                    setActiveNav('history');
                    await Views.detail(parts[1]);
                    break;
                case 'trends':
                    setActiveNav('trends');
                    if (parts[1]) {
                        await Views.trendDetail(parts[1]);
                    } else {
                        await Views.trends();
                    }
                    break;
                case 'encyclopedia':
                    setActiveNav('encyclopedia');
                    await Views.encyclopedia();
                    break;
                case 'reports':
                    setActiveNav('reports');
                    await Views.reports();
                    break;
                case 'add':
                    setActiveNav('add');
                    await Views.add();
                    break;
                default:
                    setActiveNav('home');
                    await Views.home();
            }
        } catch (err) {
            console.error('[Router]', err);
            contentEl.innerHTML = renderError('Failed to load this view. Please try again.');
        }
    };

    window.addEventListener('hashchange', route);

    /* ── Status helpers ──────────────────────────────────────────── */

    /**
     * Return a status string based on a result row.
     * @param {{ flag: string, value_numeric: number|null, ref_range_low: number|null, ref_range_high: number|null }} row
     * @returns {"normal"|"high"|"low"|"unknown"}
     */
    const resultStatus = row => {
        if (row.flag === 'H' || row.flag === 'HH') return 'high';
        if (row.flag === 'L' || row.flag === 'LL') return 'low';
        if (row.flag === 'N' || row.flag === '') return 'normal';
        if (row.value_numeric !== null) {
            if (row.ref_range_high !== null && +row.value_numeric > +row.ref_range_high) return 'high';
            if (row.ref_range_low  !== null && +row.value_numeric < +row.ref_range_low)  return 'low';
            if (row.ref_range_low  !== null || row.ref_range_high !== null) return 'normal';
        }
        return 'unknown';
    };

    /**
     * Render a status pill HTML element.
     * @param {"normal"|"high"|"low"|"unknown"} status
     * @returns {string}
     */
    const statusPill = status => {
        const labels = { normal: 'Normal', high: 'High', low: 'Low', unknown: '—' };
        return `<span class="status-pill status-pill-${esc(status)}">${labels[status] || '—'}</span>`;
    };

    /**
     * Format a numeric result value.
     * @param {number|string|null} v
     * @param {number} [decimals=2]
     * @returns {string}
     */
    const fmtVal = (v, decimals = 2) => {
        if (v === null || v === undefined || v === '') return '—';
        const n = parseFloat(v);
        if (isNaN(n)) return esc(v);
        return n.toLocaleString('en-AU', {
            minimumFractionDigits: 0,
            maximumFractionDigits: decimals,
        });
    };

    /**
     * Build the reference range display string.
     * @param {{ ref_range_low: number|null, ref_range_high: number|null, ref_range_text: string|null, units: string|null }} row
     * @returns {string}
     */
    const fmtRef = row => {
        if (row.ref_range_text) return esc(row.ref_range_text);
        if (row.ref_range_low !== null && row.ref_range_high !== null) {
            return `${fmtVal(row.ref_range_low, 2)} – ${fmtVal(row.ref_range_high, 2)}`;
        }
        if (row.ref_range_high !== null) return `< ${fmtVal(row.ref_range_high, 2)}`;
        if (row.ref_range_low  !== null) return `> ${fmtVal(row.ref_range_low, 2)}`;
        return '';
    };

    /* ── Shared render helpers ────────────────────────────────────── */

    /**
     * Render an error message block.
     * @param {string} msg
     * @returns {string}
     */
    const renderError = msg =>
        `<div class="alert alert-error">${esc(msg)}</div>`;

    /**
     * Render the loading spinner block.
     * @returns {string}
     */
    const renderLoading = () =>
        `<div class="loading-state"><div class="spinner"></div><p>Loading…</p></div>`;

    /**
     * Group an array of result objects by their category.
     * @param {Array<object>} results
     * @returns {Array<[string, Array<object>]>}  [categoryName, [results]]
     */
    const groupByCategory = results => {
        const map = new Map();
        results.forEach(r => {
            const cat = r.category || 'Other';
            if (!map.has(cat)) map.set(cat, []);
            map.get(cat).push(r);
        });
        return [...map.entries()];
    };

    /**
     * Render a single result row inside a test detail panel.
     * @param {object} r  Result row from API
     * @returns {string}
     */
    const renderResultRow = r => {
        const status  = r.status || resultStatus(r);
        const val     = fmtVal(r.value_numeric, r.decimals ?? 2);
        const refStr  = fmtRef(r);
        const units   = r.units ? esc(r.units) : '';
        const valLine = r.value_numeric !== null ? val : (r.value_text ? esc(r.value_text) : '—');
        const testId  = r.blood_test_id || '';

        return `
        <div class="result-row status-${esc(status)}"
             onclick="App.goTrend(${esc(JSON.stringify(r.test_code))})"
             title="View trend for ${esc(r.test_name || r.test_code)}">
            <span class="status-badge status-badge-${esc(status)}"></span>
            <div class="result-name">
                <div class="result-label">${esc(r.test_name || r.test_code)}</div>
                ${refStr ? `<div class="result-meta">Ref: ${refStr}${units ? ' ' + units : ''}</div>` : ''}
            </div>
            <div class="result-value-wrap">
                <span class="result-value">${valLine}</span>
                <span class="result-ref">${units}</span>
            </div>
            ${statusPill(status)}
        </div>`;
    };

    /* ── Views ───────────────────────────────────────────────────── */

    const Views = {};

    /* ---- Dashboard ------------------------------------------------ */

    /**
     * Flatten grouped trend data into one dashboard row per recorded test code.
     *
     * @param {object|null} trendsData  Response from api/trends.php.
     * @returns {Array<object>}
     */
    const buildDashboardResultsFromTrends = trendsData => {
        if (!trendsData || typeof trendsData !== 'object') {
            return [];
        }

        const rows = [];

        Object.values(trendsData).forEach(tests => {
            if (!Array.isArray(tests)) {
                return;
            }

            tests.forEach(test => {
                const points = Array.isArray(test.data) ? test.data : [];
                const latest = points.length ? points[points.length - 1] : null;
                if (!latest) {
                    return;
                }

                rows.push({
                    blood_test_id: latest.blood_test_id,
                    test_date: latest.test_date || latest.date,
                    test_code: test.test_code,
                    test_name: test.test_name,
                    short_name: test.short_name,
                    category: test.category || 'Other',
                    sort_order: test.sort_order ?? 999,
                    value_numeric: latest.value_numeric ?? latest.value ?? null,
                    value_text: latest.value_text,
                    flag: latest.flag ?? '',
                    ref_range_low: latest.ref_range_low ?? test.ref_range_low ?? null,
                    ref_range_high: latest.ref_range_high ?? test.ref_range_high ?? null,
                    ref_range_text: latest.ref_range_text ?? test.ref_range_text ?? '',
                    units: latest.units ?? test.units ?? '',
                    decimals: test.decimals ?? 2,
                    direction: test.direction ?? 'range',
                    status: latest.status || resultStatus({
                        flag: latest.flag ?? '',
                        value_numeric: latest.value_numeric ?? latest.value ?? null,
                        ref_range_low: latest.ref_range_low ?? test.ref_range_low ?? null,
                        ref_range_high: latest.ref_range_high ?? test.ref_range_high ?? null,
                    }),
                });
            });
        });

        return rows;
    };

    /**
     * Render the dashboard view with one card for every recorded test code.
     * Fetches trend data to power the card list, sparklines and bullet-bar charts.
     */
    Views.home = async () => {
        contentEl.classList.add('dashboard-view');
        const _appHdr = $('#app-header');
        if (_appHdr) _appHdr.classList.add('dashboard-header-wide');

        let latest     = App.latestTest;
        let trendsData = null;
        let testList   = App.testList || [];

        contentEl.innerHTML = renderLoading();

        try {
            const testListFetch = testList.length
                ? Promise.resolve(testList)
                : api('api/blood-tests.php');

            [testList, trendsData] = await Promise.all([
                testListFetch,
                api('api/trends.php').catch(() => null),
            ]);

            App.testList = testList;

            if (!latest && testList && testList.length) {
                latest = await api(`api/blood-tests.php?id=${testList[0].id}`);
                App.latestTest = latest;
            }
        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
            return;
        }

        const dashboardResults = buildDashboardResultsFromTrends(trendsData);
        const results = dashboardResults.length ? dashboardResults : (latest?.results || []);

        if (!results.length) {
            contentEl.innerHTML = renderEmpty(
                'No Results Yet',
                'Add your first blood test to get started.',
                '#/add',
                'Add Results'
            );
            return;
        }

        // Build test_code -> trend object lookup
        const trendMap = {};
        if (trendsData && typeof trendsData === 'object') {
            Object.values(trendsData).forEach(tests => {
                if (Array.isArray(tests)) tests.forEach(t => { trendMap[t.test_code] = t; });
            });
        }

        const abnormal = results.filter(r => {
            const s = r.status || resultStatus(r);
            return s !== 'normal' && s !== 'unknown';
        });
        const abnCnt   = abnormal.length;
        const totalCnt = results.length;
        const groups   = groupByCategory(results);
        const latestLabel = latest
            ? `${fmtDate(latest.test_date)}${latest.lab_name ? ' &middot; ' + esc(latest.lab_name) : ''}`
            : 'All history';
        const abnormalLinks = abnormal.map(r => `
            <a class="db-alert-card-link" href="#result-${esc(attrSlug(r.test_code || r.test_name || 'test'))}">
                ${esc(r.test_name || r.test_code)}
            </a>
        `).join('');

        const categorySections = groups.map(([cat, rows]) => `
            <div class="db-category">
                <div class="db-category-label">${esc(cat)}</div>
                <div class="dashboard-grid">
                    ${rows.map(r => renderResultCard(r, trendMap[r.test_code])).join('')}
                </div>
            </div>
        `).join('');

        contentEl.innerHTML = `
            <div class="db-page-header">
                <div>
                    <div class="page-title">Dashboard</div>
                    <div class="page-subtitle">Latest readings across all recorded history</div>
                </div>
                <a href="#/add" class="btn btn-accent btn-sm">+ Add</a>
            </div>

            <div class="db-summary-bar">
                <div class="db-stat-card">
                    <div class="db-stat-label">Markers</div>
                    <div class="db-stat-value">${totalCnt}</div>
                    <div class="db-stat-sub">${testList.length} session${testList.length === 1 ? '' : 's'}</div>
                </div>
                <div class="db-stat-card">
                    <div class="db-stat-label">Out of Range</div>
                    <div class="db-stat-value ${abnCnt > 0 ? 'is-high' : 'is-good'}">${abnCnt}</div>
                    <div class="db-stat-sub">${abnCnt === 0 ? 'All normal' : 'Needs attention'}</div>
                </div>
                <div class="db-stat-card">
                    <div class="db-stat-label">Latest Session</div>
                    <div class="db-stat-date">${latest ? fmtDate(latest.test_date) : 'No date'}</div>
                    <div class="db-stat-sub">${latestLabel}</div>
                </div>
                ${abnCnt > 0 ? `
                <div class="db-alert-inline db-alert-high">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div>
                        <div><strong>${abnCnt} result${abnCnt !== 1 ? 's' : ''}</strong> outside reference range</div>
                        <div class="db-alert-card-links">${abnormalLinks}</div>
                    </div>
                </div>` : `
                <div class="db-alert-inline db-alert-normal">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="flex-shrink:0"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>All ${totalCnt} results within reference range</span>
                </div>`}
            </div>

            <div class="db-filter-bar">
                <label class="db-filter-label" for="dashboard-card-filter">Filter tests</label>
                <input
                    class="db-filter-input"
                    id="dashboard-card-filter"
                    type="search"
                    placeholder="Type a test name"
                    autocomplete="off"
                >
                <div class="db-filter-count" id="dashboard-filter-count">${totalCnt} results</div>
            </div>

            ${categorySections || `<div class="empty-state" style="padding:48px 16px;">No recorded results.</div>`}

            <div class="empty-state db-filter-empty" id="dashboard-filter-empty" hidden>No matching tests.</div>

            <div class="db-footer-links">
                <a href="#/history" class="btn btn-ghost">View All History</a>
                <a href="#/trends" class="btn btn-ghost">View All Trends</a>
            </div>
        `;

        // Initialise Chart.js charts after render
        Dashboard.initCharts();
        Dashboard.initAlertLinks();
        Dashboard.initFilter();
    };

    /* ---- History -------------------------------------------------- */

    /**
     * Render the test history timeline.
     */
    Views.history = async () => {
        contentEl.innerHTML = renderLoading();

        try {
            const tests = await api('api/blood-tests.php');

            if (!tests.length) {
                contentEl.innerHTML = renderEmpty('No History', 'No blood tests have been recorded yet.', '#/add', 'Add Results');
                return;
            }

            const items = tests.map(t => {
                const d = splitDate(t.test_date);
                const abn = t.abnormal_count || 0;
                return `
                <a class="history-item" href="#/test/${t.id}">
                    <div class="history-date-col">
                        <div class="history-day">${esc(d.day)}</div>
                        <div class="history-mon">${esc(d.mon)}</div>
                        <div class="history-yr">${esc(d.yr)}</div>
                    </div>
                    <div class="history-info">
                        <div class="history-lab">${esc(t.lab_name || 'Unknown lab')}</div>
                        <div class="history-doctor">${t.referring_doctor ? esc(t.referring_doctor) : ''}</div>
                        <div class="history-meta">
                            <span class="tag">${t.result_count || 0} results</span>
                            ${abn > 0 ? `<span class="tag" style="background:var(--clr-high-bg);color:var(--clr-high);border-color:var(--clr-high-border);">${abn} out of range</span>` : ''}
                        </div>
                    </div>
                    <div class="history-counts">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--clr-text-muted)" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
                    </div>
                </a>`;
            }).join('');

            contentEl.innerHTML = `
                <div class="page-header flex-between">
                    <div>
                        <div class="page-title">History</div>
                        <div class="page-subtitle">${tests.length} test session${tests.length !== 1 ? 's' : ''} recorded</div>
                    </div>
                    <a href="#/add" class="btn btn-accent btn-sm">+ Add</a>
                </div>
                ${items}
            `;
        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- Test Detail ---------------------------------------------- */

    /**
     * Render the detail view for a single test session.
     * @param {string|number} id
     */
    Views.detail = async id => {
        if (!id) { location.hash = '#/history'; return; }

        contentEl.innerHTML = renderLoading();

        try {
            const data = await api(`api/blood-tests.php?id=${encodeURIComponent(id)}`);
            const results = data.results || [];
            const abn = results.filter(r => (r.status || resultStatus(r)) !== 'normal' && (r.status || resultStatus(r)) !== 'unknown');

            const groups = groupByCategory(results);
            const categorySections = groups.map(([cat, rows]) => `
                <div class="category-group">
                    <div class="category-label">${esc(cat)}</div>
                    ${rows.map(renderResultRow).join('')}
                </div>
            `).join('');

            contentEl.innerHTML = `
                <button class="back-link" onclick="history.back()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                    History
                </button>

                <div class="page-header">
                    <div class="page-title">${fmtDate(data.test_date)}</div>
                    <div class="page-subtitle">${esc(data.lab_name || '')}${data.referring_doctor ? ' &ndash; ' + esc(data.referring_doctor) : ''}</div>
                </div>

                ${abn.length > 0 ? `
                <div class="alert-banner high mb-3">
                    <svg class="alert-banner-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span><strong>${abn.length} result${abn.length !== 1 ? 's' : ''}</strong> are outside reference range.</span>
                </div>` : `
                <div class="alert-banner normal mb-3">
                    <svg class="alert-banner-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>All ${results.length} results are within reference range.</span>
                </div>`}

                <div class="flex-between mb-3">
                    <div class="section-title">${results.length} results</div>
                    <button class="btn btn-icon-only" onclick="App.confirmDeleteTest(${data.id})" title="Delete this session">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6m4-6v6"/><path d="M9 6V4h6v2"/></svg>
                    </button>
                </div>

                <div class="card">
                    ${categorySections || '<div class="empty-state" style="padding:48px 16px;">No results for this session.</div>'}
                </div>
            `;
        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- Trends overview ------------------------------------------ */

    /**
     * Render the trends overview — one mini chart per test code.
     */
    Views.trends = async () => {
        contentEl.innerHTML = renderLoading();

        try {
            const data = await api('api/trends.php');

            if (!Object.keys(data).length) {
                contentEl.innerHTML = renderEmpty('No Trends Yet', 'Record more than one blood test to see trends.', '#/add', 'Add Results');
                return;
            }

            const categories = Object.keys(data);

            const sections = categories.map(cat => {
                const tests = data[cat];
                const cards = tests.map(t => {
                    const pts = t.data || [];
                    const latest = pts.length ? pts[pts.length - 1] : null;
                    if (!pts.length) return '';

                    const latestStatus = latest ? resultStatus({ flag: latest.flag, value_numeric: latest.value, ref_range_low: t.ref_range_low, ref_range_high: t.ref_range_high }) : 'unknown';

                    return `
                    <div class="trend-card" onclick="location.hash='#/trends/${esc(t.test_code)}'">
                        <div class="trend-card-header">
                            <div>
                                <div class="trend-name">${esc(t.test_name || t.test_code)}</div>
                                <div class="trend-units">${t.units ? esc(t.units) : ''} &bull; ${pts.length} reading${pts.length !== 1 ? 's' : ''}</div>
                            </div>
                            <div class="trend-latest">
                                <div class="trend-latest-val status-${esc(latestStatus)}" style="color:var(--clr-${latestStatus === 'normal' ? 'normal' : latestStatus === 'high' ? 'high' : latestStatus === 'low' ? 'low' : 'text-md'})">
                                    ${fmtVal(latest?.value, t.decimals ?? 2)}
                                </div>
                                ${latest ? `<div class="trend-units">${fmtDate(latest.date)}</div>` : ''}
                            </div>
                        </div>
                        <div class="trend-canvas-wrap">
                            <canvas class="trend-canvas" data-points='${esc(JSON.stringify(pts))}' data-low='${t.ref_range_low ?? ''}' data-high='${t.ref_range_high ?? ''}'></canvas>
                        </div>
                    </div>`;
                }).filter(Boolean).join('');

                if (!cards) return '';

                return `
                    <div class="section-heading mb-3">
                        <div class="section-title">${esc(cat)}</div>
                    </div>
                    ${cards}
                    <div style="height:var(--sp-3)"></div>
                `;
            }).join('');

            contentEl.innerHTML = `
                <div class="page-header">
                    <div class="page-title">Trends</div>
                    <div class="page-subtitle">Track how your results change over time</div>
                </div>
                ${sections || renderEmpty('No Data', 'Record more test results to see trends.')}
            `;

            // Draw mini charts after render
            $$('.trend-canvas').forEach(canvas => {
                const pts  = JSON.parse(canvas.dataset.points || '[]');
                const low  = canvas.dataset.low  !== '' ? parseFloat(canvas.dataset.low)  : null;
                const high = canvas.dataset.high !== '' ? parseFloat(canvas.dataset.high) : null;
                MiniChart.draw(canvas, pts, low, high, true);
            });

        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- Trend Detail ---------------------------------------------- */

    /**
     * Render a detailed trend view for a single test code.
     * @param {string} code
     */
    Views.trendDetail = async code => {
        contentEl.innerHTML = renderLoading();

        try {
            const t = await api(`api/trends.php?code=${encodeURIComponent(code)}`);
            const pts = t.data || [];

            if (!pts.length) {
                contentEl.innerHTML = renderEmpty('No Data', 'No readings recorded for this test yet.');
                return;
            }

            const tableRows = [...pts].reverse().map(p => {
                const status = resultStatus({ flag: p.flag, value_numeric: p.value, ref_range_low: t.ref_range_low, ref_range_high: t.ref_range_high });
                return `
                <tr class="reading-row">
                    <td class="reading-date">${fmtDate(p.date)}</td>
                    <td class="reading-value status-${esc(status)}">${fmtVal(p.value, t.decimals ?? 2)}</td>
                    <td class="reading-units">${esc(t.units || '')}</td>
                    <td class="reading-status">${statusPill(status)}</td>
                </tr>`;
            }).join('');

            contentEl.innerHTML = `
                <button class="back-link" onclick="location.hash='#/trends'">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                    All Trends
                </button>

                <div class="page-header">
                    <div class="page-title">${esc(t.test_name || t.test_code)}</div>
                    <div class="page-subtitle">${t.units ? esc(t.units) : ''} &bull; ${pts.length} reading${pts.length !== 1 ? 's' : ''}</div>
                </div>

                <div class="card mb-3">
                    <div class="card-body" style="padding-bottom:var(--sp-3)">
                        <canvas class="trend-full-canvas"
                            data-points='${esc(JSON.stringify(pts))}'
                            data-low='${t.ref_range_low ?? ''}'
                            data-high='${t.ref_range_high ?? ''}'></canvas>
                    </div>
                </div>

                ${t.description ? `
                <div class="card mb-3">
                    <div class="card-header"><div class="card-title">About this test</div></div>
                    <div class="card-body">
                        <div class="test-about">
                            <p class="test-about-text">${esc(t.description)}</p>
                            ${t.what_shows ? `
                            <div class="test-about-section">
                                <div class="enc-section-title">What it can tell you</div>
                                <p class="test-about-text">${esc(t.what_shows)}</p>
                            </div>` : ''}
                            ${t.why_done ? `
                            <div class="test-about-section">
                                <div class="enc-section-title">Why it may be tested</div>
                                <p class="test-about-text">${esc(t.why_done)}</p>
                            </div>` : ''}
                            ${(t.low_meaning || t.high_meaning) ? `
                            <div class="test-about-section">
                                <div class="enc-section-title">When results are outside range</div>
                                ${t.low_meaning ? `<p class="test-about-text"><strong>Low:</strong> ${esc(t.low_meaning)}</p>` : ''}
                                ${t.high_meaning ? `<p class="test-about-text"><strong>High:</strong> ${esc(t.high_meaning)}</p>` : ''}
                            </div>` : ''}
                        </div>
                        ${t.ref_range_low !== null || t.ref_range_high !== null ? `
                        <div class="enc-range enc-range-spaced">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--clr-normal)" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            Reference range: ${fmtRef({ ref_range_low: t.ref_range_low, ref_range_high: t.ref_range_high, ref_range_text: t.ref_range_text })} ${t.units ? esc(t.units) : ''}
                        </div>` : ''}
                    </div>
                </div>` : ''}

                <div class="card mb-3">
                    <div class="card-header"><div class="card-title">Reading History</div></div>
                    <table class="reading-table">
                        <thead>
                            <tr class="reading-head-row">
                                <th class="reading-th">Date</th>
                                <th class="reading-th">Value</th>
                                <th class="reading-th">Units</th>
                                <th class="reading-th reading-th-status">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${tableRows}
                        </tbody>
                    </table>
                </div>
            `;

            // Draw full chart
            const fullCanvas = $('[data-points]', contentEl);
            if (fullCanvas) {
                const pts2 = JSON.parse(fullCanvas.dataset.points || '[]');
                const low  = fullCanvas.dataset.low  !== '' ? parseFloat(fullCanvas.dataset.low)  : null;
                const high = fullCanvas.dataset.high !== '' ? parseFloat(fullCanvas.dataset.high) : null;
                MiniChart.draw(fullCanvas, pts2, low, high, false);
            }

        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- Encyclopedia --------------------------------------------- */

    /**
     * Render the plain-English encyclopedia for the user's test types.
     */
    Views.encyclopedia = async () => {
        contentEl.innerHTML = renderLoading();

        try {
            const types = await api('api/test-types.php');

            if (!Object.keys(types).length) {
                contentEl.innerHTML = renderEmpty('No Tests Yet', 'Record some blood tests and the encyclopedia will show relevant information about each one.', '#/add', 'Add Results');
                return;
            }

            const categories = Object.keys(types);

            const sections = categories.map(cat => {
                const tests = types[cat];
                const items = tests.map(t => {
                    const range = fmtRef({ ref_range_low: t.ref_low, ref_range_high: t.ref_high, ref_range_text: null });

                    return `
                    <div class="enc-item" id="enc-${esc(t.test_code)}">
                        <div class="enc-header" onclick="App.toggleEncItem(this)">
                            <div>
                                <div class="enc-title">${esc(t.name)}</div>
                                <div style="margin-top:3px">
                                    <span class="enc-code">${esc(t.test_code)}</span>
                                    <span class="enc-category" style="margin-left:6px">${esc(cat)}</span>
                                </div>
                            </div>
                            <svg class="enc-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                        </div>
                        <div class="enc-body">
                            ${t.description ? `
                            <div class="enc-section">
                                <div class="enc-section-title">What it is</div>
                                <div class="enc-section-text">${esc(t.description)}</div>
                            </div>` : ''}
                            ${t.what_shows ? `
                            <div class="enc-section">
                                <div class="enc-section-title">What it can tell you</div>
                                <div class="enc-section-text">${esc(t.what_shows)}</div>
                            </div>` : ''}
                            ${t.why_done ? `
                            <div class="enc-section">
                                <div class="enc-section-title">Why it's tested</div>
                                <div class="enc-section-text">${esc(t.why_done)}</div>
                            </div>` : ''}
                            ${range ? `
                            <div class="enc-section">
                                <div class="enc-section-title">Reference range</div>
                                <div class="enc-range">${range}${t.units ? ' ' + esc(t.units) : ''}</div>
                            </div>` : ''}
                            ${(t.low_meaning || t.high_meaning) ? `
                            <div class="enc-section">
                                <div class="enc-section-title">What abnormal results mean</div>
                                <div class="enc-status-grid">
                                    ${t.low_meaning  ? `<div class="enc-status-box low"><span class="enc-dir">&#9660; Low</span>${esc(t.low_meaning)}</div>`  : '<div></div>'}
                                    ${t.high_meaning ? `<div class="enc-status-box high"><span class="enc-dir">&#9650; High</span>${esc(t.high_meaning)}</div>` : '<div></div>'}
                                </div>
                            </div>` : ''}
                        </div>
                    </div>`;
                }).join('');

                return `
                    <div class="section-heading mb-3"><div class="section-title">${esc(cat)}</div></div>
                    ${items}
                    <div style="height:var(--sp-3)"></div>
                `;
            }).join('');

            contentEl.innerHTML = `
                <div class="page-header">
                    <div class="page-title">Encyclopedia</div>
                    <div class="page-subtitle">Plain-English guide to your blood tests</div>
                </div>
                ${sections}
            `;

        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- AI Reports History -------------------------------------- */

    /**
     * Render a single report list item row.
     * @param {object} r
     * @returns {string}
     */
    const renderReportItem = r => {
        const typeLabel = r.analysis_type === 'history' ? 'Full History & Trends' : 'Single Session';
        const dateLabel = r.analysis_type === 'history'
            ? 'All test sessions'
            : (r.test_date ? fmtDate(r.test_date) : 'Unknown date');
        const labLabel = r.lab_name ? ` \u2013 ${r.lab_name}` : '';
        const created  = r.created_at ? new Date(r.created_at).toLocaleString('en-AU', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
        const costStr  = r.cost_usd != null ? `$${Number(r.cost_usd).toFixed(4)}` : '';
        const tokStr   = r.tokens_used ? r.tokens_used.toLocaleString() + ' tokens' : '';
        const modelStr = r.model_name || '';

        return `
            <div class="report-item">
                <div class="report-item-body" onclick="App.viewReport(${r.id})">
                    <div class="report-item-type">${esc(typeLabel)}</div>
                    <div class="report-item-date">${esc(dateLabel)}${esc(labLabel)}</div>
                    <div class="report-item-meta">
                        <span>${esc(created)}</span>
                        ${modelStr ? `<span class="report-meta-pill">${esc(modelStr)}</span>` : ''}
                        ${tokStr   ? `<span class="report-meta-pill">${esc(tokStr)}</span>` : ''}
                        ${costStr  ? `<span class="report-meta-pill">${esc(costStr)}</span>` : ''}
                    </div>
                </div>
                <button class="report-delete-btn" onclick="App.confirmDeleteReport(${r.id})" aria-label="Delete report">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                </button>
            </div>
        `;
    };

    /**
     * Render the saved AI analysis reports list with generation controls.
     */
    Views.reports = async () => {
        contentEl.innerHTML = renderLoading();

        try {
            const [data, tests] = await Promise.all([
                api('api/reports.php', { noCache: true }),
                api('api/blood-tests.php'),
            ]);
            const reports   = data.reports || [];
            const sessions  = Array.isArray(tests) ? tests : [];
            const selectedModel = getAiReportModel();
            const selectedThinking = getAiThinkingLevel();

            const testOptions = sessions.map(t =>
                `<option value="${esc(t.id)}">${fmtDate(t.test_date)} \u2013 ${esc(t.lab_name || 'Unknown lab')}</option>`
            ).join('');
            const modelOptions = AI_REPORT_MODELS.map(model =>
                `<option value="${esc(model.id)}"${model.id === selectedModel ? ' selected' : ''}>${esc(model.label)} - ${esc(model.detail)}</option>`
            ).join('');
            const thinkingOptions = AI_THINKING_LEVELS.map(level =>
                `<option value="${esc(level.id)}"${level.id === selectedThinking ? ' selected' : ''}>${esc(level.label)} - ${esc(level.detail)}</option>`
            ).join('');

            const sessionPicker = sessions.length ? `
                <section class="report-action-block report-action-block-secondary">
                    <div class="report-action-copy">
                        <div>
                            <div class="report-action-title">Single session report</div>
                            <p class="generate-desc">Review one pathology session with historical context for the markers measured that day.</p>
                        </div>
                    </div>
                    <label class="form-label" for="analyse-session-select">Session to analyse</label>
                    <div class="generate-session-row">
                        <select class="form-input" id="analyse-session-select">${testOptions}</select>
                        <button class="btn btn-primary generate-session-btn" onclick="App.analyseSelectedSession()">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3m-3.27-6.73-2.12 2.12M7.39 16.61l-2.12 2.12m0-12.85 2.12 2.12M16.61 16.61l2.12 2.12"/></svg>
                            Generate Session Report
                        </button>
                    </div>
                </section>` : '';

            const reportsList = reports.length
                ? `<div class="reports-list card">${reports.map(renderReportItem).join('')}</div>`
                : `<div class="card card-body reports-empty-state">No saved reports yet. Generate your first analysis above.</div>`;

            contentEl.innerHTML = `
                <div class="page-header">
                    <div class="page-title">AI Reports</div>
                    <div class="page-subtitle">${reports.length} saved ${reports.length === 1 ? 'analysis' : 'analyses'}</div>
                </div>

                <div class="card card-body mb-3">
                    <div class="form-group ai-context-field">
                        <label class="form-label" for="ai-medical-context">Medical history and health context</label>
                        <textarea id="ai-medical-context" class="form-textarea ai-context-textarea" placeholder="Relevant diagnoses, medications, symptoms, diet, supplements, family history, recent illness, training load, or other context for AI reports.">${esc(getAiMedicalContext())}</textarea>
                        <div class="form-hint">Saved on this device and included with generated AI report prompts.</div>
                    </div>
                    <div class="report-settings-grid">
                        <div class="form-group">
                            <label class="form-label" for="ai-report-model">Model</label>
                            <select class="form-input" id="ai-report-model">${modelOptions}</select>
                            <div class="form-hint">Used for newly generated reports only.</div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ai-thinking-level">Thinking level</label>
                            <select class="form-input" id="ai-thinking-level">${thinkingOptions}</select>
                            <div class="form-hint">Controls report depth and prompt guidance.</div>
                        </div>
                    </div>
                    <div class="reports-generate-header">
                        <div class="section-title">Generate reports</div>
                        <div class="form-hint">New reports are saved below.</div>
                    </div>
                    <div class="report-action-stack">
                        <section class="report-action-block report-action-block-primary">
                            <div class="report-action-copy">
                                <div>
                                    <div class="report-action-title">Full history and trends report</div>
                                    <p class="generate-desc">Analyse every recorded session and identify changes over time.</p>
                                </div>
                            </div>
                            <button class="btn btn-ai btn-full btn-icon-label" onclick="App.analyseHistory()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3m-3.27-6.73-2.12 2.12M7.39 16.61l-2.12 2.12m0-12.85 2.12 2.12M16.61 16.61l2.12 2.12"/></svg>
                                Generate Full History Report
                            </button>
                        </section>
                        ${sessionPicker}
                        <section class="report-action-block report-utility-block">
                            <div class="report-action-copy">
                                <div>
                                    <div class="report-action-title">Prompt data export</div>
                                    <p class="generate-desc">Copy the raw history data for use outside HealthVault. This does not generate or save a report.</p>
                                </div>
                            </div>
                            <button class="btn btn-ghost btn-full btn-icon-label" onclick="App.copyHistoryForAi()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                Copy Data Only
                            </button>
                        </section>
                    </div>
                </div>

                ${reportsList}
            `;

            const contextField = $('#ai-medical-context');
            if (contextField) {
                contextField.addEventListener('input', event => {
                    saveAiMedicalContext(event.target.value);
                });
            }
            const modelField = $('#ai-report-model');
            if (modelField) {
                modelField.addEventListener('change', event => {
                    saveAiPreference(AI_MODEL_STORAGE_KEY, event.target.value);
                });
            }
            const thinkingField = $('#ai-thinking-level');
            if (thinkingField) {
                thinkingField.addEventListener('change', event => {
                    saveAiPreference(AI_THINKING_STORAGE_KEY, event.target.value);
                });
            }
        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /* ---- Add Test Results ----------------------------------------- */

    /**
     * Render the multi-step "Add Results" form.
     */
    Views.add = async () => {
        contentEl.innerHTML = renderLoading();

        try {
            const allTypes = await api('api/test-types.php?all=1');
            renderAddStep1(allTypes);
        } catch (err) {
            contentEl.innerHTML = renderError(err.message);
        }
    };

    /**
     * Step 1: Test metadata (date, lab, doctor).
     * @param {object} allTypes  Category → test list map
     */
    const renderAddStep1 = allTypes => {
        const today = new Date().toISOString().split('T')[0];

        contentEl.innerHTML = `
            <div class="page-header">
                <div class="page-title">Add Results</div>
                <div class="page-subtitle">Step 1 of 3 — Test details</div>
            </div>

            <div class="card card-body">
                <div class="form-group">
                    <label class="form-label" for="add-date">Test date *</label>
                    <input id="add-date" type="date" class="form-input" value="${today}" max="${today}" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="add-lab">Laboratory</label>
                    <input id="add-lab" type="text" class="form-input" placeholder="e.g. Melbourne Pathology" value="Melbourne Pathology">
                </div>
                <div class="form-group">
                    <label class="form-label" for="add-doctor">Referring doctor</label>
                    <input id="add-doctor" type="text" class="form-input" placeholder="e.g. Dr Smith">
                </div>
                <div class="form-group">
                    <label class="form-label" for="add-ref">Lab reference</label>
                    <input id="add-ref" type="text" class="form-input" placeholder="Optional">
                </div>
                <div class="form-group">
                    <label class="form-label" for="add-notes">Notes</label>
                    <textarea id="add-notes" class="form-textarea" placeholder="Any additional notes"></textarea>
                </div>

                <button class="btn btn-primary btn-full" onclick="App.addStep2()">
                    Choose Tests &rarr;
                </button>
            </div>
        `;

        // Store allTypes for next step
        window.__addTypes = allTypes;
    };

    /**
     * Step 2: Select which test panels to enter results for.
     */
    window.addStep2Data = {};

    const renderAddStep2 = () => {
        const date   = $('#add-date');
        const lab    = $('#add-lab');
        const doctor = $('#add-doctor');
        const ref    = $('#add-ref');
        const notes  = $('#add-notes');

        if (!date?.value) { toastError('Please select a test date.'); return; }

        window.addStep2Data = {
            test_date:        date.value,
            lab_name:         lab?.value.trim() || '',
            referring_doctor: doctor?.value.trim() || '',
            lab_reference:    ref?.value.trim() || '',
            notes:            notes?.value.trim() || '',
        };

        const allTypes = window.__addTypes || {};
        const categories = Object.keys(allTypes);

        if (!categories.length) {
            toastError('No test types available – check API.');
            return;
        }

        const checkboxes = categories.map(cat => {
            const slugCat = cat.replace(/[^a-zA-Z0-9]/g, '_');
            return `
            <div style="margin-bottom:var(--sp-3)">
                <div class="form-label" style="margin-bottom:var(--sp-2)">${esc(cat)}</div>
                ${allTypes[cat].map(t =>
                    `<div class="form-check">
                        <input type="checkbox" class="check-input test-panel-check" id="chk-${esc(t.test_code)}" value="${esc(t.test_code)}">
                        <label class="check-label" for="chk-${esc(t.test_code)}">${esc(t.name)}</label>
                    </div>`
                ).join('')}
            </div>`;
        }).join('');

        contentEl.innerHTML = `
            <div class="page-header">
                <div class="page-title">Add Results</div>
                <div class="page-subtitle">Step 2 of 3 — Select tests performed</div>
            </div>

            <div class="card card-body">
                <p class="text-muted" style="margin-bottom:var(--sp-4)">Tick every test that was included in your results.</p>
                ${checkboxes}
                <button class="btn btn-primary btn-full" onclick="App.addStep3()">Enter Values &rarr;</button>
                <button class="btn btn-ghost btn-full mt-1" onclick="App.addBack1()">&#8592; Back</button>
            </div>
        `;

        window.__addTypes = allTypes;
    };

    /**
     * Step 3: Enter numeric values for the selected tests.
     */
    const renderAddStep3 = () => {
        const checked = [...$$('.test-panel-check:checked')].map(c => c.value);
        if (!checked.length) { toastError('Please select at least one test.'); return; }

        const allTypes = window.__addTypes || {};
        const allFlat = Object.values(allTypes).flat();
        const selected = allFlat.filter(t => checked.includes(t.test_code));

        const fields = selected.map(t => `
            <div class="result-input-row">
                <div class="result-input-label">
                    ${esc(t.name)}
                    <small>${t.ref_low !== null || t.ref_high !== null ? 'Ref: ' + fmtRef({ ref_range_low: t.ref_low, ref_range_high: t.ref_high, ref_range_text: null }) : ''}</small>
                </div>
                <input type="number" step="any" class="result-input-field" data-code="${esc(t.test_code)}" placeholder="—">
                <div class="result-input-units">${t.units ? esc(t.units) : ''}</div>
            </div>
        `).join('');

        contentEl.innerHTML = `
            <div class="page-header">
                <div class="page-title">Add Results</div>
                <div class="page-subtitle">Step 3 of 3 — Enter values</div>
            </div>

            <div class="card card-body">
                <p class="text-muted" style="margin-bottom:var(--sp-3)">Enter the value for each test. Leave blank to skip.</p>
                ${fields}
                <div style="margin-top:var(--sp-4)">
                    <button class="btn btn-primary btn-full" onclick="App.saveResults()">Save Results</button>
                    <button class="btn btn-ghost btn-full mt-1" onclick="App.addBack2()">&#8592; Back</button>
                </div>
            </div>
        `;

        window.__addSelected = selected;
    };

    /* ── Global App Namespace ────────────────────────────────────── */

    /** Public methods used by inline onclick handlers. */
    window.App = {

        /** Route to trend detail for a test code. */
        goTrend: code => { location.hash = `#/trends/${encodeURIComponent(code)}`; },

        /** Step navigation. */
        addStep2:  renderAddStep2,
        addStep3:  renderAddStep3,
        addBack1:  () => { contentEl.innerHTML = ''; Views.add(); },
        addBack2:  renderAddStep2,

        /** Toggle an encyclopedia item open/closed. */
        toggleEncItem: header => {
            const item = header.closest('.enc-item');
            if (item) item.classList.toggle('is-open');
        },

        /** Confirm and delete a blood test session. */
        confirmDeleteTest: id => {
            showModal(`
                <div style="padding:var(--sp-6)">
                    <div class="card-title" style="margin-bottom:var(--sp-3)">Delete this test session?</div>
                    <p class="text-muted" style="margin-bottom:var(--sp-5)">This will permanently remove the session and all its results. This cannot be undone.</p>
                    <div class="flex-row">
                        <button class="btn btn-ghost flex-1" onclick="App.closeModal()">Cancel</button>
                        <button class="btn btn-primary flex-1" style="background:var(--clr-high)" onclick="App.deleteTest(${id})">Delete</button>
                    </div>
                </div>
            `);
        },

        closeModal: hideModal,

        /** View a stored AI report in the modal. */
        viewReport: async id => {
            showModal(`
                <div class="ai-panel">
                    <div class="ai-panel-header">
                        <div class="ai-panel-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3m-3.27-6.73-2.12 2.12M7.39 16.61l-2.12 2.12m0-12.85 2.12 2.12M16.61 16.61l2.12 2.12"/></svg>
                        </div>
                        <div class="ai-panel-header-text">
                            <div class="ai-panel-title">AI Report</div>
                            <div class="ai-panel-subtitle">Saved analysis</div>
                        </div>
                        <button class="modal-close-btn" onclick="App.closeModal()" aria-label="Close">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </div>
                    <div class="ai-panel-body" id="ai-body">
                        <div class="ai-loading">
                            <div class="spinner" style="border-top-color:var(--clr-ai)"></div>
                            <div class="ai-loading-text">Loading report…</div>
                        </div>
                    </div>
                </div>
            `);
            try {
                const res = await api(`api/reports.php?id=${id}`, { noCache: true });
                const body = $('#ai-body');
                if (!body) return;
                const r = res.report;
                const heading = r.analysis_type === 'history'
                    ? 'Full History Analysis'
                    : `Test Date: ${fmtDate(r.test_date)}${r.lab_name ? ' · ' + r.lab_name : ''}`;
                body.innerHTML = `
                    <div class="ai-report-heading">${esc(heading)}</div>
                    <div class="ai-content">${renderMarkdown(r.analysis || '')}</div>
                    <div class="ai-meta-row">
                        <span>${esc(r.model_name || '')}</span>
                        <span>${r.tokens_used ? r.tokens_used.toLocaleString() + ' tokens' : ''}</span>
                        ${r.cost_usd != null ? `<span>$${Number(r.cost_usd).toFixed(4)}</span>` : ''}
                    </div>
                    <div class="ai-note-box">
                        This analysis is provided for general information only and is not a substitute for professional medical advice. Always consult your doctor about your results.
                    </div>
                `;
            } catch (err) {
                const body = $('#ai-body');
                if (body) body.innerHTML = renderError(err.message || 'Failed to load report.');
            }
        },

        /** Confirm and delete a saved AI report. */
        confirmDeleteReport: id => {
            showModal(`
                <div style="padding:var(--sp-6)">
                    <div class="card-title" style="margin-bottom:var(--sp-3)">Delete this report?</div>
                    <p class="text-muted" style="margin-bottom:var(--sp-5)">This will permanently remove the saved AI analysis. This cannot be undone.</p>
                    <div class="flex-row">
                        <button class="btn btn-ghost flex-1" onclick="App.closeModal()">Cancel</button>
                        <button class="btn btn-primary flex-1" style="background:var(--clr-high)" onclick="App.deleteReport(${id})">Delete</button>
                    </div>
                </div>
            `);
        },

        /** Delete a saved AI report. */
        deleteReport: async id => {
            hideModal();
            try {
                await api(`api/reports.php?id=${id}`, { method: 'DELETE', noCache: true });
                bustCache('api/reports.php');
                location.hash = '#/reports';
            } catch (err) {
                toastError(err.message || 'Could not delete report.');
            }
        },

        /** Read the session selector and trigger single-session analysis. */
        analyseSelectedSession: () => {
            const select = $('#analyse-session-select');
            const id = select ? parseInt(select.value, 10) : null;
            if (!id) { toastError('Please select a session.'); return; }
            App.analyseTest(id);
        },

        /** Trigger AI analysis for the full test history (all sessions). */
        analyseHistory: async () => {
            const selectedModel = getAiReportModel();
            const selectedModelLabel = AI_REPORT_MODELS.find(model => model.id === selectedModel)?.label || selectedModel;

            showModal(`
                <div class="ai-panel">
                    <div class="ai-panel-header">
                        <div class="ai-panel-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3m-3.27-6.73-2.12 2.12M7.39 16.61l-2.12 2.12m0-12.85 2.12 2.12M16.61 16.61l2.12 2.12"/></svg>
                        </div>
                        <div class="ai-panel-header-text">
                            <div class="ai-panel-title">Full History Analysis</div>
                            <div class="ai-panel-subtitle">Powered by ${esc(selectedModelLabel)} - reviewing all sessions &amp; trends</div>
                        </div>
                        <button class="modal-close-btn" onclick="App.closeModal()" aria-label="Close">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </div>
                    <div class="ai-panel-body" id="ai-body">
                        <div class="ai-loading">
                            <div class="spinner" style="border-top-color:var(--clr-ai)"></div>
                            <div class="ai-loading-text">Analysing your full history and trends…</div>
                        </div>
                    </div>
                </div>
            `);

            try {
                const res  = await api('api/analyse.php', {
                    method:  'POST',
                    body:    {
                        blood_test_id: null,
                        medical_context: getAiMedicalContext(),
                        model: selectedModel,
                        thinking_level: getAiThinkingLevel(),
                    },
                    noCache: true,
                });
                const body = $('#ai-body');
                if (!body) return;
                bustCache('api/reports.php');

                body.innerHTML = `
                    <div class="ai-report-heading">Full History &amp; Trends Analysis</div>
                    <div class="ai-content">${renderMarkdown(res.analysis || 'No analysis available.')}</div>
                    <div class="ai-meta-row">
                        <span>${esc(res.model || '')}</span>
                        <span>${res.tokens ? res.tokens.toLocaleString() + ' tokens' : ''}</span>
                        ${res.cost_usd != null ? `<span>$${Number(res.cost_usd).toFixed(4)}</span>` : ''}
                    </div>
                    <div class="ai-note-box">
                        This analysis is provided for general information only and is not a substitute for professional medical advice. Always consult your doctor about your results.
                    </div>
                `;
            } catch (err) {
                const body = $('#ai-body');
                if (body) body.innerHTML = renderError(err.message || 'Analysis failed. Please try again.');
            }
        },

        /** Copy the full blood test results history to the clipboard formatted for AI prompts. */
        copyHistoryForAi: async () => {
            const btn = document.querySelector('button[onclick="App.copyHistoryForAi()"]');
            const originalHtml = btn ? btn.innerHTML : '';
            
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = `<span class="spinner spinner-inline spinner-primary"></span> Loading...`;
            }

            try {
                const [trendsRes, sessionsRes] = await Promise.all([
                    api('api/trends.php'),
                    api('api/blood-tests.php')
                ]);

                const trends = (trendsRes && trendsRes.data) || trendsRes || {};
                const sessions = (sessionsRes && sessionsRes.data) || sessionsRes || [];
                
                const sessionMap = {};
                if (Array.isArray(sessions)) {
                    sessions.forEach(s => {
                        sessionMap[s.id] = s;
                    });
                }

                const sessionsGrouped = {};

                Object.values(trends).forEach(categoryTrends => {
                    if (!Array.isArray(categoryTrends)) return;
                    categoryTrends.forEach(trend => {
                        const catName = trend.category || 'Other';
                        const testName = trend.test_name;
                        const units = trend.units;

                        if (!Array.isArray(trend.data)) return;
                        trend.data.forEach(reading => {
                            const btId = reading.blood_test_id;
                            if (!sessionsGrouped[btId]) {
                                const sMeta = sessionMap[btId] || {};
                                sessionsGrouped[btId] = {
                                    date: reading.test_date,
                                    lab: sMeta.lab_name || 'Unknown Laboratory',
                                    notes: sMeta.notes || '',
                                    categories: {}
                                };
                            }
                            if (!sessionsGrouped[btId].categories[catName]) {
                                sessionsGrouped[btId].categories[catName] = [];
                            }
                            sessionsGrouped[btId].categories[catName].push({
                                name: testName,
                                value: reading.value_text,
                                units: units,
                                flag: reading.flag,
                                ref: reading.ref_range_text
                            });
                        });
                    });
                });

                const sortedSessions = Object.values(sessionsGrouped).sort((a, b) => a.date.localeCompare(b.date));

                let markdown = '# Blood Test Results History\n\n';

                if (sortedSessions.length === 0) {
                    markdown += 'No blood test results found.';
                } else {
                    sortedSessions.forEach(session => {
                        markdown += `## Session: ${session.date}\n`;
                        markdown += `- **Laboratory**: ${session.lab}\n`;
                        if (session.notes) {
                            markdown += `- **Notes**: ${session.notes}\n`;
                        }
                        markdown += `\n`;

                        Object.keys(session.categories).sort().forEach(cat => {
                            markdown += `### ${cat}\n`;
                            session.categories[cat].forEach(r => {
                                const flagStr = r.flag ? ` (Flag: ${r.flag})` : '';
                                const refStr = r.ref ? ` [Reference Range: ${r.ref}]` : '';
                                markdown += `- ${r.name}: ${r.value} ${r.units}${flagStr}${refStr}\n`;
                            });
                            markdown += `\n`;
                        });
                    });
                }

                const copyText = async (text) => {
                    if (navigator.clipboard && window.isSecureContext) {
                        await navigator.clipboard.writeText(text);
                    } else {
                        const textArea = document.createElement("textarea");
                        textArea.value = text;
                        textArea.style.position = "fixed";
                        textArea.style.left = "-9999px";
                        textArea.style.top = "-9999px";
                        document.body.appendChild(textArea);
                        textArea.focus();
                        textArea.select();
                        try {
                            const successful = document.execCommand('copy');
                            if (!successful) throw new Error('execCommand copy returned false');
                        } finally {
                            textArea.remove();
                        }
                    }
                };

                await copyText(markdown);
                showToast('Full history copied to clipboard!');
            } catch (err) {
                toastError(err.message || 'Failed to copy data.');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
            }
        },

        /** Delete a blood test session. */
        deleteTest: async id => {
            hideModal();
            try {
                await api(`api/blood-tests.php?id=${id}`, { method: 'DELETE', noCache: true });
                bustCache('api/blood-tests.php');
                App.latestTest = null;
                App.tests = [];
                location.hash = '#/history';
            } catch (err) {
                toastError(err.message || 'Could not delete test session.');
            }
        },

        /** Save new test results (step 3). */
        saveResults: async () => {
            const selected = window.__addSelected || [];
            const meta     = window.addStep2Data || {};

            const results = [];
            selected.forEach(t => {
                const input = $(`[data-code="${t.test_code}"]`);
                if (!input) return;
                const raw = input.value.trim();
                if (raw === '') return;
                const val = parseFloat(raw);
                if (isNaN(val)) return;

                let flag = '';
                if (t.ref_high !== null && val > t.ref_high) flag = 'H';
                else if (t.ref_low !== null && val < t.ref_low) flag = 'L';

                results.push({
                    test_code:      t.test_code,
                    value_numeric:  val,
                    value_text:     raw,
                    flag:           flag,
                    ref_range_low:  t.ref_low,
                    ref_range_high: t.ref_high,
                    units:          t.units || '',
                });
            });

            if (!results.length) { toastError('No values entered.'); return; }

            try {
                const body = { ...meta, results };
                await api('api/blood-tests.php', { method: 'POST', body, noCache: true });
                bustCache('api/blood-tests.php');
                bustCache('api/trends.php');
                App.latestTest = null;
                location.hash = '#/history';
            } catch (err) {
                toastError(err.message || 'Failed to save results. Please try again.');
            }
        },

        /** Trigger AI analysis for a blood test session. */
        analyseTest: async bloodTestId => {
            showModal(`
                <div class="ai-panel">
                    <div class="ai-panel-header">
                        <div class="ai-panel-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3m-3.27-6.73-2.12 2.12M7.39 16.61l-2.12 2.12m0-12.85 2.12 2.12M16.61 16.61l2.12 2.12"/></svg>
                        </div>
                        <div class="ai-panel-header-text">
                            <div class="ai-panel-title">AI Analysis</div>
                            <div class="ai-panel-subtitle">Powered by Gemini – for informational purposes only</div>
                        </div>
                        <button class="modal-close-btn" onclick="App.closeModal()" aria-label="Close">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </div>
                    <div class="ai-panel-body" id="ai-body">
                        <div class="ai-loading">
                            <div class="spinner" style="border-top-color:var(--clr-ai)"></div>
                            <div class="ai-loading-text">Analysing your results…</div>
                        </div>
                    </div>
                </div>
            `);

            try {
                const res  = await api('api/analyse.php', {
                    method:  'POST',
                    body:    {
                        blood_test_id: bloodTestId,
                        medical_context: getAiMedicalContext(),
                        model: getAiReportModel(),
                        thinking_level: getAiThinkingLevel(),
                    },
                    noCache: true,
                });
                const body = $('#ai-body');
                if (!body) return;
                bustCache('api/reports.php');

                body.innerHTML = `
                    <div class="ai-content">${renderMarkdown(res.analysis || 'No analysis available.')}</div>
                    <div class="ai-meta-row">
                        <span>${esc(res.model || '')}</span>
                        <span>${res.tokens ? res.tokens.toLocaleString() + ' tokens' : ''}</span>
                        ${res.cost_usd != null ? `<span>$${Number(res.cost_usd).toFixed(4)}</span>` : ''}
                    </div>
                    <div class="ai-note-box">
                        This analysis is provided for general information only and is not a substitute for professional medical advice. Always consult your doctor about your results.
                    </div>
                `;
            } catch (err) {
                const body = $('#ai-body');
                if (body) body.innerHTML = renderError(err.message || 'Analysis failed. Please try again.');
            }
        },
    };

    /* ── Minimal Markdown renderer ───────────────────────────────── */

    /**
     * Convert a small subset of Markdown to safe HTML.
     * Handles: ##/### headings, **bold**, *italic*, bullets, line breaks.
     * All user-facing content is escaped first.
     *
     * @param {string} text
     * @returns {string}  HTML string (headings, paragraphs, lists, bold)
     */
    const renderMarkdown = text => {
        if (!text) return '';

        const lines   = text.split('\n');
        const out     = [];
        let inList    = false;

        const closePara = () => {
            if (inList) { out.push('</ul>'); inList = false; }
        };

        const processInline = str =>
            esc(str)
                .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
                .replace(/\*(.+?)\*/g, '<em>$1</em>');

        lines.forEach(line => {
            const trimmed = line.trim();

            if (!trimmed) {
                closePara();
                return;
            }

            if (/^###\s+/.test(trimmed)) {
                closePara();
                out.push(`<h3>${processInline(trimmed.replace(/^###\s+/, ''))}</h3>`);
                return;
            }

            if (/^##\s+/.test(trimmed)) {
                closePara();
                out.push(`<h2>${processInline(trimmed.replace(/^##\s+/, ''))}</h2>`);
                return;
            }

            if (/^[*-]\s+/.test(trimmed)) {
                if (!inList) { out.push('<ul>'); inList = true; }
                out.push(`<li>${processInline(trimmed.replace(/^[*-]\s+/, ''))}</li>`);
                return;
            }

            closePara();
            out.push(`<p>${processInline(trimmed)}</p>`);
        });

        closePara();
        return out.join('');
    };

    /* ── Empty state helper ──────────────────────────────────────── */

    /**
     * Render an empty state placeholder.
     * @param {string} title
     * @param {string} desc
     * @param {string} [link]
     * @param {string} [linkLabel]
     * @returns {string}
     */
    const renderEmpty = (title, desc, link, linkLabel) => `
        <div class="empty-state">
            <div class="empty-state-icon">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--clr-text-muted)" stroke-width="1.5">
                    <path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/>
                </svg>
            </div>
            <div class="empty-state-title">${esc(title)}</div>
            <div class="empty-state-desc">${esc(desc)}</div>
            ${link ? `<a href="${esc(link)}" class="btn btn-primary mt-3">${esc(linkLabel || 'Go')}</a>` : ''}
        </div>
    `;

    /**
     * Return a finite numeric value for charting, including lab threshold values.
     *
     * @param {object} row
     * @returns {number|null}
     */
    const chartValue = row => {
        if (!row || typeof row !== 'object') return null;

        const direct = row.value_numeric ?? row.value;
        if (direct !== null && direct !== undefined && direct !== '') {
            const parsed = parseFloat(direct);
            if (Number.isFinite(parsed)) return parsed;
        }

        const text = String(row.value_text ?? row.value ?? '').trim();
        const match = text.match(/^[<>]=?\s*(-?\d+(?:\.\d+)?)/);
        if (!match) return null;

        const threshold = parseFloat(match[1]);
        return Number.isFinite(threshold) ? threshold : null;
    };

    /**
     * Render a compact dashboard placeholder when a chart is not meaningful.
     *
     * @param {string} label
     * @returns {string}
     */
    const renderChartPlaceholder = label => `
        <div class="result-card-no-chart">
            <span>${esc(label)}</span>
        </div>
    `;

    /* ── Result Card renderer (Dashboard) ───────────────────────── */

    /**
     * Render a single result card for the dashboard grid.
     *
     * @param {object}          r          Result row from the latest test
     * @param {object|undefined} trendData  Matching trend object from api/trends.php
     * @returns {string}  HTML string
     */
    const renderResultCard = (r, trendData) => {
        const status   = r.status || resultStatus(r);
        const val      = r.value_numeric !== null
            ? fmtVal(r.value_numeric, r.decimals ?? 2)
            : (r.value_text ? esc(r.value_text) : '&mdash;');
        const refStr   = fmtRef(r);
        const hasRef   = r.ref_range_low !== null || r.ref_range_high !== null;
        const histPts  = trendData?.data || [];
        const numericPts = histPts
            .map(p => ({ ...p, value: chartValue(p) }))
            .filter(p => p.value !== null);
        const hasTrend = numericPts.length >= 2;
        const currentValue = chartValue(r);

        // Historical min/max across all readings for this marker
        const histVals = numericPts.map(p => p.value);
        const histMin  = histVals.length ? Math.min(...histVals) : '';
        const histMax  = histVals.length ? Math.max(...histVals) : '';
        const sparkPts = hasTrend ? numericPts.slice(-10) : [];
        const hasReadings = histPts.length > 0;

        return `
        <div class="result-card status-${esc(status)}"
             id="result-${esc(attrSlug(r.test_code || r.test_name || 'test'))}"
             data-test-filter="${esc(`${r.test_name || ''} ${r.test_code || ''}`.toLowerCase())}"
             onclick="App.goTrend(${esc(JSON.stringify(r.test_code))})"
             title="View trend for ${esc(r.test_name || r.test_code)}">
            <div class="result-card-header">
                <div class="result-card-name">${esc(r.test_name || r.test_code)}</div>
                ${statusPill(status)}
            </div>
            <div class="result-card-value-row">
                <span class="result-card-value">${val}</span>
                <span class="result-card-units">${r.units ? esc(r.units) : ''}</span>
            </div>
            <div class="result-card-ref">${refStr ? 'Ref: ' + refStr + (r.units ? ' ' + esc(r.units) : '') : '&nbsp;'}</div>
            <div class="result-card-bullet-wrap">
                ${hasRef && currentValue !== null ? `<canvas class="bullet-canvas" height="40"
                    data-value="${currentValue}"
                    data-low="${r.ref_range_low ?? ''}"
                    data-high="${r.ref_range_high ?? ''}"
                    data-hist-min="${histMin}"
                    data-hist-max="${histMax}"
                    data-direction="${r.direction ?? 'range'}"></canvas>` : renderChartPlaceholder(currentValue === null ? 'Text result' : 'No reference range')}
            </div>
            <div class="result-card-spark-wrap">
                ${hasTrend ? `<canvas class="spark-canvas" height="96"
                    data-points='${esc(JSON.stringify(sparkPts))}'
                    data-low="${trendData?.ref_range_low ?? ''}"
                    data-high="${trendData?.ref_range_high ?? ''}"></canvas>` : renderChartPlaceholder(hasReadings ? 'Needs two numeric readings' : 'First reading')}
            </div>
            <div class="result-card-footer">
                <span class="result-card-readings">${hasTrend ? histPts.length + ' reading' + (histPts.length !== 1 ? 's' : '') : 'First reading'}</span>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
            </div>
        </div>`;
    };

    /* ── Dashboard Chart Manager (Chart.js) ──────────────────────── */

    /**
     * Manages Chart.js chart instances on the dashboard.
     * Instances are pushed into dashCharts[] and destroyed automatically
     * by the router on each navigation.
     */
    const Dashboard = {

        /** Initialise all bullet bars and sparklines in the current view. */
        initCharts() {
            $$('.bullet-canvas', contentEl).forEach(canvas => {
                const value     = canvas.dataset.value     !== '' ? parseFloat(canvas.dataset.value)     : null;
                const refLow    = canvas.dataset.low       !== '' ? parseFloat(canvas.dataset.low)       : null;
                const refHigh   = canvas.dataset.high      !== '' ? parseFloat(canvas.dataset.high)      : null;
                const histMin   = canvas.dataset.histMin   !== '' ? parseFloat(canvas.dataset.histMin)   : null;
                const histMax   = canvas.dataset.histMax   !== '' ? parseFloat(canvas.dataset.histMax)   : null;
                const direction = canvas.dataset.direction || 'range';
                const chart     = this.createBulletChart(canvas, value, refLow, refHigh, histMin, histMax, direction);
                if (chart) dashCharts.push(chart);
            });

            $$('.spark-canvas', contentEl).forEach(canvas => {
                const pts     = JSON.parse(canvas.dataset.points || '[]');
                const refLow  = canvas.dataset.low  !== '' ? parseFloat(canvas.dataset.low)  : null;
                const refHigh = canvas.dataset.high !== '' ? parseFloat(canvas.dataset.high) : null;
                const chart   = this.createSparkline(canvas, pts, refLow, refHigh);
                if (chart) dashCharts.push(chart);
            });
        },

        /** Initialise the live dashboard card filter. */
        initFilter() {
            const input = $('#dashboard-card-filter', contentEl);
            if (!input) return;

            const cards = $$('.result-card', contentEl);
            const categories = $$('.db-category', contentEl);
            const count = $('#dashboard-filter-count', contentEl);
            const empty = $('#dashboard-filter-empty', contentEl);

            const applyFilter = () => {
                const query = input.value.trim().toLowerCase();
                let visibleCount = 0;

                cards.forEach(card => {
                    const matches = query === '' || (card.dataset.testFilter || '').includes(query);
                    card.hidden = !matches;
                    if (matches) visibleCount++;
                });

                categories.forEach(category => {
                    const hasVisibleCards = Array.from(category.querySelectorAll('.result-card'))
                        .some(card => !card.hidden);
                    category.hidden = !hasVisibleCards;
                });

                if (count) {
                    count.textContent = `${visibleCount} result${visibleCount === 1 ? '' : 's'}`;
                }

                if (empty) {
                    empty.hidden = visibleCount > 0;
                }
            };

            input.addEventListener('input', applyFilter);
            applyFilter();
        },

        /** Scroll out-of-range alert links to their matching dashboard cards. */
        initAlertLinks() {
            $$('.db-alert-card-link', contentEl).forEach(link => {
                link.addEventListener('click', event => {
                    event.preventDefault();
                    const targetId = link.getAttribute('href')?.replace(/^#/, '');
                    const card = targetId ? document.getElementById(targetId) : null;
                    if (!card) return;

                    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    card.classList.add('is-anchored');
                    window.setTimeout(() => card.classList.remove('is-anchored'), 1400);
                });
            });
        },

        /**
         * Draw a rounded rectangle path on a 2d context.
         * Uses arcTo for broad browser compatibility.
         */
        roundRect(ctx, x, y, w, h, r) {
            if (w < 2 * r) r = w / 2;
            if (h < 2 * r) r = h / 2;
            if (w <= 0 || h <= 0) return;
            ctx.beginPath();
            ctx.moveTo(x + r, y);
            ctx.arcTo(x + w, y,     x + w, y + h, r);
            ctx.arcTo(x + w, y + h, x,     y + h, r);
            ctx.arcTo(x,     y + h, x,     y,     r);
            ctx.arcTo(x,     y,     x + w, y,     r);
            ctx.closePath();
        },

        /**
         * Create a horizontal bullet bar chart using Chart.js.
         * Draws three overlapping layers via an afterDraw plugin:
         *   - Grey band: historical min/max across all readings
         *   - Green band: lab reference range
         *   - Coloured dot: current reading value
         *
         * @param {HTMLCanvasElement} canvas
         * @param {number|null} value
         * @param {number|null} refLow
         * @param {number|null} refHigh
         * @param {number|null} histMin
         * @param {number|null} histMax
         * @returns {Chart|null}
         */
        createBulletChart(canvas, value, refLow, refHigh, histMin, histMax, direction) {
            if (value === null || isNaN(value)) return null;

            // Calculate display range from all known values
            const allVals = [value];
            if (refLow  !== null && !isNaN(refLow))  allVals.push(refLow);
            if (refHigh !== null && !isNaN(refHigh)) allVals.push(refHigh);
            if (histMin !== null && !isNaN(histMin)) allVals.push(histMin);
            if (histMax !== null && !isNaN(histMax)) allVals.push(histMax);

            const rawMin = Math.min(...allVals);
            const rawMax = Math.max(...allVals);
            const spread = rawMax - rawMin || Math.abs(value) * 0.2 || 1;
            const pad    = spread * 0.18;
            const xMin   = rawMin - pad;
            const xMax   = rawMax + pad;

            // Status-based dot colour
            let dotClr = '#17B0BD';
            if      (refHigh !== null && value > refHigh) dotClr = '#DC2626';
            else if (refLow  !== null && value < refLow)  dotClr = '#2563EB';
            else if (refLow  !== null || refHigh !== null) dotClr = '#16A34A';

            // Capture all variables needed inside the plugin closure
            const self = this;
            const cv   = value;
            const rLo  = refLow;
            const rHi  = refHigh;
            const hMin = histMin;
            const hMax = histMax;
            const dc   = dotClr;
            const dir  = direction;

            return new Chart(canvas, {
                type: 'bar',
                data: {
                    // Invisible placeholder keeps Chart.js happy and defines the x scale
                    labels: [''],
                    datasets: [{
                        data: [[xMin, xMax]],
                        backgroundColor: 'transparent',
                        borderColor: 'transparent',
                        barThickness: 1,
                    }],
                },
                plugins: [{
                    id: 'bulletDraw',
                    afterDraw(chart) {
                        const ctx    = chart.ctx;
                        const xScale = chart.scales.x;
                        if (!xScale) return;
                        const area = chart.chartArea;
                        const yMid = area.top + (area.bottom - area.top) / 2;

                        // Layer 1: historical range band (tallest, lightest)
                        if (hMin !== null && hMax !== null && !isNaN(hMin) && !isNaN(hMax) && hMin !== hMax) {
                            const x1 = xScale.getPixelForValue(hMin);
                            const x2 = xScale.getPixelForValue(hMax);
                            ctx.save();
                            self.roundRect(ctx, x1, yMid - 12, x2 - x1, 24, 5);
                            ctx.fillStyle   = 'rgba(148,163,184,0.22)';
                            ctx.fill();
                            ctx.strokeStyle = 'rgba(148,163,184,0.45)';
                            ctx.lineWidth   = 1;
                            ctx.stroke();
                            ctx.restore();
                        }

                        // Layer 2: reference range band (narrower, solid green)
                        if (rLo !== null || rHi !== null) {
                            const rx1 = xScale.getPixelForValue(rLo ?? xMin);
                            const rx2 = xScale.getPixelForValue(rHi ?? xMax);
                            ctx.save();
                            self.roundRect(ctx, rx1, yMid - 7, rx2 - rx1, 14, 4);
                            ctx.fillStyle   = 'rgba(22, 163, 74, 0.18)';
                            ctx.fill();
                            ctx.strokeStyle = 'rgba(22, 163, 74, 0.50)';
                            ctx.lineWidth   = 1;
                            ctx.stroke();

                            // Layer 2b: dots at each end to indicate direction of better (green) vs worse (red)
                            const drawDot = (x, color) => {
                                ctx.beginPath();
                                ctx.arc(x, yMid, 8, 0, Math.PI * 2);
                                ctx.fillStyle = color;
                                ctx.fill();
                                ctx.strokeStyle = '#ffffff';
                                ctx.lineWidth = 1.5;
                                ctx.stroke();
                            };

                            if (dir === 'lower') {
                                drawDot(rx1, '#16A34A'); // Green for better (low)
                                drawDot(rx2, '#DC2626'); // Red for worse (high)
                            } else if (dir === 'higher') {
                                drawDot(rx1, '#DC2626'); // Red for worse (low)
                                drawDot(rx2, '#16A34A'); // Green for better (high)
                            } else {
                                // Standard range: both ends are boundaries where going past is bad (red)
                                if (rLo !== null) drawDot(rx1, '#DC2626');
                                if (rHi !== null) drawDot(rx2, '#DC2626');
                            }

                            ctx.restore();
                        }

                        // Layer 3: current value dot
                        const xPx = xScale.getPixelForValue(cv);
                        ctx.save();
                        ctx.shadowColor = dc + '55';
                        ctx.shadowBlur  = 5;
                        ctx.beginPath();
                        ctx.arc(xPx, yMid, 9, 0, Math.PI * 2);
                        ctx.fillStyle   = '#ffffff';
                        ctx.fill();
                        ctx.shadowBlur  = 0;
                        ctx.strokeStyle = dc;
                        ctx.lineWidth   = 2.5;
                        ctx.stroke();
                        ctx.beginPath();
                        ctx.arc(xPx, yMid, 4.5, 0, Math.PI * 2);
                        ctx.fillStyle = dc;
                        ctx.fill();
                        ctx.restore();
                    },
                }],
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: { duration: 300 },
                    plugins: {
                        legend:  { display: false },
                        tooltip: { enabled: false },
                    },
                    scales: {
                        x: {
                            min:  xMin,
                            max:  xMax,
                            grid: { color: 'rgba(0,0,0,0.06)', drawTicks: false },
                            border: { display: false },
                            ticks: {
                                color: '#6B7F93',
                                font:  { size: 9 },
                                maxTicksLimit: 5,
                                padding: 2,
                            },
                        },
                        y: { display: false },
                    },
                    layout: { padding: { top: 8, bottom: 2, left: 4, right: 4 } },
                },
            });
        },

        /**
         * Create a compact sparkline trend chart using Chart.js.
         * Renders a reference range fill band (if available) and a colour-coded trend line.
         *
         * @param {HTMLCanvasElement} canvas
         * @param {Array<{date:string, value:number, flag:string}>} pts
         * @param {number|null} refLow
         * @param {number|null} refHigh
         * @returns {Chart|null}
         */
        createSparkline(canvas, pts, refLow, refHigh) {
            if (!pts || pts.length < 2) return null;

            const dataPoints = pts.map(p => {
                const d = new Date(p.date + 'T00:00:00');
                return {
                    x: d.getTime(),
                    y: chartValue(p),
                    date: d,
                };
            }).filter(pt => pt.y !== null);

            if (dataPoints.length < 2) return null;

            const timestamps = dataPoints.map(pt => pt.x);
            const minTime = Math.min(...timestamps);
            const maxTime = Math.max(...timestamps);

            const datasets = [];

            // Reference range fill (two boundary lines with fill between them)
            if (refLow !== null && !isNaN(refLow) && refHigh !== null && !isNaN(refHigh)) {
                datasets.push({
                    label: 'Ref High',
                    data:  dataPoints.map(pt => ({ x: pt.x, y: refHigh })),
                    borderColor:     'transparent',
                    backgroundColor: 'rgba(22,163,74,0.10)',
                    fill: '+1',
                    pointRadius: 0,
                    tension: 0,
                    borderWidth: 0,
                });
                datasets.push({
                    label: 'Ref Low',
                    data:  dataPoints.map(pt => ({ x: pt.x, y: refLow })),
                    borderColor:     'rgba(22,163,74,0.40)',
                    backgroundColor: 'transparent',
                    fill: false,
                    pointRadius: 0,
                    tension: 0,
                    borderDash:  [4, 4],
                    borderWidth: 1,
                });
            }

            // Colour-coded data points
            const ptColors = dataPoints.map(pt => {
                const v = pt.y;
                if (refHigh !== null && !isNaN(refHigh) && v > refHigh) return '#DC2626';
                if (refLow  !== null && !isNaN(refLow)  && v < refLow)  return '#2563EB';
                if (refLow  !== null || refHigh !== null) return '#16A34A';
                return '#17B0BD';
            });

            datasets.push({
                label: 'Value',
                data:  dataPoints,
                borderColor:          '#17B0BD',
                backgroundColor:      'transparent',
                pointBackgroundColor: '#ffffff',
                pointBorderColor:     ptColors,
                pointBorderWidth:     1.5,
                pointRadius:          3,
                pointHoverRadius:     5,
                tension:     0.35,
                fill:        false,
                borderWidth: 1.5,
            });

            return new Chart(canvas, {
                type: 'line',
                data: { datasets },
                options: {
                    responsive:          true,
                    maintainAspectRatio: false,
                    animation:           { duration: 300 },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            mode:      'index',
                            intersect: false,
                            filter:    item => item.dataset.label === 'Value',
                            callbacks: {
                                title: tooltipItems => {
                                    if (!tooltipItems.length) return '';
                                    const timestamp = tooltipItems[0].parsed.x;
                                    const d = new Date(timestamp);
                                    return d.toLocaleDateString('en-AU', { day: 'numeric', month: 'short', year: 'numeric' });
                                },
                                label: ctx => ctx.parsed.y != null ? String(ctx.parsed.y) : null,
                            },
                            backgroundColor: 'rgba(13,59,102,0.92)',
                            padding:         8,
                            cornerRadius:    6,
                            titleFont: { size: 10 },
                            bodyFont:  { size: 11, weight: '700' },
                        },
                    },
                    scales: {
                        x: {
                            type: 'linear',
                            min: minTime,
                            max: maxTime,
                            bounds: 'data',
                            offset: false,
                            grid: {
                                drawOnChartArea: false,
                                drawTicks: true,
                                color: 'rgba(0, 0, 0, 0.06)',
                                tickColor: 'rgba(0, 0, 0, 0.12)',
                                tickLength: 4
                            },
                            border: {
                                display: true,
                                color: 'rgba(0, 0, 0, 0.15)'
                            },
                            afterBuildTicks: function(scale) {
                                const start = new Date(minTime);
                                start.setDate(1);
                                start.setHours(0, 0, 0, 0);

                                if (start.getTime() < minTime) {
                                    start.setMonth(start.getMonth() + 1);
                                }

                                const ticks = [{ value: minTime }];
                                const cursor = new Date(start.getTime());

                                while (cursor.getTime() < maxTime) {
                                    ticks.push({ value: cursor.getTime() });
                                    cursor.setMonth(cursor.getMonth() + 1);
                                }

                                if (ticks[ticks.length - 1]?.value !== maxTime) {
                                    ticks.push({ value: maxTime });
                                }

                                scale.ticks.length = 0;
                                ticks.forEach(tick => scale.ticks.push(tick));
                            },
                            ticks: {
                                color: '#6B7F93',
                                font: { size: 9 },
                                maxRotation: 0,
                                padding: 2,
                                callback: function(value) {
                                    const d = new Date(value);
                                    if (value === minTime || value === maxTime || d.getMonth() === 0) {
                                        return d.getFullYear().toString().slice(-2);
                                    }
                                    return '';
                                }
                            }
                        },
                        y: {
                            grid:   { color: 'rgba(0,0,0,0.06)', drawTicks: false },
                            border: { display: false },
                            ticks:  {
                                color: '#6B7F93',
                                font:  { size: 9 },
                                maxTicksLimit: 3,
                                padding: 3,
                            },
                        },
                    },
                    layout: { padding: { top: 4, bottom: 2, left: 0, right: 0 } },
                },
            });
        },
    };

    /* ── MiniChart – canvas trend renderer ───────────────────────── */

    const MiniChart = {

        /**
         * Draw a trend line chart on a canvas element.
         *
         * @param {HTMLCanvasElement} canvas
         * @param {Array<{date:string, value:number, flag:string}>} pts
         * @param {number|null} refLow
         * @param {number|null} refHigh
         * @param {boolean} isMini  true = small sparkline, false = full chart with axis labels
         */
        draw(canvas, pts, refLow, refHigh, isMini) {
            if (!pts || pts.length < 1) return;

            const dpr = window.devicePixelRatio || 1;
            const W   = canvas.offsetWidth  || canvas.clientWidth  || 280;
            const H   = canvas.offsetHeight || canvas.clientHeight || (isMini ? 60 : 220);

            canvas.width  = W * dpr;
            canvas.height = H * dpr;

            const ctx = canvas.getContext('2d');
            ctx.scale(dpr, dpr);

            const padL = isMini ? 6 : 48;
            const padR = isMini ? 6 : 12;
            const padT = isMini ? 6 : 12;
            const padB = isMini ? 6 : 28;

            const vals  = pts.map(p => parseFloat(p.value));
            const allY  = [...vals];
            if (refLow  !== null) allY.push(refLow);
            if (refHigh !== null) allY.push(refHigh);

            const minY = Math.min(...allY) * 0.88;
            const maxY = Math.max(...allY) * 1.12;
            const rangeY = maxY - minY || 1;

            const chartW = W - padL - padR;
            const chartH = H - padT - padB;

            const xPos = i => padL + (pts.length > 1 ? (i / (pts.length - 1)) * chartW : chartW / 2);
            const yPos = v => padT + chartH - ((v - minY) / rangeY) * chartH;

            // Reference range band
            if (refLow !== null || refHigh !== null) {
                const yTop = refHigh !== null ? yPos(refHigh) : padT;
                const yBot = refLow  !== null ? yPos(refLow)  : padT + chartH;
                ctx.fillStyle = 'rgba(22,163,74,0.08)';
                ctx.fillRect(padL, yTop, chartW, yBot - yTop);

                ctx.strokeStyle = 'rgba(22,163,74,0.3)';
                ctx.lineWidth = 1;
                ctx.setLineDash([4, 4]);
                if (refHigh !== null) {
                    ctx.beginPath(); ctx.moveTo(padL, yPos(refHigh)); ctx.lineTo(padL + chartW, yPos(refHigh)); ctx.stroke();
                }
                if (refLow !== null) {
                    ctx.beginPath(); ctx.moveTo(padL, yPos(refLow)); ctx.lineTo(padL + chartW, yPos(refLow)); ctx.stroke();
                }
                ctx.setLineDash([]);
            }

            // Axis labels (full chart only)
            if (!isMini) {
                ctx.fillStyle = 'rgba(107,127,147,0.8)';
                ctx.font = `11px -apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif`;
                ctx.textAlign = 'right';

                const tickCount = 4;
                for (let i = 0; i <= tickCount; i++) {
                    const v = minY + (rangeY / tickCount) * i;
                    const y = yPos(v);
                    ctx.fillText(v.toFixed(v < 10 ? 1 : 0), padL - 4, y + 4);
                }

                ctx.textAlign = 'center';
                pts.forEach((p, i) => {
                    const x = xPos(i);
                    const parts = splitDate(p.date);
                    ctx.fillText(`${parts.day} ${parts.mon}`, x, H - 6);
                });
            }

            // Line
            ctx.beginPath();
            ctx.strokeStyle = '#17B0BD';
            ctx.lineWidth = isMini ? 1.5 : 2;
            ctx.lineJoin = 'round';
            ctx.lineCap  = 'round';

            pts.forEach((p, i) => {
                const x = xPos(i);
                const y = yPos(parseFloat(p.value));
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });
            ctx.stroke();

            // Dots
            pts.forEach((p, i) => {
                const x   = xPos(i);
                const y   = yPos(parseFloat(p.value));
                const val = parseFloat(p.value);

                let dot = '#17B0BD';
                if (refHigh !== null && val > refHigh) dot = '#DC2626';
                else if (refLow !== null && val < refLow) dot = '#2563EB';
                else if (refLow !== null || refHigh !== null) dot = '#16A34A';

                ctx.beginPath();
                ctx.arc(x, y, isMini ? 3 : 5, 0, Math.PI * 2);
                ctx.fillStyle = '#fff';
                ctx.fill();
                ctx.strokeStyle = dot;
                ctx.lineWidth = isMini ? 1.5 : 2;
                ctx.stroke();
            });
        }
    };

    /* ── Init ────────────────────────────────────────────────────── */

    // Apply pre-loaded dashboard data from PHP shell
    if (App.latestTest) {
        window.__LATEST = App.latestTest;
    }

    // Observe hash changes and run initial route
    route();

})();
