/**
 * documents/image-adjust.js — «Bild anpassen» in the Drive (DMS-IMAGE-OUT-001 stage 5, board
 * «Bildwerkzeug Drive» 3a / 3b, owner 2026-12-28). Loaded with the dialog (`load-script`, init
 * `dms-image-adjust`), re-run for every picture of the queue.
 *
 * Step «Ausschnitt wählen»: the frame on the large picture — drag it, pull a corner (the opposite
 * one stays), arrows move it (Shift: further), + / − change its size; «Motiv heranholen» runs from
 * the widest frame of the type's form to the narrowest one that still has the type's largest size
 * in pixels (nothing is ever enlarged); «Schärfe-Reserve» says how much is left. The frame writes
 * the form's four numbers; without this script those numbers are the control.
 *
 * Step «Vorschau»: the cropped original (left) and our version (right) of the type's largest
 * size under one divider; «Ganzes Bild» fits, «100 %» shows one picture pixel on one screen pixel,
 * «200 %» two; drag the picture to look around, drag the divider or move it with the arrow keys.
 * Each change of a select asks the server for a new preview after a pause — the server keeps the
 * master and throttles; nothing here decides what is stored (Rule 7).
 *
 * In a folder with several image types step 1 has the select «Bildtyp»: a change fetches the dialog
 * again for that type — the server draws the frame in the middle, as large as possible, and names
 * the type everywhere; a refused change puts the select back.
 *
 * The queue of an upload run: with «Bilder einzeln anpassen» on, every saved picture answers a
 * `dms-adjust` command {id, url}; the ids are collected and the dialog opens ONCE for all of them
 * («1 von 3», «Nächstes Bild»). The Drive's upload window and the media picker load this script for
 * it; the picker's `url` names its grid (`region=`), which the server refreshes instead of the
 * Drive's panes, and `known` marks a picture that was already in the folder (`&known=` of the dialog's
 * address, where the server makes a sentence of it). The dialog is a popup and stands above the window that asked for it; when that
 * window itself stands over a popup (the picker over a content form), core.js opens a further dialog
 * in front and the form below stays (the popup stack, POPUP-STACK-001).
 *
 * Rule 7 besides: no markup built from data, texts with textContent, addresses only from the
 * server (the data island and the answers), no storage.
 */
(function () {
    'use strict';

    var NUDGE = 10, NUDGE_BIG = 100, STEP = 40, STAGE_MAX_HEIGHT = 620, PAUSE = 450;

    /* The picture the popup shows now — its preview files go when the dialog closes or moves on. */
    var current = null;

    function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

    function weight(bytes) {
        if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function discard(state) {
        if (!state || !state.url || !window._Z77 || !_Z77.core || !_Z77.core.fetch) return;
        _Z77.core.fetch.post(state.url, { id: state.id, entity_csrf: state.csrf });
    }

    function init(scope) {
        var root = scope && scope.querySelector ? scope.querySelector('[data-dms-adjust]') : null;
        if (!root || root._dmsAdjust) return;
        root._dmsAdjust = true;

        var island = root.querySelector('script[data-adjust-data]');
        var cfg;
        try { cfg = JSON.parse(island ? island.textContent : ''); } catch (e) { return; }
        var form = root.querySelector('form.dms-adjust__form');
        if (!form) return;
        var csrf = form.querySelector('input[name="entity_csrf"]').value;

        current = { id: cfg.id, csrf: csrf, url: cfg.urls.discard };
        var dialog = root.closest('dialog');
        if (dialog && !dialog._dmsAdjustClose) {
            dialog._dmsAdjustClose = true;
            dialog.addEventListener('close', function () { discard(current); current = null; });
        }

        var W = cfg.width, H = cfg.height, aspect = cfg.aspect, target = cfg.target;
        var widest = aspect ? Math.min(W, Math.floor(H * aspect + 1e-6)) : W;
        var least  = Math.min(target.w, widest);
        var numbers = {};
        ['x', 'y', 'w', 'h'].forEach(function (k) { numbers[k] = form.querySelector('[data-adjust-number="' + k + '"]'); });

        var frame = cfg.crop ? { x: cfg.crop.x, y: cfg.crop.y, w: cfg.crop.w, h: cfg.crop.h } : { x: 0, y: 0, w: W, h: H };

        /* ── the frame, in pixels of the picture ─────────────────────────── */

        function heightFor(w) { return Math.max(1, Math.round(w / aspect)); }
        function widestIn(roomW, roomH) { return aspect ? Math.min(roomW, Math.floor(roomH * aspect + 1e-6)) : roomW; }
        function place(f, x, y) {
            return { x: Math.round(clamp(x, 0, W - f.w)), y: Math.round(clamp(y, 0, H - f.h)), w: f.w, h: f.h };
        }
        function sized(f, w) {
            w = clamp(Math.round(w), least, widest);
            var h = aspect ? Math.min(H, heightFor(w)) : clamp(Math.round(f.h * w / f.w), 1, H);
            return place({ w: w, h: h }, f.x + (f.w - w) / 2, f.y + (f.h - h) / 2);
        }
        function centred(w) {
            var f = sized(frame, w);
            return place(f, (W - f.w) / 2, (H - f.h) / 2);
        }
        function fromCorner(start, corner, dx, dy) {
            var west = corner.indexOf('w') !== -1, north = corner.indexOf('n') !== -1;
            var ax = west ? start.x + start.w : start.x, ay = north ? start.y + start.h : start.y;
            var roomW = west ? ax : W - ax, roomH = north ? ay : H - ay;
            var w, h;
            if (aspect) {
                var byX = start.w + (west ? -dx : dx);
                var byY = (start.h + (north ? -dy : dy)) * aspect;
                w = Math.abs(byX - start.w) >= Math.abs(byY - start.w) ? byX : byY;
                w = Math.max(Math.min(least, widestIn(roomW, roomH)), Math.min(Math.round(w), widestIn(roomW, roomH)));
                h = Math.min(roomH, heightFor(w));
            } else {
                w = clamp(Math.round(start.w + (west ? -dx : dx)), Math.min(least, roomW), roomW);
                h = clamp(Math.round(start.h + (north ? -dy : dy)), 1, roomH);
            }
            return { x: west ? ax - w : ax, y: north ? ay - h : ay, w: w, h: h };
        }
        function reserve(f) {
            var factor = f.w / target.w;
            var fill = clamp(factor - 1, 0, 1);
            if (factor < 1) return [0, 'Dafür hat das Bild zu wenig Pixel.'];
            if (factor === 1) return [0, 'Keine Reserve mehr. Näher geht nicht, sonst wird das Bild unscharf.'];
            if (fill < 0.25) return [fill, 'Wenig Reserve: Viel näher geht nicht.'];
            return [fill, fill < 0.75 ? 'Genug Reserve: Du kannst noch etwas näher heran.' : 'Viel Reserve: Du kannst noch deutlich näher heran.'];
        }

        /* ── step 1: the stage ───────────────────────────────────────────── */

        var mat   = root.querySelector('[data-adjust-mat]');
        var stage = root.querySelector('[data-adjust-stage]');
        var img   = root.querySelector('[data-adjust-stage-img]');
        var box   = root.querySelector('[data-adjust-frame]');
        var zoom  = root.querySelector('[data-adjust-zoom]');
        var fill  = root.querySelector('[data-adjust-reserve]');
        var text  = root.querySelector('[data-adjust-reserve-text]');
        var scale = 1; // CSS px per picture px

        zoom.min = String(least);
        zoom.max = String(widest);
        zoom.disabled = least >= widest;

        function writeNumbers(silent) {
            var full = frame.x === 0 && frame.y === 0 && frame.w === W && frame.h === H;
            ['x', 'y', 'w', 'h'].forEach(function (k) {
                if (numbers[k]) numbers[k].value = full && !cfg.crop ? '' : String(frame[k]);
            });
            if (!silent && numbers.x) numbers.x.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function drawFrame() {
            box.style.transform = 'translate(' + (frame.x * scale) + 'px, ' + (frame.y * scale) + 'px)';
            box.style.width  = (frame.w * scale) + 'px';
            box.style.height = (frame.h * scale) + 'px';
            var grip = Math.min(44, frame.w * scale / 3, frame.h * scale / 3);
            box.querySelectorAll('[data-corner]').forEach(function (c) { c.style.width = c.style.height = grip + 'px'; });
            var r = reserve(frame);
            fill.style.width = (r[0] * 100) + '%';
            text.textContent = r[1];
            zoom.value = String(least + widest - frame.w);
            zoom.setAttribute('aria-valuetext', r[1]);
        }

        function setFrame(f, silent) {
            frame = f;
            drawFrame();
            writeNumbers(silent);
        }

        function layoutStage() {
            if (root.getAttribute('data-step') !== 'crop') return;
            var pad  = parseFloat(getComputedStyle(mat).paddingLeft) || 0;
            var room = mat.clientWidth - pad * 2;
            if (room <= 0) return;
            scale = Math.min(1, room / W, STAGE_MAX_HEIGHT / H);
            stage.style.width  = (W * scale) + 'px';
            stage.style.height = (H * scale) + 'px';
            img.style.width    = (W * scale) + 'px';
            img.style.height   = (H * scale) + 'px';
            drawFrame();
        }

        var drag = null;
        box.addEventListener('pointerdown', function (e) {
            if (drag || (e.pointerType === 'mouse' && e.button !== 0)) return;
            drag = { id: e.pointerId, x: e.clientX, y: e.clientY, corner: e.target.getAttribute('data-corner'), start: frame };
            box.setPointerCapture(e.pointerId);
            box.focus({ preventScroll: true });
            e.preventDefault();
        });
        box.addEventListener('pointermove', function (e) {
            if (!drag || e.pointerId !== drag.id) return;
            var dx = (e.clientX - drag.x) / scale, dy = (e.clientY - drag.y) / scale;
            setFrame(drag.corner ? fromCorner(drag.start, drag.corner, dx, dy) : place(drag.start, drag.start.x + dx, drag.start.y + dy));
        });
        ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (name) {
            box.addEventListener(name, function (e) { if (drag && e.pointerId === drag.id) drag = null; });
        });
        box.addEventListener('keydown', function (e) {
            if (e.ctrlKey || e.altKey || e.metaKey) return;
            var by = e.shiftKey ? NUDGE_BIG : NUDGE;
            var move = { ArrowLeft: [-by, 0], ArrowRight: [by, 0], ArrowUp: [0, -by], ArrowDown: [0, by] }[e.key];
            if (move) setFrame(place(frame, frame.x + move[0], frame.y + move[1]));
            else if (e.key === '+' || e.key === '-') setFrame(sized(frame, frame.w + (e.key === '+' ? -STEP : STEP)));
            else return;
            e.preventDefault();
        });
        zoom.addEventListener('input', function () { setFrame(sized(frame, least + widest - Number(zoom.value))); });
        root.querySelector('[data-adjust-widest]').addEventListener('click', function () { setFrame(centred(widest)); });
        root.querySelector('[data-adjust-centre]').addEventListener('click', function () { setFrame(centred(frame.w)); });
        img.addEventListener('error', function () { text.textContent = 'Das Bild liess sich nicht laden.'; });
        if (window.ResizeObserver) new ResizeObserver(layoutStage).observe(mat);

        /* ── step 2: the comparison ──────────────────────────────────────── */

        var viewer  = root.querySelector('[data-adjust-viewer]');
        var layers  = { original: root.querySelector('[data-adjust-layer="original"]'), ours: root.querySelector('[data-adjust-layer="ours"]') };
        var tags    = { original: root.querySelector('[data-adjust-tag="original"]'), ours: root.querySelector('[data-adjust-tag="ours"]') };
        var divider = root.querySelector('[data-adjust-divider]');
        var knob    = root.querySelector('[data-adjust-knob]');
        var wait    = root.querySelector('[data-adjust-wait]');
        var view    = { split: 0.5, scale: 'fit', s: 1, x: 0, y: 0, w: 0, h: 0, ready: false };

        function scaleOf(mode) {
            var dpr = window.devicePixelRatio || 1;
            if (mode === 'fit') return Math.min(1 / dpr, viewer.clientWidth / view.w, viewer.clientHeight / view.h);
            return Number(mode) / dpr;
        }

        function layoutViewer(keep) {
            if (!view.ready || root.getAttribute('data-step') !== 'preview') return;
            var VW = viewer.clientWidth, VH = viewer.clientHeight;
            var old = view.s, s = scaleOf(view.scale);
            // The point in the middle stays in the middle when the scale changes.
            var cx = keep ? (VW / 2 - view.x) / old : view.w / 2, cy = keep ? (VH / 2 - view.y) / old : view.h / 2;
            view.s = s;
            view.x = view.w * s <= VW ? (VW - view.w * s) / 2 : clamp(VW / 2 - cx * s, VW - view.w * s, 0);
            view.y = view.h * s <= VH ? (VH - view.h * s) / 2 : clamp(VH / 2 - cy * s, VH - view.h * s, 0);
            paint();
        }

        function paint() {
            var dpr = window.devicePixelRatio || 1;
            // Snapped to device pixels, so 100 % is one picture pixel on one screen pixel.
            var x = Math.round(view.x * dpr) / dpr, y = Math.round(view.y * dpr) / dpr;
            ['original', 'ours'].forEach(function (k) {
                var l = layers[k];
                l.style.width = view.w + 'px';
                l.style.height = view.h + 'px';
                l.style.transform = 'translate(' + x + 'px, ' + y + 'px) scale(' + view.s + ')';
                l.style.imageRendering = view.scale === 'fit' ? 'auto' : 'pixelated';
            });
            var x0 = Math.max(0, x), x1 = Math.min(viewer.clientWidth, x + view.w * view.s);
            var at = x0 + view.split * Math.max(0, x1 - x0);
            layers.ours.style.clipPath = 'inset(0 0 0 ' + Math.max(0, (at - x) / view.s) + 'px)';
            divider.style.left = at + 'px';
            knob.setAttribute('aria-valuenow', String(Math.round(view.split * 100)));
        }

        function splitAt(clientX) {
            var r = viewer.getBoundingClientRect();
            var x0 = Math.max(0, view.x), x1 = Math.min(viewer.clientWidth, view.x + view.w * view.s);
            view.split = x1 > x0 ? clamp((clientX - r.left - x0) / (x1 - x0), 0, 1) : 0.5;
            paint();
        }

        var pan = null;
        viewer.addEventListener('pointerdown', function (e) {
            if (!view.ready || pan || (e.pointerType === 'mouse' && e.button !== 0)) return;
            var onDivider = divider.contains(e.target);
            pan = { id: e.pointerId, x: e.clientX, y: e.clientY, sx: view.x, sy: view.y, divider: onDivider };
            viewer.setPointerCapture(e.pointerId);
            if (onDivider) splitAt(e.clientX);
            e.preventDefault();
        });
        viewer.addEventListener('pointermove', function (e) {
            if (!pan || e.pointerId !== pan.id) return;
            if (pan.divider) { splitAt(e.clientX); return; }
            var VW = viewer.clientWidth, VH = viewer.clientHeight;
            if (view.w * view.s > VW) view.x = clamp(pan.sx + e.clientX - pan.x, VW - view.w * view.s, 0);
            if (view.h * view.s > VH) view.y = clamp(pan.sy + e.clientY - pan.y, VH - view.h * view.s, 0);
            paint();
        });
        ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (name) {
            viewer.addEventListener(name, function (e) { if (pan && e.pointerId === pan.id) pan = null; });
        });
        knob.addEventListener('keydown', function (e) {
            var by = e.shiftKey || e.key === 'PageUp' || e.key === 'PageDown' ? 0.1 : 0.01;
            var to = { ArrowLeft: view.split - by, ArrowRight: view.split + by, PageDown: view.split - by, PageUp: view.split + by, Home: 0, End: 1 }[e.key];
            if (to === undefined) return;
            view.split = clamp(to, 0, 1);
            paint();
            e.preventDefault();
        });
        root.querySelectorAll('[data-adjust-scale]').forEach(function (tab) {
            tab.addEventListener('click', function () {
                view.scale = tab.getAttribute('data-adjust-scale');
                root.querySelectorAll('[data-adjust-scale]').forEach(function (t) {
                    t.classList.toggle('is-active', t === tab);
                    t.setAttribute('aria-pressed', t === tab ? 'true' : 'false');
                });
                layoutViewer(true);
            });
        });
        if (window.ResizeObserver) new ResizeObserver(function () { layoutViewer(true); }).observe(viewer);

        /* ── the selects and the preview ───────────────────────────── */

        var format  = form.querySelector('[data-adjust-format]');
        var quality = form.querySelector('[data-adjust-quality]');
        var sharpen = form.querySelector('[data-adjust-sharpen]');
        var qField  = form.querySelector('[data-adjust-quality-field]');
        var qLabel  = form.querySelector('[data-adjust-quality-label]');
        var qDef    = form.querySelector('[data-adjust-quality-default]');
        var type    = form.querySelector('[data-adjust-type]'); // only with several image types
        var typeNow = type ? type.value : '';

        function resolved() { return format.value || cfg.defaults.format; }

        function syncQuality() {
            var f = resolved();
            qField.hidden = f === 'png';
            qLabel.textContent = (cfg.labels.format[f] || f) + '-Stufe';
            qDef.textContent = 'Vorgabe (' + (cfg.defaults.quality[f] || '') + ')';
        }

        var timer = null, inflight = false, again = false, ticket = 0;

        function values() {
            return {
                id: cfg.id, entity_csrf: csrf, image_type: type ? type.value : '',
                crop_x: numbers.x.value, crop_y: numbers.y.value, crop_w: numbers.w.value, crop_h: numbers.h.value,
                format: format.value, quality: qField.hidden ? '' : quality.value, sharpen: sharpen.value
            };
        }

        function show(data) {
            var pending = 2, mine = ++ticket;
            function loaded() {
                if (--pending > 0 || mine !== ticket) return;
                view.w = data.ours.w;
                view.h = data.ours.h;
                var first = !view.ready;
                view.ready = true;
                wait.hidden = true;
                layoutViewer(!first);
            }
            tags.original.textContent = (data.original.cropped ? 'Original (zugeschnitten)' : 'Original') + ' · ' + weight(data.original.bytes);
            tags.ours.textContent = 'Unsere Fassung · ' + weight(data.ours.bytes);
            ['original', 'ours'].forEach(function (k) {
                layers[k].onload = loaded;
                layers[k].onerror = function () { wait.hidden = false; wait.textContent = 'Die Vorschau liess sich nicht laden.'; };
                layers[k].src = data[k].url;
            });
        }

        function ask() {
            if (inflight) { again = true; return; }
            inflight = true;
            wait.hidden = false;
            wait.textContent = 'Vorschau wird gerechnet …';
            _Z77.core.fetch.post(cfg.urls.preview, values()).then(function (env) {
                inflight = false;
                if (!root.isConnected) return;
                if (again) { again = false; ask(); return; }
                if (env && env.status === 'success' && env.data) { show(env.data); return; }
                var why = env && env.data && env.data.message ? env.data.message : 'Die Vorschau liess sich nicht rechnen.';
                wait.hidden = false;
                wait.textContent = why;
                if (env && (env.status === 'throttled' || env.status === 'busy')) {
                    timer = setTimeout(ask, env.status === 'throttled' ? 5000 : 2000);
                }
            });
        }

        function later() {
            clearTimeout(timer);
            timer = setTimeout(ask, PAUSE);
        }

        format.addEventListener('change', function () {
            quality.value = ''; // another format starts on its own «Vorgabe» (the lab's rule)
            syncQuality();
            later();
        });
        quality.addEventListener('change', later);
        sharpen.addEventListener('change', later);
        if (type) {
            type.addEventListener('change', function () {
                clearTimeout(timer);
                load(cfg.urls.type + encodeURIComponent(type.value), function () { return inFront(root) ? 'show' : 'gone'; }).then(function () {
                    if (root.isConnected) type.value = typeNow; // refused: this dialog still shows the old type
                });
            });
        }

        /* ── the two steps ───────────────────────────────────────────────── */

        var title = root.querySelector('[data-adjust-title]');

        function setStep(step) {
            root.setAttribute('data-step', step);
            root.querySelectorAll('[data-adjust-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-adjust-panel') !== step; });
            root.querySelectorAll('[data-adjust-only]').forEach(function (b) { b.hidden = b.getAttribute('data-adjust-only') !== step; });
            title.textContent = cfg.labels[step];
            if (step === 'crop') { layoutStage(); box.focus({ preventScroll: true }); }
            else { clearTimeout(timer); ask(); }
        }

        root.querySelector('[data-adjust-crop]').addEventListener('click', function () { setStep('preview'); });
        root.querySelector('[data-adjust-back]').addEventListener('click', function () { setStep('crop'); });
        var next = root.querySelector('[data-adjust-next]');
        if (next && cfg.urls.next) {
            next.hidden = false;
            next.addEventListener('click', function () {
                if (!_Z77.core.dirty.confirmDiscard(root)) return;
                discard(current);
                current = null;
                _Z77.dms.follow(root, cfg.urls.next);
            });
        }

        // Enhanced: the frame and the viewer instead of the four numbers.
        root.querySelectorAll('[data-adjust-enhanced]').forEach(function (el) { el.hidden = false; });
        root.querySelector('[data-adjust-numbers]').hidden = true;
        setFrame(frame, true);
        if (_Z77.core.dirty && _Z77.core.dirty.settle) _Z77.core.dirty.settle(form);
        syncQuality();
        setStep(cfg.step);
        if (type && cfg.typeChosen) type.focus({ preventScroll: true }); // the person was on the select
    }

    window._Z77 = window._Z77 || {};
    _Z77.scriptInit = _Z77.scriptInit || {};
    _Z77.scriptInit['dms-image-adjust'] = init;

    /* The dialogs of the DMS that arrive by themselves — after an upload, after «Übernehmen» — and where they
     * may open (POPUP-STACK-001). By the time one arrives the person may have closed the dialog, the picker
     * that wanted it, or opened something else, so it is judged on ARRIVAL and never written into a popup
     * that holds another form. Shared with `video-assign.js`.
     *
     *  - `load(url, may)` fetches a dialog; `may()` answers 'show' or why not; resolves to 'shown', that
     *    reason, or 'refused' when the server answered no dialog.
     *  - `collect(url, param, id, region, known)`: the upload runs its commands once at the end, one after the
     *    other: the first command of an address starts a run, the rest join it, and ONE window is asked for
     *    after the last one with all ids (`param=`). One dialog at a time: the next waits until the dialog in
     *    front is closed (not the first popup of the page, which may be a form below that stays open).
     *  - `region`: the name of the picker's grid. The picker is judged, not the grid: its tab «Aus dem Drive»
     *    has none (DMS-DRIVE-TAKE-001). Neither there = the picker is closed: the run is dropped. None = the Drive. */
    _Z77.dms = _Z77.dms || {};

    /* `open` is undefined on the bare page, whose popup is the page itself. */
    function inFront(el) {
        var front = _Z77.core.popup.root();
        return !!el && !!front && front.open !== false && front.contains(el);
    }

    function load(url, may) {
        return fetch(url, { mode: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) {
            if (!r.ok || (r.headers.get('content-type') || '').indexOf('text/html') === -1) {
                return _Z77.core.fetch.unusable(r, url).then(function () { return 'refused'; });
            }
            return r.text().then(function (html) {
                var verdict = may();
                if (verdict !== 'show') return verdict;
                var parts = _Z77.core.fetch.extractEnvelope(html);
                _Z77.core.popup.show(parts.html, url);
                if (parts.envelope) _Z77.core.fetch.handleEnvelope(parts.envelope, url);
                return 'shown';
            });
        }).catch(function () {
            _Z77.core.message.show('error', _Z77.core.i18n.t('js.connectionError', 'Verbindungsfehler'));
            return 'refused';
        });
    }

    if (!_Z77.dms.collect) (function () {
        var runs = [], open = false;

        /* 'gone': the picker is closed; 'wait': the popup in front is in use by something else. */
        function room(region) {
            var name = region ? '="' + CSS.escape(region) + '"]' : '';
            if (region && !document.querySelector('[data-dms-pick' + name + ', [data-fetch-region' + name)) return 'gone';
            var front = _Z77.core.popup.root();
            if (!front || !front.open || front.querySelector('[data-z77-windows] > [data-z77-window]')) return 'show';
            // The Drive's own upload window, whose films wait for this one: it is replaced.
            return front.querySelector('[data-z77-popup-body] [data-upload-extra="dms-poster"]') ? 'show' : 'wait';
        }

        /* One dialog is open: go on when it is closed. */
        function hold() {
            var front = _Z77.core.popup.root();
            open = !!front && !!front.open;
            if (open) front.addEventListener('close', function () { open = false; next(); }, { once: true });
            return open;
        }

        function drop(run) {
            // A film is stored by its window only; the upload's own message says «hochgeladen».
            if (run.param === 'uploads') _Z77.core.flash.show('error', 'Video nicht gespeichert.');
        }

        function next() {
            if (open || !runs.length) return;
            var run = runs.shift(), verdict = room(run.region);
            if (verdict === 'wait' && hold()) { runs.unshift(run); return; }
            if (verdict === 'gone') { drop(run); next(); return; }
            open = true;
            var url = run.param ? run.url + (run.url.indexOf('?') === -1 ? '?' : '&') + run.param + '=' + run.ids.join(',') + (run.known.length ? '&known=' + run.known.join(',') : '') : run.url;
            load(url, function () { return room(run.region); }).then(function (result) {
                open = false;
                if (result === 'wait') runs.unshift(run);
                if (result === 'gone') drop(run);
                if (result !== 'shown' || !hold()) next();
            });
        }

        function add(run) {
            runs.push(run);
            setTimeout(next, 0);
        }

        _Z77.dms.load    = load;
        _Z77.dms.inFront = inFront;
        _Z77.dms.collect = function (url, param, id, region, known) {
            var run = runs.filter(function (r) { return r.url === url && r.param === param; })[0];
            if (!run) add(run = { url: url, param: param, ids: [], known: [], region: region || regionOf(url) });
            if (run.ids.indexOf(id) === -1) run.ids.push(id);
            if (known && run.known.indexOf(id) === -1) run.known.push(id);
        };
        /* The next dialog of a queue: in place of `root` while that one is in front, else in its turn.
         * Resolves to false when `root` is still in front because there is no next one. */
        _Z77.dms.follow = function (root, url) {
            function later() { add({ url: url, param: '', ids: [], region: regionOf(url) }); }
            if (!inFront(root)) { later(); return Promise.resolve(true); }
            return load(url, function () { return inFront(root) ? 'show' : 'gone'; }).then(function (result) {
                if (result === 'gone') later();
                return result !== 'refused' || !inFront(root);
            });
        };
    }());

    function regionOf(url) {
        try { return new URL(url, window.location.href).searchParams.get('region') || ''; } catch (e) { return ''; }
    }

    if (_Z77.core && _Z77.core.fetch && _Z77.core.fetch.registerCommand) {
        _Z77.core.fetch.registerCommand('dms-adjust', function (cmd) {
            var id = parseInt(cmd && cmd.id, 10);
            if (id > 0 && typeof cmd.url === 'string') _Z77.dms.collect(cmd.url, 'ids', id, '', cmd.known === true);
        });

        /* The dialog of ONE picture, when it is in front. */
        function dialogOf(id) {
            var front = _Z77.core.popup.root();
            var field = front ? front.querySelector('[data-z77-popup-body] [data-dms-adjust] input[name="id"]') : null;
            var root  = field && field.value === String(id) ? field.closest('[data-dms-adjust]') : null;
            return inFront(root) ? root : null;
        }

        /* «Übernehmen» over a picker is through: the dialog of THAT picture closes. When the person has closed
         * it meanwhile, the popup in front is the form below or the dialog of another picture: it stays. */
        _Z77.core.fetch.registerCommand('dms-adjust-close', function (cmd) {
            if (cmd && dialogOf(cmd.id)) _Z77.core.popup.close(true);
        });

        /* «Übernehmen» in a queue is through: the next picture. Gone meanwhile = the run ends here. */
        _Z77.core.fetch.registerCommand('dms-adjust-next', function (cmd) {
            if (!cmd || typeof cmd.url !== 'string') return;
            _Z77.dms.follow(dialogOf(cmd.id), cmd.url).then(function (done) {
                if (!done) _Z77.core.popup.close(true);
            });
        });
    }
}());
