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
 * Updates the status of exports generated in the background without reloading the page.
 *
 * Polls only while exports are waiting or being generated, less often after the first minute and not while the page
 * is hidden; stops after one hour.
 *
 * @module     local_privacyscanner/exports
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getStrings} from 'core/str';
import {add as addToast} from 'core/toast';

const QUEUED = 0;
const RUNNING = 1;
const DONE = 2;
const FAILED = 3;
const WAITHINT = 180;

/**
 * Element with text content.
 *
 * @param {String} tag
 * @param {String} className
 * @param {String} text
 * @returns {HTMLElement}
 */
const element = (tag, className, text) => {
    const el = document.createElement(tag);
    el.className = className;
    if (text) {
        el.textContent = text;
    }
    return el;
};

/**
 * Start polling.
 *
 * @param {String} rootId Id of the export list.
 * @param {Number[]} ids Exports that are not finished yet.
 */
export const init = async(rootId, ids) => {
    const root = document.getElementById(rootId);
    if (!root || !ids.length) {
        return;
    }
    const [downloadLabel, cronHint, readyToast, failedToast] = await getStrings([
        {key: 'download', component: 'local_privacyscanner'},
        {key: 'export_cronhint', component: 'local_privacyscanner'},
        {key: 'export_readytoast', component: 'local_privacyscanner'},
        {key: 'export_failedtoast', component: 'local_privacyscanner'},
    ]);
    let pending = ids.slice();
    const started = Date.now();
    let timer = null;

    const update = (job) => {
        const row = root.querySelector('tr[data-exportid="' + job.id + '"]');
        if (!row || String(job.status) === row.dataset.status && job.status !== QUEUED) {
            return;
        }
        row.dataset.status = String(job.status);
        const status = row.querySelector('[data-region="status"]');
        const actions = row.querySelector('[data-region="actions"]');
        status.textContent = '';
        if (job.status === QUEUED || job.status === RUNNING) {
            const spinner = element('span', 'spinner-border spinner-border-sm me-1 mr-1');
            spinner.setAttribute('aria-hidden', 'true');
            status.append(spinner, document.createTextNode(job.statuslabel));
            if (job.status === QUEUED && job.waiting > WAITHINT) {
                status.append(element('div', 'small text-warning', cronHint));
            }
            return;
        }
        status.append(document.createTextNode(job.statuslabel));
        if (job.status === FAILED) {
            status.append(element('div', 'small text-danger', job.error));
            addToast(failedToast, {type: 'danger'});
        } else if (job.status === DONE && job.url && !actions.querySelector('[data-action="download"]')) {
            const link = element('a', 'btn btn-sm btn-primary mr-1 me-1');
            const icon = element('i', 'icon fa fa-download fa-fw');
            icon.setAttribute('aria-hidden', 'true');
            link.append(icon, document.createTextNode(' ' + downloadLabel));
            link.href = job.url;
            link.dataset.action = 'download';
            actions.prepend(link);
            row.classList.remove('table-info');
            row.classList.add('table-success');
            addToast(readyToast + ' ' + job.filename, {type: 'success'});
        }
    };

    const schedule = () => {
        if (!pending.length || Date.now() - started > 3600000) {
            return;
        }
        const delay = Date.now() - started < 60000 ? 4000 : 10000;
        timer = window.setTimeout(poll, delay);
    };

    const poll = async() => {
        timer = null;
        if (document.hidden) {
            return;
        }
        try {
            const result = await Ajax.call([{
                methodname: 'local_privacyscanner_get_exports',
                args: {ids: pending},
            }])[0];
            result.exports.forEach(update);
            pending = result.exports.filter((job) => job.status === QUEUED || job.status === RUNNING).map((job) => job.id);
        } catch (e) {
            // Temporary network or session problems: try again later.
        }
        schedule();
    };

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && timer === null && pending.length) {
            poll();
        }
    });
    schedule();
};
