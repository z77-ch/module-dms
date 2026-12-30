/*
 * The media picker of one folder, browser part (module-dms, `_pickSlot` / `_pickSource`,
 * DMS-FOLDER-KEY-001). Loaded with the window (`load-script`). Two things, both convenience — the
 * window works without them (Rule 7):
 *
 * 1. The CHOICE of an element that has just come into the folder. The server names it with
 *    `dms-pick-fresh {region, id, adjust}` (an upload, also of a picture that was already there; «Übernehmen»
 *    from the Drive). It is the only
 *    one of its run → it is chosen: at once, or — `adjust`, «Bild anpassen» opens for it — when
 *    that dialog reports `dms-adjusted {region, id}`. With several nothing is chosen: a click does.
 *    Choosing = the picker's own form, submitted by its hidden button; the server judges the id like
 *    that of a clicked tile and answers with the commands that fill the field.
 *    A film has no id until its window «Video zuordnen» is applied: its run says `video` instead, and
 *    `dms-adjusted {region, id, video}` brings the id. All films of a run are ONE video.
 *
 * 2. The enlargement by HOVER. The buttons open it by `popovertarget`; here a mouse resting on a
 *    picture does too, beside the tile, and leaving closes it again. A click keeps it open.
 */
(function () {
    'use strict';

    window._Z77 = window._Z77 || {};
    if (_Z77.dmsMediaPick === true) return;   // every load of the window asks for the script: one listener
    if (!_Z77.core || !_Z77.core.fetch || !_Z77.core.fetch.registerCommand) return;
    _Z77.dmsMediaPick = true;

    /* ── the choice ──────────────────────────────────────────────────────── */

    var fresh   = {};   // region → {ids, adjust} of the run whose commands are running
    var pending = {};   // region → the element that waits for its «Bild anpassen», 'video' for a film's window

    function choose(region, id) {
        var root = document.querySelector('[data-dms-pick="' + CSS.escape(region) + '"]');
        var take = root ? root.querySelector('button[data-dms-pick-take]') : null;
        if (!take || !take.form) return;   // the picker was closed meanwhile
        take.value = String(id);
        take.form.requestSubmit(take);
    }

    /* A run's commands arrive one after the other in one go: decided after the last one. */
    _Z77.core.fetch.registerCommand('dms-pick-fresh', function (cmd) {
        var id = cmd && cmd.video === true ? 'video' : parseInt(cmd && cmd.id, 10);
        if (!(id === 'video' || id > 0) || typeof cmd.region !== 'string') return;
        var region = cmd.region;
        if (!fresh[region]) {
            fresh[region] = { ids: [], adjust: false };
            delete pending[region];
            setTimeout(function () {
                var run = fresh[region];
                delete fresh[region];
                if (run.ids.length !== 1) return;
                if (run.adjust || run.ids[0] === 'video') pending[region] = run.ids[0];
                else choose(region, run.ids[0]);
            }, 0);
        }
        if (fresh[region].ids.indexOf(id) === -1) fresh[region].ids.push(id);
        fresh[region].adjust = fresh[region].adjust || cmd.adjust === true;
    });

    _Z77.core.fetch.registerCommand('dms-adjusted', function (cmd) {
        var id = parseInt(cmd && cmd.id, 10);
        if (!(id > 0) || typeof cmd.region !== 'string' || pending[cmd.region] !== (cmd.video === true ? 'video' : id)) return;
        // A film whose window was closed while it was saved, and the window of a next film is open: that one is waited for.
        var film = cmd.video === true ? document.querySelector('dialog[open] [data-dms-video]') : null;
        if (film && !film.hasAttribute('data-dms-saving')) return;
        delete pending[cmd.region];
        // After the commands of the same answer: the dialog closes first.
        setTimeout(function () { choose(cmd.region, id); }, 0);
    });

    /* ── the enlargement by hover ────────────────────────────────────────── */

    var OPEN_AFTER  = 400;   // ms the mouse rests: crossing the grid opens nothing
    var CLOSE_AFTER = 250;   // ms to get from the tile into the enlargement

    var shown = null;        // the enlargement the hover opened, until a click keeps it
    var openTimer  = null;
    var closeTimer = null;

    function isOpen(pop) {
        try { return pop.matches(':popover-open'); } catch (e) { return false; }
    }

    /* Beside the tile, inside the screen — the mouse stays on the tile. */
    function place(pop, tile) {
        var t = tile.getBoundingClientRect();
        var w = pop.offsetWidth;
        var h = pop.offsetHeight;
        var left = t.right + 8 + w <= window.innerWidth ? t.right + 8 : t.left - 8 - w;
        if (left < 8) return;   // no room on either side: where the browser puts it, in the middle
        pop.style.margin = '0';
        pop.style.inset  = 'auto';
        pop.style.left   = left + 'px';
        pop.style.top    = Math.max(8, Math.min(t.top, window.innerHeight - h - 8)) + 'px';
    }

    function openFor(tile) {
        var pop = document.getElementById(tile.getAttribute('data-dms-pick-tile'));
        if (!pop || typeof pop.showPopover !== 'function' || !tile.isConnected || isOpen(pop)) return;
        // Something the person opened stays: a kept enlargement, the folder filter.
        try { if (document.querySelector(':popover-open') && !(shown && isOpen(shown))) return; } catch (e) { return; }
        pop.showPopover();
        place(pop, tile);
        shown = pop;
    }

    document.addEventListener('pointerover', function (e) {
        if (e.pointerType !== 'mouse' || !e.target.closest) return;
        var tile = e.target.closest('[data-dms-pick-tile]');
        clearTimeout(openTimer);
        if (shown && !isOpen(shown)) shown = null;     // closed by Esc, or gone with a reloaded page
        if (shown && tile && tile.contains(shown)) {   // the tile of the open one, or the enlargement itself
            clearTimeout(closeTimer);
            closeTimer = null;
            return;
        }
        if (shown && !closeTimer) {
            closeTimer = setTimeout(function () {
                closeTimer = null;
                if (shown && isOpen(shown)) shown.hidePopover();
                shown = null;
            }, CLOSE_AFTER);
        }
        if (tile && e.target.closest('.dms-pick__take, .dms-pick__info')) {
            openTimer = setTimeout(function () { openFor(tile); }, OPEN_AFTER);
        }
    });

    /* A click on the tile or in the enlargement keeps it open: from now on Esc or a click beside it closes. */
    document.addEventListener('click', function (e) {
        var tile = e.target.closest ? e.target.closest('[data-dms-pick-tile]') : null;
        if (!tile) return;
        var pop = document.getElementById(tile.getAttribute('data-dms-pick-tile'));
        if (pop && !isOpen(pop)) pop.removeAttribute('style');   // opened by the click: in the middle
        clearTimeout(openTimer);
        clearTimeout(closeTimer);
        closeTimer = null;
        shown = null;
    }, true);

    /* «Übernehmen» sent: the enlargement goes, so an answer (a refusal, the dialog) is seen. */
    document.addEventListener('submit', function (e) {
        var pop = e.submitter && e.submitter.closest ? e.submitter.closest('.dms-pick__zoom') : null;
        if (pop) setTimeout(function () { if (isOpen(pop)) pop.hidePopover(); }, 0);
    }, true);
}());
