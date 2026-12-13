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
 * Switches "unproblematic" and comments for scan entries and findings.
 *
 * @module     local_privacyscanner/overrides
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
 * Save the state of an override control.
 *
 * @param {HTMLElement} box
 * @param {Object} changes
 * @returns {Promise}
 */
const save = (box, changes) => {
    const input = box.querySelector('input[data-action="accept"]');
    const accepted = changes.accepted !== undefined ? changes.accepted : input.checked;
    const comment = changes.comment !== undefined ? changes.comment : (box.dataset.comment || '');
    box.classList.add('local-privacyscanner-saving');
    return Ajax.call([{
        methodname: 'local_privacyscanner_set_override',
        args: {
            kind: box.dataset.kind,
            item: box.dataset.item,
            fkey: box.dataset.fkey || '',
            accepted: accepted,
            comment: comment,
        },
    }])[0].then((result) => {
        box.classList.remove('local-privacyscanner-saving');
        box.dataset.comment = result.comment;
        const text = box.querySelector('.local-privacyscanner-commenttext');
        if (text) {
            text.textContent = result.comment;
        }
        document.dispatchEvent(new CustomEvent('local_privacyscanner:override', {detail: {
            kind: box.dataset.kind,
            item: box.dataset.item,
            fkey: box.dataset.fkey || '',
            accepted: result.accepted,
            hascomment: result.hascomment,
        }}));
        if (box.dataset.reload === '1') {
            window.location.reload();
        } else if (strings.saved) {
            addToast(strings.saved);
        }
        return result;
    }).catch((error) => {
        box.classList.remove('local-privacyscanner-saving');
        if (input) {
            input.checked = !accepted;
        }
        Notification.exception(error);
    });
};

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
    document.addEventListener('change', (e) => {
        const input = e.target.closest('.local-privacyscanner-override input[data-action="accept"]');
        if (input) {
            save(input.closest('.local-privacyscanner-override'), {accepted: input.checked});
        }
    });
    document.addEventListener('click', (e) => {
        const button = e.target.closest('.local-privacyscanner-override button[data-action]');
        if (!button) {
            return;
        }
        const box = button.closest('.local-privacyscanner-override');
        const editor = box.querySelector('.local-privacyscanner-commentbox');
        if (button.dataset.action === 'togglecomment' && editor) {
            editor.hidden = !editor.hidden;
            if (!editor.hidden) {
                editor.querySelector('textarea').focus();
            }
        } else if (button.dataset.action === 'savecomment' && editor) {
            save(box, {comment: editor.querySelector('textarea').value.trim()});
            editor.hidden = true;
        }
    });
};
