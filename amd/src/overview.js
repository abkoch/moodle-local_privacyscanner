// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Client side sorting, filtering, grouping and column selection for the component and course overviews.
 *
 * @module     local_privacyscanner/overview
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the overview table.
 *
 * @param {String} rootId
 */
export const init = (rootId) => {
    const root = document.getElementById(rootId);
    if (!root) {
        return;
    }
    const config = JSON.parse(root.dataset.config || '{}');
    const labels = config.labels || {};
    const table = root.querySelector('table.local-privacyscanner-table');
    const tbody = table.tBodies[0];
    const rows = Array.from(tbody.querySelectorAll('tr.local-privacyscanner-row'));
    const headers = Array.from(table.tHead.rows[0].cells);
    const colKeys = headers.map((th) => th.dataset.col);
    const collator = new Intl.Collator(document.documentElement.lang || undefined, {numeric: true, sensitivity: 'base'});
    const countEl = root.querySelector('.local-privacyscanner-count');
    const fixed = config.fixed || [];
    const filterKeys = Array.from(root.querySelectorAll('[data-filter]')).map((el) => el.dataset.filter)
        .filter((key) => key !== 'q');
    const groupOrders = config.grouporder || {};
    const statusGroups = config.statusgroups || [];

    const defaults = () => ({
        sort: config.defaultsort || colKeys[0],
        dir: config.defaultdir || 'asc',
        group: config.defaultgroup || 'none',
        filters: {},
        cols: Object.assign({}, config.defaults || {}),
    });

    const load = () => {
        try {
            const raw = window.localStorage.getItem(config.storagekey);
            if (raw) {
                const s = JSON.parse(raw);
                const d = defaults();
                return {
                    sort: s.sort || d.sort,
                    dir: s.dir || d.dir,
                    group: s.group || d.group,
                    filters: s.filters || {},
                    cols: Object.assign(d.cols, s.cols || {}),
                };
            }
        } catch (e) {
            // Storage not available - ignore.
        }
        return defaults();
    };

    const save = () => {
        try {
            window.localStorage.setItem(config.storagekey, JSON.stringify(state));
        } catch (e) {
            // Storage not available - ignore.
        }
    };

    let state = load();

    const groupOrder = (group) => {
        if (groupOrders[group]) {
            const order = groupOrders[group];
            return (a, b) => order.indexOf(a) - order.indexOf(b);
        }
        if (statusGroups.includes(group)) {
            return (a, b) => parseInt(b, 10) - parseInt(a, 10);
        }
        const map = labels[group] || {};
        return (a, b) => collator.compare(String(map[a] || a), String(map[b] || b));
    };

    const groupLabel = (group, key) => {
        const map = labels[group] || {};
        return map[key] !== undefined ? map[key] : key;
    };

    const sortValue = (tr, idx, numeric) => {
        const td = tr.cells[idx];
        const v = td ? (td.dataset.sortvalue || '') : '';
        return numeric ? (parseFloat(v) || 0) : v.toLowerCase();
    };

    // Generic rules to hide optional columns (one rule per column key).
    if (!document.getElementById(rootId + '-colstyle')) {
        const style = document.createElement('style');
        style.id = rootId + '-colstyle';
        style.textContent = colKeys.map((key) =>
            '#' + rootId + ' .local-privacyscanner-hide-' + key + ' [data-col="' + key + '"]{display:none}').join('\n');
        document.head.appendChild(style);
    }

    const applyColumns = () => {
        colKeys.forEach((key) => {
            const visible = fixed.includes(key) || state.cols[key] !== false;
            table.classList.toggle('local-privacyscanner-hide-' + key, !visible);
        });
        root.querySelectorAll('input[data-col]').forEach((cb) => {
            cb.checked = state.cols[cb.dataset.col] !== false;
        });
    };

    const visibleColumnCount = () => colKeys.filter((key) => fixed.includes(key) || state.cols[key] !== false).length;

    const render = () => {
        const q = (state.filters.q || '').trim().toLowerCase();
        const visible = [];
        const hidden = [];
        rows.forEach((tr) => {
            let ok = !q || tr.dataset.search.indexOf(q) !== -1;
            filterKeys.forEach((key) => {
                const v = state.filters[key];
                if (ok && v !== undefined && v !== '' && tr.dataset[key] !== String(v)) {
                    ok = false;
                }
            });
            (ok ? visible : hidden).push(tr);
        });

        let idx = colKeys.indexOf(state.sort);
        if (idx < 0) {
            idx = 0;
        }
        if (state.group !== 'none' && !(state.group in (labels.groupprefix || {}))) {
            state.group = 'none';
        }
        const numeric = headers[idx].dataset.sorttype === 'num';
        const dir = state.dir === 'asc' ? 1 : -1;
        visible.sort((a, b) => {
            const va = sortValue(a, idx, numeric);
            const vb = sortValue(b, idx, numeric);
            const c = numeric ? va - vb : collator.compare(va, vb);
            if (c !== 0) {
                return c * dir;
            }
            return collator.compare(sortValue(a, 0, false), sortValue(b, 0, false));
        });

        tbody.querySelectorAll('tr.local-privacyscanner-group').forEach((tr) => tr.remove());
        const frag = document.createDocumentFragment();
        const ncols = visibleColumnCount();
        if (state.group && state.group !== 'none') {
            const groups = new Map();
            visible.forEach((tr) => {
                const key = tr.dataset[state.group];
                if (!groups.has(key)) {
                    groups.set(key, []);
                }
                groups.get(key).push(tr);
            });
            Array.from(groups.keys()).sort(groupOrder(state.group)).forEach((key) => {
                const head = document.createElement('tr');
                head.className = 'local-privacyscanner-group';
                if (statusGroups.includes(state.group)) {
                    head.classList.add('local-privacyscanner-group-status-' + key);
                }
                const th = document.createElement('th');
                th.colSpan = ncols;
                th.scope = 'colgroup';
                const prefix = (labels.groupprefix || {})[state.group] || '';
                th.textContent = prefix + ': ' + groupLabel(state.group, key) + ' (' + groups.get(key).length + ')';
                head.appendChild(th);
                frag.appendChild(head);
                groups.get(key).forEach((tr) => {
                    tr.hidden = false;
                    frag.appendChild(tr);
                });
            });
        } else {
            visible.forEach((tr) => {
                tr.hidden = false;
                frag.appendChild(tr);
            });
        }
        hidden.forEach((tr) => {
            tr.hidden = true;
            frag.appendChild(tr);
        });
        tbody.appendChild(frag);

        headers.forEach((th) => {
            const active = th.dataset.col === state.sort;
            th.setAttribute('aria-sort', active ? (state.dir === 'asc' ? 'ascending' : 'descending') : 'none');
            const icon = th.querySelector('.local-privacyscanner-sorticon');
            if (icon) {
                icon.textContent = active ? (state.dir === 'asc' ? ' ▲' : ' ▼') : '';
            }
        });
        if (countEl) {
            countEl.textContent = (config.countstr || '{$a->shown} / {$a->total}')
                .replace('{$a->shown}', visible.length).replace('{$a->total}', rows.length);
        }
        save();
    };

    const syncControls = () => {
        root.querySelectorAll('[data-filter]').forEach((el) => {
            el.value = state.filters[el.dataset.filter] || '';
        });
        const group = root.querySelector('#local-privacyscanner-group');
        if (group) {
            group.value = state.group;
        }
        applyColumns();
    };

    // Events.
    let timer = null;
    root.querySelectorAll('[data-filter]').forEach((el) => {
        const handler = () => {
            state.filters[el.dataset.filter] = el.value;
            render();
        };
        if (el.tagName === 'INPUT') {
            el.addEventListener('input', () => {
                clearTimeout(timer);
                timer = setTimeout(handler, 150);
            });
        } else {
            el.addEventListener('change', handler);
        }
    });
    const groupSelect = root.querySelector('#local-privacyscanner-group');
    if (groupSelect) {
        groupSelect.addEventListener('change', () => {
            state.group = groupSelect.value;
            render();
        });
    }
    root.querySelectorAll('input[data-col]').forEach((cb) => {
        cb.addEventListener('change', () => {
            state.cols[cb.dataset.col] = cb.checked;
            applyColumns();
            render();
        });
    });
    root.querySelectorAll('button.local-privacyscanner-sort').forEach((btn) => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.sort;
            if (state.sort === key) {
                state.dir = state.dir === 'asc' ? 'desc' : 'asc';
            } else {
                state.sort = key;
                const th = btn.closest('th');
                state.dir = th && th.dataset.sorttype === 'num' ? 'desc' : 'asc';
            }
            render();
        });
    });
    const reset = root.querySelector('[data-action="reset"]');
    if (reset) {
        reset.addEventListener('click', () => {
            state = defaults();
            syncControls();
            render();
        });
    }

    // Manual rating of a whole entry changed (see local_privacyscanner/overrides): update the row without reloading.
    document.addEventListener('local_privacyscanner:override', (e) => {
        const detail = e.detail;
        const row = rows.find((tr) => tr.dataset.item === detail.item);
        if (!row) {
            return;
        }
        const icon = row.querySelector('.local-privacyscanner-commenticon');
        if (icon) {
            icon.hidden = !detail.hascomment;
        }
        if (detail.fkey !== '') {
            return;
        }
        ['privacy', 'flow', 'overall'].forEach((key) => {
            const base = row.dataset['base' + key];
            const cell = row.querySelector('td[data-col="' + key + '"]');
            if (base === undefined || !cell) {
                return;
            }
            const value = detail.accepted ? '0' : base;
            row.dataset[key] = value;
            cell.dataset.sortvalue = value;
            const badge = document.createElement('span');
            badge.className = 'local-privacyscanner-badge local-privacyscanner-status-' + value;
            badge.textContent = (labels[key] || [])[value] || value;
            cell.replaceChildren(badge);
        });
        const scorecell = row.querySelector('td[data-col="score"]');
        if (scorecell && row.dataset.basescore !== undefined) {
            const value = detail.accepted ? 100 : parseInt(row.dataset.basescore, 10);
            const band = value < 50 ? 2 : (value < 90 ? 1 : 0);
            scorecell.dataset.sortvalue = String(value);
            const badge = document.createElement('span');
            badge.className = 'local-privacyscanner-score-badge local-privacyscanner-status-' + band;
            badge.textContent = String(value);
            scorecell.replaceChildren(badge);
        }
        const manual = row.querySelector('td[data-col="manual"]');
        if (manual) {
            manual.dataset.sortvalue = detail.accepted ? '2' : '0';
        }
        render();
    });

    syncControls();
    render();
};
