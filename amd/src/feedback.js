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
 * Feedback of testers on findings: correct, too strict, too mild, with an optional reason.
 *
 * @module     local_privacyscanner/feedback
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {add as addToast} from 'core/toast';

let initialised = false;
let strings = {};

/**
 * Show the stored verdict on the buttons.
 *
 * @param {HTMLElement} box
 * @param {String} verdict
 */
const show = (box, verdict) => {
    box.querySelectorAll('button[data-verdict]').forEach((button) => {
        const active = button.dataset.verdict === verdict;
        button.classList.toggle('active', active);
        button.classList.toggle('btn-secondary', active);
        button.classList.toggle('btn-outline-secondary', !active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    const reason = box.querySelector('.local-privacyscanner-fbreason');
    if (reason) {
        reason.hidden = verdict !== 'strict' && verdict !== 'mild';
    }
};

/**
 * Store the feedback.
 *
 * @param {HTMLElement} box
 * @param {String} verdict
 * @param {String|null} comment
 * @returns {Promise}
 */
const save = (box, verdict, comment) => Ajax.call([{
    methodname: 'local_privacyscanner_set_feedback',
    args: {
        kind: box.dataset.kind,
        item: box.dataset.item,
        fkey: box.dataset.fkey,
        verdict: verdict,
        comment: comment,
    },
}])[0].then((result) => {
    show(box, result.verdict);
    box.dataset.verdict = result.verdict;
    if (strings.saved) {
        addToast(strings.saved.replace('{$a}', result.total));
    }
    return result;
}).catch(Notification.exception);

/**
 * Initialise the event handlers (once per page).
 *
 * @param {Object} config Strings.
 */
export const init = (config) => {
    strings = config || {};
    if (initialised) {
        return;
    }
    initialised = true;
    document.addEventListener('click', (e) => {
        const button = e.target.closest('.local-privacyscanner-fb button');
        if (!button) {
            return;
        }
        const box = button.closest('.local-privacyscanner-fb');
        if (button.dataset.verdict) {
            // A second click on the active verdict removes it.
            const verdict = button.classList.contains('active') ? '' : button.dataset.verdict;
            save(box, verdict, null);
        } else if (button.dataset.action === 'fbsave') {
            const active = box.querySelector('button[data-verdict].active');
            if (active) {
                save(box, active.dataset.verdict, box.querySelector('textarea').value.trim());
            }
        }
    });
};
