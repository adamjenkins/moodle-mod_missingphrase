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
 * Missing Phrase player: start screen, tap-to-fill questions, feedback, review, summary and the teacher preview.
 *
 * The server is the only authority: it never sends the answer, the model sentence or the complete recording of a
 * question before that question is submitted, and it marks every answer. This module only keeps the learner's draft
 * (gap id => tile row id), saves it for resume, and shows what the external functions return. No drag and drop:
 * every control is a button.
 *
 * @module     mod_missingphrase/player
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Pending from 'core/pending';
import Templates from 'core/templates';
import {getStrings} from 'core/str';
import AudioManager from 'mod_missingphrase/player_audio';

const COMPONENT = 'mod_missingphrase';

/**
 * Whether the browser asks pages to save data (Save-Data / data saver): then nothing is prefetched.
 *
 * @returns {boolean}
 */
const saveData = () => Boolean(navigator.connection && navigator.connection.saveData);

/** @var {number} Delay before a changed draft is saved (ms). */
const DRAFT_DELAY = 700;

/** @var {string[]} Strings this module formats itself (the templates fetch their own). */
const STRINGS = [
    'advancestopped', 'allgapsfilled', 'audioblocked', 'audioerror', 'backtosummary', 'confirmnewattempt',
    'confirmnewattempttitle', 'countdown', 'draftchanged', 'errorsubmit', 'fullblocked', 'gapcleared', 'gapempty',
    'gapfilled', 'gapleft', 'gapresultcorrect', 'gapresultincorrect', 'gapselected', 'gapsleft', 'next',
    'notanswered', 'placed', 'progresspill', 'progresstext', 'questionnumber', 'resetdone', 'reviewquestion',
    'seesummary', 'skipped', 'startnewattempt', 'submitting', 'swapped', 'tileingap', 'undone',
];

/** @var {string} Tick icon (inline SVG, decorative). */
const ICON_TICK = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.6"'
    + ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
    + '<path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';

/** @var {string} Cross icon (inline SVG, decorative). */
const ICON_CROSS = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.6"'
    + ' stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>';

/**
 * Call one external function; a native promise.
 *
 * @param {string} methodname function name
 * @param {Object} args arguments
 * @returns {Promise}
 */
const call = (methodname, args) => Promise.resolve(Ajax.call([{methodname, args}])[0]);

/**
 * Put {$a} values into a raw lang string.
 *
 * @param {string} text the raw string
 * @param {*} [a] a scalar for {$a} or an object for {$a->name}
 * @returns {string}
 */
const fill = (text, a) => {
    if (a === undefined || a === null) {
        return text;
    }
    if (typeof a === 'object') {
        return text.replace(/\{\$a->(\w+)\}/g, (match, name) => (name in a ? String(a[name]) : match));
    }
    return text.replace(/\{\$a\}/g, String(a));
};

/**
 * Show or hide an element with the hidden attribute.
 *
 * @param {HTMLElement|null} element the element
 * @param {boolean} visible whether to show it
 */
const toggle = (element, visible) => {
    if (element) {
        element.hidden = !visible;
    }
};

/**
 * A new idempotency key for a submission (letters and digits only).
 *
 * @returns {string}
 */
const makeKey = () => 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);

/**
 * Format a number for display: at most two decimals, no trailing zeros.
 *
 * @param {number} value the number
 * @returns {string}
 */
const formatNumber = (value) => String(Math.round(Number(value) * 100) / 100);

/**
 * One player on the page.
 */
class Player {
    /**
     * Constructor.
     *
     * @param {HTMLElement} root the player's root element
     */
    constructor(root) {
        const data = root.dataset;
        this.root = root;
        this.cmid = Number(data.cmid);
        this.preview = data.mode === 'preview';
        this.questionid = Number(data.questionid) || 0;
        this.settings = {
            promptautoplay: data.promptautoplay === '1',
            tileaudio: data.tileaudio === '1',
            fullautoplay: data.fullautoplay === '1',
            autoadvance: data.autoadvance === '1',
            feedbackpause: Math.max(0, Number(data.feedbackpause) || 0),
            allowskip: data.allowskip === '1',
            showsummary: data.showsummary === '1',
            graded: data.graded === '1',
            gradepolicy: data.gradepolicy || '',
            mascoturl: data.mascoturl || '',
            courseurl: data.courseurl,
        };
        this.idprefix = root.id;
        this.screen = root.querySelector('[data-region="screen"]');
        this.nav = root.querySelector('[data-region="nav"]');
        this.dots = root.querySelector('[data-region="dots"]');
        this.pill = root.querySelector('[data-region="pill"]');
        this.progress = root.querySelector('[data-region="progress"]');
        this.progressbar = root.querySelector('[data-region="progressbar"]');
        this.announcer = root.querySelector('[data-region="announce"]');
        this.title = root.querySelector('.missingphrase-title');

        this.audio = new AudioManager(root.id);
        /** @var {Object} raw strings by key */
        this.s = {};
        /** @var {Object|null} session state (session::get_state()) */
        this.state = null;
        /** @var {Map<number, Object>} slot data by slot */
        this.slots = new Map();
        /** @var {Object|null} the open (unsubmitted) question at the session's position */
        this.live = null;
        /** @var {Object|null} the question on screen */
        this.cur = null;
        /** @var {string} what is on screen: start, question, summary */
        this.view = 'start';
        /** @var {Object|null} summary of the finished session */
        this.summary = null;
        this.busy = false;
        this.countdownTimer = null;
        this.draftTimer = null;
        this.draftInFlight = false;
        this.draftAgain = false;
        this.draftPending = null;
        this.awaitGesture = false;
    }

    /**
     * Load the strings, listen for clicks, then show the preview (preview.php) or wait on the start screen.
     *
     * @returns {Promise}
     */
    async init() {
        const values = await getStrings(STRINGS.map((key) => ({key, component: COMPONENT})));
        STRINGS.forEach((key, i) => {
            this.s[key] = values[i];
        });
        this.root.addEventListener('click', (e) => this.handleClick(e));
        window.addEventListener('pagehide', () => this.flushDraft());
        if (this.preview) {
            await this.run(() => this.loadPreview());
        }
    }

    /**
     * A string of this plugin, with its {$a} filled in.
     *
     * @param {string} key key
     * @param {*} [a] value
     * @returns {string}
     */
    str(key, a) {
        return fill(this.s[key] || key, a);
    }

    /**
     * Say something in the live region.
     *
     * @param {string} text plain text
     */
    announce(text) {
        if (!this.announcer) {
            return;
        }
        this.announcer.textContent = '';
        window.setTimeout(() => {
            this.announcer.textContent = text;
        }, 50);
    }

    /**
     * Run an async step under a Pending (for Behat), one at a time, reporting failures.
     *
     * @param {Function} step returns a promise
     * @returns {Promise}
     */
    async run(step) {
        if (this.busy) {
            return;
        }
        this.busy = true;
        const pending = new Pending('mod_missingphrase/player:run');
        try {
            await step();
        } catch (e) {
            Notification.exception(e);
        } finally {
            this.busy = false;
            pending.resolve();
        }
    }

    /**
     * Dispatch a click on a [data-action] element of this player.
     *
     * @param {Event} e click event
     */
    handleClick(e) {
        const button = e.target.closest('[data-action]');
        if (!button || !this.root.contains(button) || button.disabled) {
            return;
        }
        const action = button.dataset.action;
        if (this.awaitGesture && !['playprompt', 'playtile', 'choosetile', 'submit', 'next', 'previous'].includes(action)) {
            // The browser refused to autoplay the sentence: play it on the learner's first other tap.
            this.awaitGesture = false;
            this.playPrompt();
        }
        e.preventDefault();
        const handler = this.actionHandlers()[action];
        if (handler) {
            handler(button);
        }
    }

    /**
     * The handler of each [data-action] value.
     *
     * @returns {Object} action => function(button)
     */
    actionHandlers() {
        return {
            startsession: (button) => this.startFromButton(button),
            playprompt: () => {
                this.awaitGesture = false;
                this.playPrompt();
            },
            playtile: (button) => this.playTile(Number(button.dataset.tileid)),
            choosetile: (button) => this.chooseTile(Number(button.dataset.tileid)),
            selectgap: (button) => this.selectGap(button.dataset.gapid),
            cleargap: (button) => this.clearGap(button.dataset.gapid),
            undo: () => this.undo(),
            reset: () => this.resetAnswer(),
            submit: () => this.submit(),
            skip: () => this.run(() => this.skip()),
            replayfull: () => this.replayFull(),
            stopadvance: () => this.cancelCountdown(true),
            previous: () => this.run(() => this.goPrevious()),
            next: () => this.run(() => this.goNext()),
            practisedifficult: () => this.run(() => this.begin(1, true)),
            startnewattempt: () => this.run(() => this.begin(0, false)),
            review: () => this.run(() => this.showSlot(0)),
            previewagain: () => this.run(() => this.showPreview()),
        };
    }

    // Starting.

    /**
     * Start (or resume) from a start-screen button, confirming a new attempt that ends one in progress.
     *
     * @param {HTMLElement} button the button
     */
    startFromButton(button) {
        const type = Number(button.dataset.sessiontype) || 0;
        const forcenew = button.dataset.forcenew === '1';
        if (!forcenew || type !== 0) {
            this.run(() => this.begin(type, forcenew));
            return;
        }
        Notification.saveCancelPromise(
            this.s.confirmnewattempttitle,
            this.s.confirmnewattempt,
            this.s.startnewattempt
        ).then(() => this.run(() => this.begin(type, true))).catch(() => null);
    }

    /**
     * Start or resume a session and show its current question.
     *
     * @param {number} type 0 full attempt, 1 difficult-sentence practice
     * @param {boolean} forcenew start a new session
     * @returns {Promise}
     */
    async begin(type, forcenew) {
        this.stopAll();
        const result = await call('mod_missingphrase_start_session', {cmid: this.cmid, sessiontype: type, forcenew});
        this.slots = new Map();
        this.live = null;
        this.summary = null;
        this.applyState(result.state);
        if (result.summary) {
            await this.showSummary(result.summary);
            return;
        }
        if (result.slotdata) {
            this.slots.set(result.slotdata.slot, result.slotdata);
        }
        await this.showSlot(this.state.position);
    }

    /**
     * Remember the session state and redraw the progress and navigation.
     *
     * @param {Object} state session::get_state()
     */
    applyState(state) {
        this.state = state;
        this.attemptid = state.attemptid;
    }

    // Showing questions.

    /**
     * Show a slot: the open question at the position (interactive), or an earlier one read-only.
     *
     * @param {number} slot slot
     * @returns {Promise}
     */
    async showSlot(slot) {
        this.stopAll();
        let data = this.slots.get(slot);
        const isopen = !this.state.finished && slot === this.state.position;
        if (!data || (isopen && data.submitted)) {
            const result = await call('mod_missingphrase_get_slot', {attemptid: this.attemptid, slot});
            this.applyState(result.state);
            data = result.slotdata;
            this.slots.set(slot, data);
        }
        if (!data.submitted && !this.state.finished && slot === this.state.position) {
            if (!this.live || this.live.slot !== slot) {
                this.live = this.newQuestion(data, false);
                this.loadMapping(this.live, data.draft);
            }
            await this.render(this.live, true);
            return;
        }
        const review = this.newQuestion(data, true);
        await this.render(review, false);
    }

    /**
     * A question's client state.
     *
     * @param {Object} data slot data (or {slot: 0, number: 1, question} in preview)
     * @param {boolean} readonly shown read-only
     * @returns {Object}
     */
    newQuestion(data, readonly) {
        const question = data.question;
        const gaps = question.segments.filter((seg) => seg.isgap).map((seg) => ({gapid: seg.gapid, number: seg.number}));
        const tiles = new Map(question.tiles.map((tile) => [tile.id, tile]));
        const mapping = {};
        gaps.forEach((gap) => {
            mapping[gap.gapid] = 0;
        });
        return {
            slot: data.slot,
            number: data.number,
            question,
            gaps,
            tiles,
            mapping,
            active: gaps.length ? gaps[0].gapid : '',
            history: [],
            draftrev: data.draftrev || 0,
            submitted: !!data.submitted,
            feedback: data.feedback || null,
            readonly,
            locked: false,
            requestkey: '',
            prompted: false,
            element: null,
        };
    }

    /**
     * Load a gap => tile list into a question, ignoring unknown gaps and tiles.
     *
     * @param {Object} q question state
     * @param {Array} list list of {gapid, tileid}
     */
    loadMapping(q, list) {
        q.gaps.forEach((gap) => {
            q.mapping[gap.gapid] = 0;
        });
        const used = new Set();
        (list || []).forEach((pair) => {
            if (pair.gapid in q.mapping && q.tiles.has(pair.tileid) && !used.has(pair.tileid)) {
                q.mapping[pair.gapid] = pair.tileid;
                used.add(pair.tileid);
            }
        });
        const empty = q.gaps.find((gap) => !q.mapping[gap.gapid]);
        if (empty) {
            q.active = empty.gapid;
        } else {
            q.active = q.gaps.length ? q.gaps[q.gaps.length - 1].gapid : '';
        }
    }

    /**
     * Render a question into the screen.
     *
     * @param {Object} q question state
     * @param {boolean} fresh the open question (autoplay the sentence, show Submit)
     * @returns {Promise}
     */
    async render(q, fresh) {
        const question = q.question;
        const hasmascot = this.settings.mascoturl !== '';
        const context = {
            idprefix: this.idprefix,
            slot: q.slot,
            number: q.number,
            readonly: q.readonly,
            lang: question.lang,
            hasmascot,
            mascoturl: this.settings.mascoturl,
            bubbletext: question.instructions || '',
            showinstructions: !hasmascot && question.instructions !== '',
            instructions: question.instructions,
            title: question.title,
            hint: question.hint,
            hasprompt: question.prompturl !== '',
            segments: question.segments,
            tiles: question.tiles.map((tile) => ({id: tile.id, label: tile.label, hasaudio: tile.audiourl !== ''})),
            allowskip: this.settings.allowskip && !q.readonly,
        };
        if (hasmascot && context.bubbletext === '') {
            context.bubbletext = await this.defaultInstruction();
        }
        const {html, js} = await Templates.renderForPromise('mod_missingphrase/player_question', context);
        Templates.replaceNodeContents(this.screen, html, js);
        q.element = this.screen.querySelector('[data-region="question"]');
        this.cur = q;
        this.view = 'question';
        if (q.readonly && q.feedback) {
            q.feedback.gaps.forEach((gap) => {
                q.mapping[gap.gapid] = gap.selectedtile;
            });
        }
        this.drawMapping();
        this.drawProgress();
        this.preloadQuestion(q);

        if (q.feedback) {
            await this.showFeedback(q.feedback, false);
        } else if (q.readonly) {
            this.showUnanswered();
        }
        const label = q.readonly ? this.str('reviewquestion', q.number) : this.str('questionnumber', {
            number: q.number,
            total: this.state ? this.state.slotcount : 1,
        });
        this.announce(label);
        const focus = q.element.querySelector('[data-action="playprompt"]') || q.element.querySelector('.missingphrase-gap');
        if (focus) {
            focus.focus();
        }
        if (fresh && !q.prompted && this.settings.promptautoplay) {
            q.prompted = true;
            this.playPrompt(true);
        }
    }

    /**
     * The mascot's default speech-bubble text.
     *
     * @returns {Promise<string>}
     */
    async defaultInstruction() {
        if (!this.s.defaultinstruction) {
            const [text] = await getStrings([{key: 'defaultinstruction', component: COMPONENT}]);
            this.s.defaultinstruction = text;
        }
        return this.s.defaultinstruction;
    }

    /**
     * Note on a skipped question shown in review.
     */
    showUnanswered() {
        const region = this.cur.element.querySelector('[data-region="feedback"]');
        if (region) {
            region.textContent = this.str('notanswered');
            region.classList.add('missingphrase-unanswered');
            toggle(region, true);
        }
    }

    /**
     * Preload the question's recordings (sentence first), then the next question's (not when the browser asks to save
     * data).
     *
     * @param {Object} q question state
     */
    preloadQuestion(q) {
        const urls = [q.question.prompturl].concat(q.question.tiles.map((tile) => tile.audiourl));
        if (q.feedback && q.feedback.fullurl) {
            urls.unshift(q.feedback.fullurl);
        }
        let keep = [];
        if (this.state && !this.state.finished && !saveData()) {
            const next = this.slots.get(this.state.position);
            if (next && next.slot !== q.slot) {
                keep = [next.question.prompturl].concat(next.question.tiles.map((tile) => tile.audiourl));
            }
        }
        // The current question first, then the next one (bounded: older recordings are dropped).
        this.audio.preload(urls.concat(keep));
    }

    // Drawing the answer.

    /**
     * Redraw gaps, tiles, status and buttons from the question's mapping.
     */
    drawMapping() {
        const q = this.cur;
        if (!q || !q.element) {
            return;
        }
        const editable = !q.readonly && !q.submitted && !q.locked;
        const placedIn = new Map();
        q.gaps.forEach((gap) => {
            const tileid = q.mapping[gap.gapid];
            if (tileid) {
                placedIn.set(tileid, gap);
            }
        });
        q.gaps.forEach((gap) => {
            const button = q.element.querySelector(`.missingphrase-gap[data-gapid="${CSS.escape(gap.gapid)}"]`);
            const clear = q.element.querySelector(`.missingphrase-gap-clear[data-gapid="${CSS.escape(gap.gapid)}"]`);
            if (!button) {
                return;
            }
            const tileid = q.mapping[gap.gapid];
            const tile = tileid ? q.tiles.get(tileid) : null;
            const active = editable && gap.gapid === q.active;
            button.querySelector('[data-region="gaptext"]').textContent = tile ? tile.label : '';
            button.classList.toggle('missingphrase-gap-filled', !!tile);
            button.classList.toggle('missingphrase-gap-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
            button.disabled = !editable;
            if (!q.submitted && !q.feedback) {
                button.setAttribute('aria-label', tile
                    ? this.str('gapfilled', {number: gap.number, label: tile.label})
                    : this.str('gapempty', gap.number));
            }
            toggle(clear, editable && !!tile);
        });
        q.element.querySelectorAll('.missingphrase-tile').forEach((wrap) => {
            const tileid = Number(wrap.dataset.tileid);
            const gap = placedIn.get(tileid);
            const main = wrap.querySelector('[data-action="choosetile"]');
            wrap.classList.toggle('missingphrase-tile-used', !!gap);
            if (main) {
                main.setAttribute('aria-pressed', gap ? 'true' : 'false');
                main.disabled = !editable;
                const state = main.querySelector('[data-region="tilestate"]');
                if (state) {
                    state.textContent = gap ? ' ' + this.str('tileingap', gap.number) : '';
                }
            }
        });
        const remaining = q.gaps.filter((gap) => !q.mapping[gap.gapid]).length;
        const status = q.element.querySelector('[data-region="gapstatus"]');
        if (status) {
            let text = this.str('allgapsfilled');
            if (remaining === 1) {
                text = this.str('gapleft');
            } else if (remaining > 1) {
                text = this.str('gapsleft', remaining);
            }
            status.textContent = text;
            toggle(status, editable);
        }
        const submit = q.element.querySelector('[data-action="submit"]');
        if (submit) {
            submit.disabled = !editable || remaining > 0;
        }
        const undo = q.element.querySelector('[data-action="undo"]');
        if (undo) {
            undo.disabled = !editable || q.history.length === 0;
        }
        const reset = q.element.querySelector('[data-action="reset"]');
        if (reset) {
            reset.disabled = !editable || remaining === q.gaps.length;
        }
        const skip = q.element.querySelector('[data-action="skip"]');
        if (skip) {
            skip.disabled = !editable;
        }
    }

    /**
     * Redraw the pill, progress bar, dots and Previous/Next.
     */
    drawProgress() {
        if (this.preview || !this.state) {
            toggle(this.nav, false);
            toggle(this.pill, false);
            toggle(this.progress, false);
            return;
        }
        const state = this.state;
        const total = state.slotcount;
        const done = state.slots.filter((slot) => slot.status === 'submitted').length;
        const viewing = this.view === 'question' && this.cur ? this.cur.slot : -1;
        toggle(this.progress, true);
        this.progressbar.style.width = (total ? Math.round(100 * done / total) : 0) + '%';
        this.progress.setAttribute('aria-valuemax', String(total));
        this.progress.setAttribute('aria-valuenow', String(done));
        this.progress.setAttribute('aria-valuetext', this.str('progresstext', {done, total}));

        toggle(this.pill, viewing >= 0);
        if (viewing >= 0) {
            this.pill.textContent = this.str('progresspill', {number: viewing + 1, total});
        }

        this.dots.innerHTML = '';
        state.slots.forEach((slot) => {
            const dot = document.createElement('li');
            dot.className = 'missingphrase-dot missingphrase-dot-' + slot.status;
            if (slot.slot === viewing) {
                dot.classList.add('missingphrase-dot-viewing');
            }
            this.dots.appendChild(dot);
        });

        toggle(this.nav, this.view === 'question');
        const previous = this.nav.querySelector('[data-action="previous"]');
        const next = this.nav.querySelector('[data-action="next"]');
        previous.disabled = viewing <= 0;
        const q = this.cur;
        const answered = q && (q.submitted || q.readonly);
        next.disabled = !answered || (q && q.locked);
        const label = this.nav.querySelector('[data-region="nextlabel"]');
        let nextlabel = this.str('next');
        if (state.finished && viewing >= total - 1) {
            nextlabel = this.str(this.summary && this.summary.reviewing ? 'backtosummary' : 'seesummary');
        }
        label.textContent = nextlabel;
    }

    // Editing the draft.

    /**
     * Whether the question on screen can be edited.
     *
     * @returns {boolean}
     */
    editable() {
        const q = this.cur;
        return !!q && !q.readonly && !q.submitted && !q.locked;
    }

    /**
     * Remember the mapping for Undo.
     *
     * @param {Object} q question state
     */
    pushHistory(q) {
        q.history.push({mapping: Object.assign({}, q.mapping), active: q.active});
        if (q.history.length > 50) {
            q.history.shift();
        }
    }

    /**
     * The gap a tile is in, if any.
     *
     * @param {Object} q question state
     * @param {number} tileid tile row id
     * @returns {string} gap id, '' when none
     */
    gapOf(q, tileid) {
        const gap = q.gaps.find((g) => q.mapping[g.gapid] === tileid);
        return gap ? gap.gapid : '';
    }

    /**
     * The gap record of a gap id.
     *
     * @param {Object} q question state
     * @param {string} gapid gap id
     * @returns {Object|undefined}
     */
    gap(q, gapid) {
        return q.gaps.find((g) => g.gapid === gapid);
    }

    /**
     * Tap on a tile: play it (when enabled) and place it in the active gap, then move to the next empty gap.
     * A tile already in another gap swaps with the target's tile, or moves when the target is empty.
     *
     * @param {number} tileid tile row id
     */
    chooseTile(tileid) {
        const q = this.cur;
        if (!q || !q.tiles.has(tileid)) {
            return;
        }
        if (this.settings.tileaudio) {
            this.playTile(tileid);
        }
        if (!this.editable() || !q.active) {
            return;
        }
        const target = q.active;
        const from = this.gapOf(q, tileid);
        if (from === target) {
            return;
        }
        this.pushHistory(q);
        const displaced = q.mapping[target];
        let swapped = false;
        if (from) {
            q.mapping[from] = displaced || 0;
            swapped = !!displaced;
        }
        q.mapping[target] = tileid;

        const order = q.gaps.map((g) => g.gapid);
        const start = order.indexOf(target);
        let next = '';
        for (let i = 1; i <= order.length; i++) {
            const candidate = order[(start + i) % order.length];
            if (!q.mapping[candidate]) {
                next = candidate;
                break;
            }
        }
        q.active = next || target;
        this.changed(q);

        const label = q.tiles.get(tileid).label;
        const number = this.gap(q, target).number;
        let text = swapped
            ? this.str('swapped', {label, number, other: q.tiles.get(displaced).label, othernumber: this.gap(q, from).number})
            : this.str('placed', {label, number});
        text += ' ' + this.remainingText(q);
        this.announce(text);
    }

    /**
     * Make a gap the target of the next tile.
     *
     * @param {string} gapid gap id
     */
    selectGap(gapid) {
        const q = this.cur;
        if (!this.editable() || !(gapid in q.mapping)) {
            return;
        }
        q.active = gapid;
        this.drawMapping();
        this.announce(this.str('gapselected', this.gap(q, gapid).number));
    }

    /**
     * Return a gap's tile to the bank.
     *
     * @param {string} gapid gap id
     */
    clearGap(gapid) {
        const q = this.cur;
        if (!this.editable() || !q.mapping[gapid]) {
            return;
        }
        this.pushHistory(q);
        q.mapping[gapid] = 0;
        q.active = gapid;
        this.changed(q);
        this.announce(this.str('gapcleared', this.gap(q, gapid).number) + ' ' + this.remainingText(q));
        const button = q.element.querySelector(`.missingphrase-gap[data-gapid="${CSS.escape(gapid)}"]`);
        if (button) {
            button.focus();
        }
    }

    /**
     * Undo the last change of the draft.
     */
    undo() {
        const q = this.cur;
        if (!this.editable() || !q.history.length) {
            return;
        }
        const previous = q.history.pop();
        q.mapping = previous.mapping;
        q.active = previous.active;
        this.changed(q);
        this.announce(this.str('undone') + ' ' + this.remainingText(q));
    }

    /**
     * Clear every gap and select the first.
     */
    resetAnswer() {
        const q = this.cur;
        if (!this.editable()) {
            return;
        }
        this.pushHistory(q);
        q.gaps.forEach((gap) => {
            q.mapping[gap.gapid] = 0;
        });
        q.active = q.gaps.length ? q.gaps[0].gapid : '';
        this.changed(q);
        this.announce(this.str('resetdone') + ' ' + this.remainingText(q));
    }

    /**
     * "2 gaps left to fill." or "All gaps are filled."
     *
     * @param {Object} q question state
     * @returns {string}
     */
    remainingText(q) {
        const remaining = q.gaps.filter((gap) => !q.mapping[gap.gapid]).length;
        if (remaining === 0) {
            return this.str('allgapsfilled');
        }
        return remaining === 1 ? this.str('gapleft') : this.str('gapsleft', remaining);
    }

    /**
     * After a change of the draft: redraw and save it soon.
     *
     * @param {Object} q question state
     */
    changed(q) {
        this.drawMapping();
        if (this.preview) {
            return;
        }
        window.clearTimeout(this.draftTimer);
        if (!this.draftPending) {
            // Behat waits for the delayed save too.
            this.draftPending = new Pending('mod_missingphrase/player:draftdelay');
        }
        this.draftTimer = window.setTimeout(() => this.saveDraft(q), DRAFT_DELAY);
    }

    /**
     * Cancel a draft save that has not started yet.
     */
    cancelDraftTimer() {
        window.clearTimeout(this.draftTimer);
        this.draftTimer = null;
        this.releaseDraftPending();
    }

    /**
     * Resolve the Pending of a waiting draft save.
     */
    releaseDraftPending() {
        if (this.draftPending) {
            this.draftPending.resolve();
            this.draftPending = null;
        }
    }

    /**
     * The mapping as the JSON the server takes.
     *
     * @param {Object} q question state
     * @returns {string}
     */
    answerJson(q) {
        const answer = {};
        q.gaps.forEach((gap) => {
            answer[gap.gapid] = q.mapping[gap.gapid] || 0;
        });
        return JSON.stringify(answer);
    }

    /**
     * Save the draft now if a save is waiting (page being left).
     */
    flushDraft() {
        if (this.draftTimer && this.live) {
            window.clearTimeout(this.draftTimer);
            this.draftTimer = null;
            this.saveDraft(this.live);
        }
    }

    /**
     * Save the draft of the open question (one request at a time). A refused save (another window changed or
     * submitted it) reloads the question from the server rather than overwriting newer state.
     *
     * @param {Object} q question state
     * @returns {Promise}
     */
    async saveDraft(q) {
        this.draftTimer = null;
        if (this.preview || q.submitted || q.locked || q.readonly) {
            this.releaseDraftPending();
            return;
        }
        if (this.draftInFlight) {
            this.draftAgain = true;
            return;
        }
        this.draftInFlight = true;
        const pending = new Pending('mod_missingphrase/player:draft');
        try {
            const result = await call('mod_missingphrase_save_draft', {
                attemptid: this.attemptid,
                slot: q.slot,
                answer: this.answerJson(q),
                draftrev: q.draftrev,
            });
            q.draftrev = result.draftrev;
            if (!result.saved && !this.draftAgain && !q.submitted && !q.locked) {
                await this.reloadAfterConflict(q);
            }
        } catch (e) {
            // A draft that could not be saved stays on screen; the next change tries again.
        } finally {
            this.draftInFlight = false;
            pending.resolve();
            if (this.draftAgain) {
                this.draftAgain = false;
                this.changed(q);
            } else if (!this.draftTimer) {
                this.releaseDraftPending();
            }
        }
    }

    /**
     * The server refused a draft: show what it has (the other window's draft, or the submitted question).
     *
     * @param {Object} q question state
     * @returns {Promise}
     */
    async reloadAfterConflict(q) {
        const result = await call('mod_missingphrase_get_slot', {attemptid: this.attemptid, slot: q.slot});
        this.applyState(result.state);
        const data = result.slotdata;
        this.slots.set(q.slot, data);
        if (data.submitted) {
            this.live = null;
            if (this.cur === q) {
                await this.showSlot(q.slot);
            }
            return;
        }
        q.draftrev = data.draftrev;
        this.loadMapping(q, data.draft);
        q.history = [];
        if (this.cur === q) {
            this.drawMapping();
            this.announce(this.str('draftchanged'));
        }
    }

    // Submitting.

    /**
     * Submit the open question (or mark the preview). The question is locked while waiting; a failure keeps the
     * draft and the same idempotency key, so pressing Submit again cannot score twice.
     *
     * @returns {Promise}
     */
    async submit() {
        const q = this.cur;
        if (!this.editable() || q.gaps.some((gap) => !q.mapping[gap.gapid])) {
            return;
        }
        this.cancelDraftTimer();
        q.locked = true;
        this.drawMapping();
        this.drawProgress();
        this.showError('');
        const button = q.element.querySelector('[data-action="submit"]');
        if (button) {
            button.setAttribute('aria-busy', 'true');
        }
        this.announce(this.str('submitting'));
        if (!q.requestkey) {
            q.requestkey = makeKey();
        }
        const pending = new Pending('mod_missingphrase/player:submit');
        try {
            if (this.preview) {
                const result = await call('mod_missingphrase_preview_submit', {
                    cmid: this.cmid,
                    questionid: this.questionid,
                    qrevid: q.question.qrevid,
                    answer: this.answerJson(q),
                });
                q.locked = false;
                q.submitted = true;
                q.feedback = result.feedback;
            } else {
                const result = await call('mod_missingphrase_submit_answer', {
                    attemptid: this.attemptid,
                    slot: q.slot,
                    answer: this.answerJson(q),
                    requestkey: q.requestkey,
                });
                q.locked = false;
                q.submitted = true;
                q.feedback = result.feedback;
                this.applyState(result.state);
                this.slots.set(q.slot, {
                    slot: q.slot,
                    number: q.number,
                    question: q.question,
                    submitted: true,
                    feedback: result.feedback,
                    draft: [],
                    draftrev: 0,
                });
                this.live = null;
                if (result.nextslotdata) {
                    this.slots.set(result.nextslotdata.slot, result.nextslotdata);
                }
                if (result.finished) {
                    this.summary = result.summary;
                }
                this.preloadQuestion(q);
            }
            if (this.cur === q) {
                await this.showFeedback(q.feedback, true);
            }
        } catch (e) {
            q.locked = false;
            if (this.cur === q) {
                this.drawMapping();
                this.drawProgress();
                this.showError((e && e.message) ? e.message : this.str('errorsubmit'));
                if (button) {
                    button.focus();
                }
            }
        } finally {
            if (button) {
                button.removeAttribute('aria-busy');
            }
            pending.resolve();
        }
    }

    /**
     * Show (or clear) the error line above Submit.
     *
     * @param {string} message plain text, '' to hide
     */
    showError(message) {
        const region = this.cur && this.cur.element ? this.cur.element.querySelector('[data-region="error"]') : null;
        if (region) {
            region.textContent = message;
            toggle(region, message !== '');
        }
    }

    /**
     * Skip the open question.
     *
     * @returns {Promise}
     */
    async skip() {
        const q = this.cur;
        if (!this.editable()) {
            return;
        }
        this.cancelDraftTimer();
        this.stopAll();
        const result = await call('mod_missingphrase_skip_question', {attemptid: this.attemptid, slot: q.slot});
        this.applyState(result.state);
        this.live = null;
        this.slots.delete(q.slot);
        this.announce(this.str('skipped'));
        if (result.finished) {
            await this.showSummary(result.summary);
            return;
        }
        if (result.nextslotdata) {
            this.slots.set(result.nextslotdata.slot, result.nextslotdata);
        }
        await this.showSlot(this.state.position);
    }

    // Feedback.

    /**
     * Show the feedback of a submitted question: marks on the gaps, the feedback panel, and (fresh only) the
     * complete recording followed by the automatic move on.
     *
     * @param {Object} feedback questions::feedback_data()
     * @param {boolean} fresh just submitted (autoplay and countdown)
     * @returns {Promise}
     */
    async showFeedback(feedback, fresh) {
        const q = this.cur;
        q.gaps.forEach((gap) => {
            const result = feedback.gaps.find((g) => g.gapid === gap.gapid);
            const button = q.element.querySelector(`.missingphrase-gap[data-gapid="${CSS.escape(gap.gapid)}"]`);
            if (!result || !button) {
                return;
            }
            q.mapping[gap.gapid] = result.selectedtile;
            button.querySelector('[data-region="gaptext"]').textContent = result.selectedlabel;
            button.classList.add(result.correct ? 'missingphrase-gap-correct' : 'missingphrase-gap-incorrect');
            button.querySelector('[data-region="gapmark"]').innerHTML = result.correct ? ICON_TICK : ICON_CROSS;
            button.setAttribute('aria-label', this.str(result.correct ? 'gapresultcorrect' : 'gapresultincorrect', {
                number: gap.number,
                label: result.selectedlabel,
            }));
        });
        this.drawMapping();
        ['editactions', 'submitrow', 'note', 'gapstatus', 'error'].forEach((name) => {
            toggle(q.element.querySelector(`[data-region="${name}"]`), false);
        });
        toggle(q.element.querySelector('.missingphrase-tapnote'), false);

        const context = Object.assign({}, feedback, {
            multigap: q.gaps.length > 1,
            hasfull: feedback.fullurl !== '',
            lang: q.question.lang,
            preview: this.preview,
            readonly: !fresh,
        });
        const {html, js} = await Templates.renderForPromise('mod_missingphrase/player_feedback', context);
        const region = q.element.querySelector('[data-region="feedback"]');
        Templates.replaceNodeContents(region, html, js);
        toggle(region, true);
        this.drawProgress();
        if (!fresh) {
            return;
        }
        const panel = region.querySelector('[data-region="feedbackpanel"]');
        if (panel) {
            panel.focus();
        }
        const headline = region.querySelector('.missingphrase-feedback-headline');
        this.announce(headline ? headline.textContent.trim() : '');
        if (feedback.fullurl !== '' && this.settings.fullautoplay) {
            this.playFull(true);
        } else if (this.cur) {
            // Nothing plays by itself: count the feedback pause down from now.
            this.startCountdown(this.cur);
        }
    }

    /**
     * Play the complete recording of the question on screen.
     *
     * @param {boolean} advance move on afterwards (when the activity does)
     */
    playFull(advance) {
        const q = this.cur;
        if (!q || !q.feedback || q.feedback.fullurl === '') {
            return;
        }
        const button = q.element.querySelector('[data-action="replayfull"]');
        this.setAudioStatus('');
        this.audio.play(q.feedback.fullurl, {
            onstart: () => {
                this.speaking(true, button);
                this.recordPlay(q, 'full', 0);
            },
            onfinish: (reason) => {
                this.speaking(false, button);
                if (this.cur !== q) {
                    return;
                }
                if (reason === 'ended') {
                    if (advance) {
                        this.startCountdown(q);
                    }
                } else if (reason === 'blocked') {
                    this.setAudioStatus(this.str('fullblocked'));
                } else if (reason === 'error') {
                    this.setAudioStatus(this.str('audioerror'));
                }
            },
        });
    }

    /**
     * Replay the complete recording (never followed by an automatic move on).
     */
    replayFull() {
        this.cancelCountdown(false);
        this.playFull(false);
    }

    /**
     * Show (or clear) the audio status line of the feedback.
     *
     * @param {string} text plain text, '' to hide
     */
    setAudioStatus(text) {
        const line = this.cur && this.cur.element ? this.cur.element.querySelector('[data-region="audiostatus"]') : null;
        if (line) {
            line.textContent = text;
            toggle(line, text !== '');
        }
    }

    /**
     * After the complete recording: count down the feedback pause, then move on. The learner can stop it.
     *
     * @param {Object} q question state
     */
    startCountdown(q) {
        if (!this.settings.autoadvance || this.preview || this.cur !== q || !q.submitted) {
            return;
        }
        this.cancelCountdown(false);
        let left = this.settings.feedbackpause;
        const region = q.element.querySelector('[data-region="countdown"]');
        const text = q.element.querySelector('[data-region="countdowntext"]');
        const tick = () => {
            if (this.cur !== q) {
                this.cancelCountdown(false);
                return;
            }
            if (left <= 0) {
                this.cancelCountdown(false);
                this.run(() => this.goNext());
                return;
            }
            if (text) {
                text.textContent = this.str('countdown', left);
            }
            toggle(region, true);
            left--;
            this.countdownTimer = window.setTimeout(tick, 1000);
        };
        tick();
    }

    /**
     * Stop the automatic move on.
     *
     * @param {boolean} byLearner the learner pressed the stop button (announce it)
     */
    cancelCountdown(byLearner) {
        window.clearTimeout(this.countdownTimer);
        this.countdownTimer = null;
        const region = this.cur && this.cur.element ? this.cur.element.querySelector('[data-region="countdown"]') : null;
        toggle(region, false);
        if (byLearner) {
            this.announce(this.str('advancestopped'));
            const next = this.nav.querySelector('[data-action="next"]');
            if (next && !next.disabled && !this.nav.hidden) {
                next.focus();
            }
        }
    }

    // Audio.

    /**
     * Play the incomplete sentence.
     *
     * @param {boolean} [auto] started automatically (a refusal waits for the learner's next tap)
     */
    playPrompt(auto = false) {
        const q = this.cur;
        if (!q || q.question.prompturl === '') {
            return;
        }
        this.cancelCountdown(false);
        const button = q.element.querySelector('[data-action="playprompt"]');
        this.audio.play(q.question.prompturl, {
            onstart: () => {
                this.speaking(true, button);
                this.recordPlay(q, 'prompt', 0);
            },
            onfinish: (reason) => {
                this.speaking(false, button);
                if (this.cur !== q) {
                    return;
                }
                if (reason === 'blocked' && auto) {
                    this.awaitGesture = true;
                } else if (reason === 'error' || reason === 'blocked') {
                    this.announce(this.str(reason === 'error' ? 'audioerror' : 'audioblocked'));
                }
            },
        });
    }

    /**
     * Play a tile's recording (never changes the answer).
     *
     * @param {number} tileid tile row id
     */
    playTile(tileid) {
        const q = this.cur;
        const tile = q ? q.tiles.get(tileid) : null;
        if (!tile || tile.audiourl === '') {
            return;
        }
        this.cancelCountdown(false);
        const button = q.element.querySelector(`[data-action="playtile"][data-tileid="${tileid}"]`);
        this.audio.play(tile.audiourl, {
            onstart: () => {
                this.speaking(true, button);
                this.recordPlay(q, 'tile', tileid);
            },
            onfinish: (reason) => {
                this.speaking(false, button);
                if (this.cur === q && reason === 'error') {
                    this.announce(this.str('audioerror'));
                }
            },
        });
    }

    /**
     * Show that a recording is playing (the control, and the mascot's "speaking" look).
     *
     * @param {boolean} on playing
     * @param {HTMLElement|null} button the control that plays it
     */
    speaking(on, button) {
        if (button) {
            button.classList.toggle('missingphrase-playing', on);
        }
        const mascot = this.cur && this.cur.element ? this.cur.element.querySelector('[data-region="mascot"]') : null;
        if (mascot) {
            mascot.classList.toggle('missingphrase-speaking', on);
        }
    }

    /**
     * Count a playback start (fire and forget; never in preview).
     *
     * @param {Object} q question state
     * @param {string} role prompt, full or tile
     * @param {number} tileid tile row id for role tile
     */
    recordPlay(q, role, tileid) {
        if (this.preview || !this.attemptid) {
            return;
        }
        call('mod_missingphrase_record_play', {attemptid: this.attemptid, slot: q.slot, role, tile: tileid})
            .catch(() => null);
    }

    /**
     * Stop the recording and the countdown.
     */
    stopAll() {
        this.cancelCountdown(false);
        this.audio.stop();
        this.awaitGesture = false;
    }

    // Navigation.

    /**
     * Previous: the question before the one on screen, read-only.
     *
     * @returns {Promise}
     */
    async goPrevious() {
        if (!this.cur || this.cur.slot <= 0) {
            return;
        }
        this.flushDraft();
        await this.showSlot(this.cur.slot - 1);
    }

    /**
     * Next: after a submission, the next question (or the summary after the last one); in review, the next question.
     *
     * @returns {Promise}
     */
    async goNext() {
        const q = this.cur;
        if (!q || (!q.submitted && !q.readonly)) {
            return;
        }
        this.stopAll();
        const state = this.state;
        if (state.finished) {
            if (q.slot + 1 < state.slotcount) {
                await this.showSlot(q.slot + 1);
            } else {
                await this.showSummary(this.summary);
            }
            return;
        }
        await this.showSlot(Math.min(q.slot + 1, state.position));
    }

    // Summary.

    /**
     * Show the summary of the finished session.
     *
     * @param {Object|null} summary session::get_summary(), fetched when null
     * @returns {Promise}
     */
    async showSummary(summary) {
        this.stopAll();
        if (!summary) {
            const result = await call('mod_missingphrase_get_summary', {attemptid: this.attemptid, finish: false});
            this.applyState(result.state);
            summary = result.summary;
        }
        this.summary = summary;
        summary.reviewing = true;
        const lang = this.cur ? this.cur.question.lang : '';
        const context = {
            isrevision: summary.sessiontype === 1,
            showdetails: this.settings.showsummary,
            total: summary.total,
            submitted: summary.submitted,
            omitted: summary.omitted,
            fullycorrect: summary.fullycorrect,
            percent: formatNumber(summary.percent),
            graded: summary.graded && summary.grade !== null,
            grade: summary.grade === null ? '' : formatNumber(summary.grade),
            maxgrade: formatNumber(summary.maxgrade),
            gradepolicy: this.settings.gradepolicy,
            questions: summary.questions.map((item) => Object.assign({}, item, {
                partial: item.submitted && !item.fullycorrect,
            })),
            hasomissions: summary.hasomissions,
            canrevise: summary.canrevise,
            canretry: summary.canretry,
            canreview: summary.total > 0,
            hasattemptsleft: summary.attemptsleft !== null,
            attemptsleft: summary.attemptsleft === null ? 0 : summary.attemptsleft,
            lang,
            courseurl: this.settings.courseurl,
        };
        const {html, js} = await Templates.renderForPromise('mod_missingphrase/summary', context);
        Templates.replaceNodeContents(this.screen, html, js);
        this.view = 'summary';
        this.cur = null;
        this.drawProgress();
        toggle(this.pill, false);
        const heading = this.screen.querySelector('.missingphrase-summary-heading');
        if (heading) {
            heading.focus();
            this.announce(heading.textContent.trim());
        }
    }

    // Preview.

    /**
     * Load the previewed question.
     *
     * @returns {Promise}
     */
    async loadPreview() {
        const result = await call('mod_missingphrase_preview_question', {cmid: this.cmid, questionid: this.questionid});
        this.previewData = {slot: 0, number: 1, question: result.question, submitted: false, feedback: null, draftrev: 0};
        await this.showPreview();
    }

    /**
     * Show the previewed question afresh.
     *
     * @returns {Promise}
     */
    async showPreview() {
        this.stopAll();
        const q = this.newQuestion(this.previewData, false);
        await this.render(q, true);
    }
}

/**
 * Start the player on view.php or preview.php.
 *
 * @param {string} rootid id of the player's root element
 */
export const init = (rootid) => {
    const root = document.getElementById(rootid);
    if (!root || root.dataset.initialised === '1') {
        return;
    }
    root.dataset.initialised = '1';
    const player = new Player(root);
    player.init().catch(Notification.exception);
};
