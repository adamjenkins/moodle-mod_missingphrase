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
 * Audio for the Missing Phrase player: one recording at a time, preloading, and stale events ignored.
 *
 * Every play gets a token; events of an older play (one that was stopped or replaced) are ignored, so a late
 * "ended" can never advance a different question. Starting a recording in one player stops the recordings of every
 * other player on the page (a document-level event).
 *
 * @module     mod_missingphrase/player_audio
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @var {string} Document-level event fired when a player starts a recording. */
const PLAY_EVENT = 'mod_missingphrase:play';

/**
 * One audio channel.
 */
export default class AudioManager {
    /**
     * Constructor.
     *
     * @param {string} owner id of the owning player (its root element id)
     */
    constructor(owner) {
        this.owner = owner;
        /** @var {Map<string, HTMLAudioElement>} audio elements by URL */
        this.cache = new Map();
        /** @var {Object|null} the recording playing: audio, token, onfinish, detach */
        this.current = null;
        this.token = 0;
        document.addEventListener(PLAY_EVENT, (e) => {
            if (e.detail && e.detail.owner !== this.owner) {
                this.stop();
            }
        });
        window.addEventListener('pagehide', () => this.stop());
    }

    /**
     * The audio element of a URL, created (and loading) on first use.
     *
     * @param {string} url recording URL
     * @returns {HTMLAudioElement}
     */
    get(url) {
        let audio = this.cache.get(url);
        if (!audio) {
            audio = new Audio();
            audio.preload = 'auto';
            audio.src = url;
            this.cache.set(url, audio);
        }
        return audio;
    }

    /**
     * Start loading recordings, and forget the cached ones not in the list (a bounded cache).
     *
     * @param {string[]} urls URLs to keep and preload, most important first
     * @param {string[]} [keep] other URLs to keep without preloading
     */
    preload(urls, keep = []) {
        const wanted = urls.filter((url) => !!url);
        const keepall = new Set(wanted.concat(keep.filter((url) => !!url)));
        for (const url of Array.from(this.cache.keys())) {
            const playing = this.current && this.current.audio === this.cache.get(url);
            if (!keepall.has(url) && !playing) {
                this.cache.delete(url);
            }
        }
        wanted.forEach((url) => this.get(url));
    }

    /**
     * Play a recording, stopping any other first.
     *
     * @param {string} url recording URL
     * @param {Object} handlers onstart() when playback really starts; onfinish(reason) once, with reason
     *      'ended', 'stopped', 'blocked' (autoplay refused) or 'error'
     * @returns {number} the play's token
     */
    play(url, handlers = {}) {
        this.stop();
        const token = ++this.token;
        const audio = this.get(url);
        const entry = {audio, token, started: false, done: false};
        const finish = (reason) => {
            if (entry.done) {
                return;
            }
            entry.done = true;
            entry.detach();
            if (this.current === entry) {
                this.current = null;
            }
            if (handlers.onfinish) {
                handlers.onfinish(reason);
            }
        };
        const onPlaying = () => {
            if (token !== this.token || entry.started) {
                return;
            }
            entry.started = true;
            if (handlers.onstart) {
                handlers.onstart();
            }
        };
        const onEnded = () => {
            if (token === this.token) {
                finish('ended');
            }
        };
        const onError = () => {
            if (token === this.token) {
                finish('error');
            }
        };
        entry.detach = () => {
            audio.removeEventListener('playing', onPlaying);
            audio.removeEventListener('ended', onEnded);
            audio.removeEventListener('error', onError);
        };
        entry.finish = finish;
        audio.addEventListener('playing', onPlaying);
        audio.addEventListener('ended', onEnded);
        audio.addEventListener('error', onError);
        this.current = entry;

        document.dispatchEvent(new CustomEvent(PLAY_EVENT, {detail: {owner: this.owner}}));
        try {
            audio.currentTime = 0;
        } catch (e) {
            // Not seekable yet: it plays from the start anyway.
        }
        let promise = null;
        try {
            promise = audio.play();
        } catch (e) {
            finish('error');
            return token;
        }
        if (promise && typeof promise.catch === 'function') {
            promise.catch((err) => {
                if (token === this.token) {
                    finish(err && err.name === 'NotAllowedError' ? 'blocked' : 'error');
                }
            });
        }
        return token;
    }

    /**
     * Stop the recording playing, if any (its onfinish gets 'stopped').
     */
    stop() {
        const entry = this.current;
        if (!entry) {
            return;
        }
        this.current = null;
        this.token++;
        try {
            entry.audio.pause();
        } catch (e) {
            // Nothing to stop.
        }
        entry.finish('stopped');
    }

    /**
     * Whether a play is still the current one.
     *
     * @param {number} token a play's token
     * @returns {boolean}
     */
    isCurrent(token) {
        return this.current !== null && this.current.token === token;
    }
}
