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
 * Question form enhancements: an "Add gap" button that inserts the next {gN} at the cursor, and a live preview of
 * the gap count and the model sentence built from the current answer selects. Progressive enhancement only: the form
 * works the same without it.
 *
 * @module     mod_missingphrase/question_editor
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';
import Notification from 'core/notification';
import Pending from 'core/pending';

/** @type {RegExp} A gap placeholder: {id} with the plugin's id character set. */
const GAP = /\{([A-Za-z0-9_-]{1,30})\}/g;

/**
 * Gap ids of a sentence, in order, without repeats.
 *
 * @param {string} sentence template
 * @returns {string[]}
 */
const parseGaps = (sentence) => {
    const gaps = [];
    for (const match of sentence.matchAll(GAP)) {
        if (!gaps.includes(match[1])) {
            gaps.push(match[1]);
        }
    }
    return gaps;
};

/**
 * The next free numbered gap id ("g1", "g2"...).
 *
 * @param {string} sentence template
 * @returns {string}
 */
const nextGapId = (sentence) => {
    let max = 0;
    for (const gapid of parseGaps(sentence)) {
        const match = /^g(\d+)$/.exec(gapid);
        if (match) {
            max = Math.max(max, parseInt(match[1], 10));
        }
    }
    return 'g' + (max + 1);
};

/**
 * The label shown for a tile slot: its text, else its id, else empty.
 *
 * @param {HTMLFormElement} form the question form
 * @param {string} slot slot index
 * @returns {string}
 */
const tileText = (form, slot) => {
    const label = form.querySelector('[data-missingphrase-tilelabel="' + slot + '"]');
    const tileid = form.querySelector('[data-missingphrase-tileid="' + slot + '"]');
    const text = label ? label.value.trim() : '';
    if (text !== '') {
        return text;
    }
    return tileid ? tileid.value.trim() : '';
};

/**
 * Rebuild the preview text.
 *
 * @param {HTMLFormElement} form the question form
 * @param {HTMLInputElement} input sentence input
 * @param {HTMLElement} region preview region
 * @param {Object} strings loaded strings
 */
const updatePreview = (form, input, region, strings) => {
    const sentence = input.value;
    const gaps = parseGaps(sentence);
    const shown = Array.from(form.querySelectorAll('[data-missingphrase-gap]')).map((el) => el.dataset.missingphraseGap);
    const model = sentence.replace(GAP, (whole, gapid) => {
        const select = form.querySelector('select[data-missingphrase-gap="' + CSS.escape(gapid) + '"]');
        if (!select || select.value === '' || parseInt(select.value, 10) < 0) {
            return '___';
        }
        return tileText(form, select.value) || '___';
    });
    region.querySelector('[data-region="gapcount"]').textContent = strings.gapcount.replace('{$a}', String(gaps.length));
    region.querySelector('[data-region="model"]').textContent = model;
    const stale = gaps.length !== shown.length || gaps.some((gapid, i) => gapid !== shown[i]);
    region.querySelector('[data-region="stale"]').classList.toggle('d-none', !stale);
};

/**
 * Insert text at the cursor of an input and keep the focus there.
 *
 * @param {HTMLInputElement} input text input
 * @param {string} text text to insert
 */
const insertAtCursor = (input, text) => {
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;
    input.value = input.value.slice(0, start) + text + input.value.slice(end);
    const position = start + text.length;
    input.focus();
    input.setSelectionRange(position, position);
    input.dispatchEvent(new Event('input', {bubbles: true}));
};

/**
 * Add the button and the preview to the question form.
 *
 * @returns {Promise<void>}
 */
export const init = async() => {
    const input = document.querySelector('input[data-missingphrase-sentence]');
    if (!input || !input.form) {
        return;
    }
    const form = input.form;
    const pending = new Pending('mod_missingphrase/question_editor:init');
    try {
        const list = await getStrings([
            {key: 'addgap', component: 'mod_missingphrase'},
            {key: 'livegapcount', component: 'mod_missingphrase'},
            {key: 'livemodel', component: 'mod_missingphrase'},
            {key: 'livestale', component: 'mod_missingphrase'},
        ]);
        const strings = {addgap: list[0], gapcount: list[1], model: list[2], stale: list[3]};

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary btn-sm ms-2 missingphrase-addgap';
        button.textContent = strings.addgap;
        button.addEventListener('click', () => {
            insertAtCursor(input, '{' + nextGapId(input.value) + '}');
        });
        input.insertAdjacentElement('afterend', button);

        const region = document.createElement('div');
        region.className = 'missingphrase-livepreview small mt-2 w-100';
        region.setAttribute('aria-live', 'polite');
        const count = document.createElement('div');
        count.dataset.region = 'gapcount';
        const modelline = document.createElement('div');
        const modellabel = document.createElement('span');
        modellabel.className = 'fw-bold';
        modellabel.textContent = strings.model + ' ';
        const model = document.createElement('span');
        model.dataset.region = 'model';
        if (input.lang) {
            model.lang = input.lang;
        }
        modelline.append(modellabel, model);
        const stale = document.createElement('div');
        stale.dataset.region = 'stale';
        stale.className = 'text-warning d-none';
        stale.textContent = strings.stale;
        region.append(count, modelline, stale);
        (input.parentElement || form).appendChild(region);

        const refresh = () => updatePreview(form, input, region, strings);
        input.addEventListener('input', refresh);
        form.addEventListener('change', (e) => {
            if (e.target.matches('[data-missingphrase-gap], [data-missingphrase-tilelabel], [data-missingphrase-tileid]')) {
                refresh();
            }
        });
        form.addEventListener('input', (e) => {
            if (e.target.matches('[data-missingphrase-tilelabel], [data-missingphrase-tileid]')) {
                refresh();
            }
        });
        refresh();
    } catch (error) {
        Notification.exception(error);
    } finally {
        pending.resolve();
    }
};
