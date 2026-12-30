/**
 * documents/video-assign.js — «Video zuordnen» in the Drive and over the media picker (DMS-VIDEO-TYPE-001, board «Videotyp
 * Drive» V1, V2, owner 2026-12-29). Loaded with the upload window (it collects the `dms-video`
 * commands of a run into ONE window) and with the window itself (`load-script`, init `dms-video-assign`).
 *
 * The window: a select per size. Every change (a size, the type, a file dropped into the window) asks the
 * server again and replaces the parts that follow it — which file fits where and
 * the reasons are the server's answers, never a rule of this script (Rule 7).
 *
 * The posters: the browser plays each file (a fresh one from the person's own computer, a stored one
 * from the gated preview) at one moment for the whole video: 5 s into a film over 15 s, else 1 s, or
 * where «Poster ändern» puts the slider. A stage has the shape of its file, a size without one has none. A fresh file's frame goes up at once, one request each, and
 * waits beside the file; a stored file's frame is taken before «Übernehmen» and sent after it. A film the
 * browser cannot play is saved without a poster.
 *
 * Closing without «Übernehmen» takes the uploads off the server. No markup built from data, texts with
 * textContent, addresses only from the server, no storage.
 */
(function () {
    'use strict';

    var STORED = 'stored:', SEEK_LIMIT = 10000, FRAME_PAUSE = 400, FRAME_QUALITY = 0.92;

    /* The window the popup shows now: {root, url, add(id), leave()}. */
    var current = null;
    /* Refused rows of the upload window, which the window replaces: they move into its list. */
    var carried = [];

    function clock(seconds, tenths) {
        var whole = Math.floor(seconds + 1e-6), rest = whole % 60;
        return Math.floor(whole / 60) + ':' + (rest < 10 ? '0' : '') + rest + (tenths ? '.' + Math.floor((seconds + 1e-6 - whole) * 10) : '');
    }

    function preset(duration) { return Math.min(duration > 15 ? 5 : 1, duration || 1); }

    /* Puts a film on a moment; resolves true once that picture stands there. */
    function seek(video, at) {
        return new Promise(function (resolve) {
            var timer = setTimeout(function () { end(false); }, SEEK_LIMIT), tries = 0, ended = false;
            function end(ok) {
                if (ended) return;
                ended = true;
                clearTimeout(timer);
                video.removeEventListener('error', fail);
                video.removeEventListener('loadedmetadata', go);
                video.removeEventListener('seeked', ready);
                resolve(ok);
            }
            function fail() { end(false); }
            function ready() {
                // Poll until a picture can be drawn.
                if (video.readyState >= 2 && !video.seeking) { end(true); return; }
                if (ended || ++tries > 50) { end(false); return; }
                setTimeout(ready, 100);
            }
            function go() {
                var to = Math.max(0, Math.min(at(video.duration), (video.duration || 0) - 0.05));
                if (Math.abs(video.currentTime - to) < 0.01) { ready(); return; }
                video.addEventListener('seeked', ready);
                video.currentTime = to;
            }
            if (video.error) { fail(); return; }
            video.addEventListener('error', fail);
            if (video.readyState >= 1) go();
            else video.addEventListener('loadedmetadata', go);
        });
    }

    /* The picture a film shows as a JPEG: as wide as the film, at most twice the size, below `max` bytes. */
    function grab(video, width, max) {
        function draw(scale, tries) {
            return new Promise(function (resolve) {
                var canvas = document.createElement('canvas');
                canvas.width  = Math.max(1, Math.round(video.videoWidth * scale));
                canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
                try {
                    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                    canvas.toBlob(resolve, 'image/jpeg', FRAME_QUALITY);
                } catch (e) { resolve(null); }
            }).then(function (blob) {
                // The request holds a few fields besides the picture.
                return blob && max > 0 && blob.size > max * 0.9 && tries < 5 ? draw(scale * 0.7, tries + 1) : blob;
            });
        }
        if (!video.videoWidth || !video.videoHeight) return Promise.resolve(null);
        return draw(Math.min(1, width * 2 / video.videoWidth), 0);
    }

    function init(scope) {
        var root = scope && scope.querySelector ? scope.querySelector('[data-dms-video]') : null;
        if (!root || root._dmsVideo) return;
        root._dmsVideo = true;

        var island = root.querySelector('script[data-video-data]');
        var cfg;
        try { cfg = JSON.parse(island ? island.textContent : ''); } catch (e) { return; }
        var core    = _Z77.core;
        var form    = root.querySelector('form.dms-video__form');
        var csrf    = form.querySelector('input[name="entity_csrf"]').value;
        var seenAt  = form.querySelector('input[name="seen_at"]').value;
        var secondField = form.querySelector('[data-video-second]');
        var submit  = root.querySelector('[data-video-apply]');
        var toPoster = root.querySelector('[data-video-poster]');
        var zone    = root.querySelector('[data-video-zone]');
        var list    = zone.querySelector('[data-upload-list]');

        var ids     = [];                                  // the uploads of this window
        var second  = typeof cfg.posterAt === 'number' ? cfg.posterAt : null;
        var moved   = false;                               // the person moved the slider
        var chosenType = false;                            // … or chose the type
        var urls    = {};                                  // upload id → address of its File in this page
        var sent    = {};                                  // upload id → the moment of its frame on the server
        var work    = Promise.resolve();                   // frames go up one after the other
        var asks    = Promise.resolve();                   // re-renders too
        var timer   = null;
        var gone    = false;
        var saving  = false;

        function all(selector) { return Array.prototype.slice.call(root.querySelectorAll(selector)); }
        function stages(large) { return all('.dms-video__stage').filter(function (s) { return s.classList.contains('dms-video__stage--large') === !!large; }); }
        function isStored(key) { return key.indexOf(STORED) === 0; }

        /* ── the films ───────────────────────────────────────────────────── */

        function source(stage) {
            var key = stage.getAttribute('data-key');
            if (stage.hasAttribute('data-url')) return stage.getAttribute('data-url');
            if (!urls[key]) {
                var file = window.Z77ChunkUpload ? Z77ChunkUpload.file(key) : null;
                if (file) urls[key] = URL.createObjectURL(file);
            }
            return urls[key] || '';
        }

        function moment(duration) {
            if (second === null) second = preset(duration);
            return second;
        }

        /* The film of a stage, made on demand; null = it has none. */
        function film(stage) {
            if (stage._film) return stage._film;
            var src = source(stage);
            if (!src) return null;
            var video = document.createElement('video');
            video.muted = true;
            video.playsInline = true;
            video.preload = 'auto';
            video.src = src;
            stage.textContent = '';
            stage.appendChild(video);
            stage._film = video;
            return video;
        }

        /* A stored file whose poster still is the chosen moment shows that picture, no film is loaded. */
        function show(stage) {
            var poster = stage.getAttribute('data-poster');
            if (poster && !moved && !stage._film) {
                var img = document.createElement('img');
                img.alt = '';
                img.src = poster;
                stage.textContent = '';
                stage.appendChild(img);
                return Promise.resolve(true);
            }
            var video = film(stage);
            if (!video) return Promise.resolve(false);
            return seek(video, moment).then(function (ok) {
                if (!ok && !gone && stage.isConnected) {
                    release(stage);
                    stage.textContent = 'Dieser Browser kann den Film nicht zeigen.';
                    stage.classList.add('dms-video__stage--none');
                }
                return ok;
            });
        }

        function release(stage) {
            var video = stage._film;
            if (!video) return;
            stage._film = null;
            try { video.pause(); video.removeAttribute('src'); video.load(); } catch (e) { /* the decoder is free either way */ }
        }

        /* ── the frames ──────────────────────────────────────────────────── */

        /* {blob, at} of the moment the film really stood on (the slider may move meanwhile), or null. */
        function frameOf(stage) {
            if (stage.classList.contains('dms-video__stage--none')) return Promise.resolve(null);
            var video = film(stage);
            if (!video) return Promise.resolve(null);
            var at = null;
            return seek(video, function (duration) { at = moment(duration); return at; }).then(function (ok) {
                return ok ? grab(video, parseInt(stage.getAttribute('data-w'), 10), cfg.frameMax) : null;
            }).then(function (blob) { return blob ? { blob: blob, at: at } : null; });
        }

        function data(values) {
            var out = new FormData();
            Object.keys(values).forEach(function (key) {
                if (values[key] === null || values[key] === undefined) return;
                if (values[key] instanceof Blob) out.append(key, values[key], 'poster.jpg');
                else out.append(key, String(values[key]));
            });
            return out;
        }

        /* Every assigned upload has its frame of the chosen moment on the server, as far as the browser can. */
        function sendFrames() {
            work = work.then(function step() {
                if (gone) return;
                var open = stages(false).filter(function (s) {
                    var key = s.getAttribute('data-key');
                    return !isStored(key) && (!(key in sent) || sent[key] !== second);
                })[0];
                if (!open) return;
                var key = open.getAttribute('data-key');
                return frameOf(open).then(function (frame) {
                    if (!frame || gone) { sent[key] = second; return; }
                    return core.fetch.postForm(cfg.urls.frame, data({ upload_id: key, frame: frame.blob })).then(function () { sent[key] = frame.at; });
                }).then(step);
            });
            return work;
        }

        function framesSoon() {
            clearTimeout(timer);
            timer = setTimeout(sendFrames, FRAME_PAUSE);
        }

        /* The stored files that need another poster: the moment changed, or they have none. */
        function storedFrames() {
            var frames = [];
            return stages(false).filter(function (s) {
                return isStored(s.getAttribute('data-key')) && (moved || !s.hasAttribute('data-poster'));
            }).reduce(function (before, stage) {
                return before.then(function () { return frameOf(stage); }).then(function (frame) {
                    if (frame) frames.push({ size: stage.getAttribute('data-video-stage'), blob: frame.blob });
                });
            }, Promise.resolve()).then(function () { return frames; });
        }

        /* ── the parts the server renders ────────────────────────────────── */

        function typeField() { return form.querySelector('[name="type"]'); }

        function title(what) {
            var head = root.querySelector('#dms-video-head');
            root.querySelector('[data-video-title]').textContent = (head ? head.getAttribute('data-type-label') : '') + ': ' + what;
        }

        /* After the first render and after every new one. */
        function mount() {
            var any = false;
            all('select[data-video-size]').forEach(function (select) {
                any = any || select.value !== '';
                select.addEventListener('change', function () { ask([], select.getAttribute('data-video-size')); });
            });
            var type = typeField();
            if (type && type.tagName === 'SELECT') {
                type.addEventListener('change', function () { chosenType = true; ask([], ''); });
            }
            submit.disabled = !any;
            toPoster.disabled = !any;
            all('[data-video-tab]').forEach(function (tab) {
                tab.addEventListener('click', function () { openTab(tab.getAttribute('data-video-tab')); });
            });
            time().addEventListener('input', slide);
            root.querySelector('[data-video-play]').addEventListener('click', play);
            setStep('assign');
            stages(false).reduce(function (before, stage) {
                return before.then(function () { return gone || !stage.isConnected ? null : show(stage); });
            }, Promise.resolve()).then(framesSoon);
        }

        /* The choice as the window stands; the size changed last first, so its file is freed elsewhere. */
        function choice(first) {
            return all('select[data-video-size]').filter(function (s) { return s.value !== ''; }).sort(function (a, b) {
                return (b.getAttribute('data-video-size') === first ? 1 : 0) - (a.getAttribute('data-video-size') === first ? 1 : 0);
            }).map(function (s) { return s.getAttribute('data-video-size') + ':' + s.value; }).join(',');
        }

        function ask(fresh, first) {
            asks = asks.then(function () {
                if (gone) return;
                var shown = root.querySelector('#dms-video-sizes').getAttribute('data-type');
                var name  = form.querySelector('input[name="name"]');
                var query = { part: 1, uploads: ids.join(','), fresh: fresh.join(','), assign: choice(first), shown: shown };
                if (chosenType && typeField()) query.type = typeField().value;
                if (name && name.value !== name.defaultValue) query.name = name.value;
                var url = Object.keys(query).reduce(function (u, key) { return u + '&' + key + '=' + encodeURIComponent(query[key]); }, cfg.urls.window);
                var done = core.pending.start(null, form);
                var old = all('.dms-video__stage');
                return core.fetch.get(url).then(function (env) {
                    done();
                    if (gone || !env || env.status !== 'success') return;
                    old.forEach(release);
                    mount();
                });
            });
            return asks;
        }

        /* ── «Poster ändern» ─────────────────────────────────────────────── */

        var step = 'assign', tabName = '';

        function time() { return root.querySelector('[data-video-time]'); }
        function pane() {
            var box = all('[data-video-pane]').filter(function (p) { return p.getAttribute('data-video-pane') === tabName; })[0];
            return box ? box.querySelector('.dms-video__stage') : null;
        }

        function setStep(name) {
            step = name;
            root.setAttribute('data-step', name);
            all('[data-video-only]').forEach(function (el) { el.hidden = el.getAttribute('data-video-only') !== name; });
            title(name === 'poster' ? 'Poster ändern' : cfg.verb);
        }

        function write() {
            var at = second === null ? 0 : second;
            time().value = String(at);
            time().setAttribute('aria-valuetext', clock(at, true));
            root.querySelector('[data-video-now]').textContent = clock(at, true);
        }

        function length() {
            return stages(true).reduce(function (most, stage) {
                var video = stage._film;
                return Math.max(most, parseFloat(stage.getAttribute('data-duration')) || 0, video && video.duration ? video.duration : 0);
            }, 0);
        }

        function measure() {
            var most = length();
            time().max = String(Math.floor(most * 10) / 10);
            time().disabled = most <= 0;
            root.querySelector('[data-video-end]').textContent = clock(most, false);
            var name = form.querySelector('input[name="name"]');
            var line = name ? name.value : cfg.name;
            root.querySelector('[data-video-caption]').textContent = line + (most > 0 ? ', ' + Math.round(most) + ' Sekunden' : '');
            write();
        }

        function openTab(name) {
            stop();
            tabName = name;
            all('[data-video-tab]').forEach(function (tab) {
                var on = tab.getAttribute('data-video-tab') === name;
                tab.classList.toggle('is-active', on);
                tab.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            all('[data-video-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-video-pane') !== name; });
            var stage = pane();
            measure();
            if (!stage) return;
            film(stage); // here always the film: the slider moves it
            show(stage).then(function () { if (!gone && step === 'poster') measure(); });
        }

        function setSecond(value) {
            second = Math.max(0, Math.round(value * 10) / 10);
            moved = true;
            secondField.value = String(second);
            secondField.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function slide() {
            stop();
            setSecond(Number(time().value));
            write();
            var stage = pane();
            if (stage && stage._film) seek(stage._film, moment);
        }

        function stop() {
            var stage = pane(), button = root.querySelector('[data-video-play]');
            if (stage && stage._film && !stage._film.paused) stage._film.pause();
            if (button) button.textContent = 'Abspielen';
        }

        /* While it plays the slider follows; where it stops is the poster. */
        function play() {
            var stage = pane(), video = stage ? stage._film : null;
            if (!video) return;
            if (!video.paused) { stop(); return; }
            root.querySelector('[data-video-play]').textContent = 'Anhalten';
            video.ontimeupdate = function () {
                if (video.paused || gone) return;
                setSecond(video.currentTime);
                write();
            };
            video.onpause = function () {
                if (gone || step !== 'poster' || stage !== pane()) return;
                root.querySelector('[data-video-play]').textContent = 'Abspielen';
            };
            var started = video.play();
            if (started && started.catch) started.catch(stop);
        }

        function closePoster() {
            stop();
            stages(true).forEach(release);
            setStep('assign');
            stages(false).forEach(function (stage) { show(stage); });
            framesSoon();
        }

        toPoster.addEventListener('click', function () {
            setStep('poster');
            openTab(all('[data-video-tab]')[0].getAttribute('data-video-tab'));
        });
        root.querySelector('[data-video-back]').addEventListener('click', closePoster);

        /* ── «Übernehmen» ────────────────────────────────────────────────── */

        function values(overwrite, frames) {
            var assign = {}, name = form.querySelector('input[name="name"]');
            all('select[data-video-size]').forEach(function (s) { assign[s.getAttribute('data-video-size')] = s.value; });
            return {
                doc: cfg.doc, folder: cfg.folder, region: cfg.region, entity_csrf: csrf, seen_at: seenAt,
                type: typeField().value, name: name ? name.value : '', assign: assign, second: second,
                overwrite: overwrite, frames: frames
            };
        }

        /* Closes this window's own dialog, if it still is the one in front: the answer may have closed it
         * already, and then the popup in front is the form below the picker. */
        function shut() {
            if (!root.isConnected || (dialog && (!dialog.open || core.popup.root() !== dialog))) return;
            core.popup.close(true);
        }

        /* The posters of stored files, each with the stamp of the answer before; the last one closes the window. */
        function sendStored(stamp, frames) {
            return frames.reduce(function (before, frame, i) {
                return before.then(function () {
                    return core.fetch.postForm(cfg.urls.frame, data({
                        doc: cfg.doc, entity_csrf: csrf, region: cfg.region, size: frame.size, second: second, seen_at: stamp,
                        last: i === frames.length - 1 ? 1 : null, frame: frame.blob
                    })).then(function (env) {
                        if (env && env.status === 'success' && env.data && env.data.seenAt) stamp = env.data.seenAt;
                        // The video is saved: the window goes, whatever became of its last poster.
                        if (i === frames.length - 1 && !gone) shut();
                    });
                });
            }, Promise.resolve());
        }

        function apply(overwrite) {
            if (saving) return;
            var up = zone.querySelector('form');
            if (up && up.classList.contains('is-busy')) {
                core.flash.show('error', 'Bitte warten, bis alle Dateien hochgeladen sind.');
                return;
            }
            stop();
            clearTimeout(timer);
            saving = true;
            root.setAttribute('data-dms-saving', ''); // `media-pick.js`: the answer is this window's
            var run = core.busy.guard(form, submit, function () {
                var frames = [];
                return asks.then(sendFrames).then(storedFrames).then(function (taken) {
                    frames = taken;
                    return gone ? null : core.fetch.post(cfg.urls.apply, values(overwrite, frames.length));
                }).then(function (env) {
                    if (!env) return;
                    // Closed meanwhile: its uploads are taken back, and nothing opens over what is there now.
                    if (gone && (env.status === 'conflict' || env.status === 'stale')) { core.flash.show('error', 'Video nicht gespeichert.'); return; }
                    if (env.status === 'conflict') { askOverwrite(env.data && env.data.message ? env.data.message : ''); return; }
                    if (env.status === 'stale') { reload(); return; }
                    if (env.status !== 'success') return;
                    if (frames.length) return sendStored(env.data.seenAt, frames);
                    shut(); // in the Drive the answer has closed it already
                });
            });
            function rest() { saving = false; root.removeAttribute('data-dms-saving'); }
            if (run) run.finally(rest);
            else rest();
        }

        /* The video or the folder's types changed meanwhile: the window as it is now, with the same uploads. */
        function reload() {
            core.message.show('error', 'Inzwischen geändert, neu geladen. Bitte prüfen.');
            leave(true);
            _Z77.dms.load(cfg.urls.window + '&uploads=' + ids.join(','), function () { return _Z77.dms.inFront(root) ? 'show' : 'gone'; }).then(function (result) {
                if (result === 'shown') return;
                discard();
                shut();
            });
        }

        function discard() {
            if (!ids.length) return;
            core.fetch.post(cfg.urls.discard, { ids: ids }); // used ids are gone already, the server passes them over
            if (window.Z77ChunkUpload) ids.forEach(function (id) { Z77ChunkUpload.forget(id); });
        }

        /* «Video ersetzen»: over the window, so nothing in it is lost. */
        function askOverwrite(text) {
            var box = root.querySelector('template[data-video-taken]').content.firstElementChild.cloneNode(true);
            box.querySelector('[data-video-taken-text]').textContent = text;
            var win = core.windows.openNode(box, { title: 'Video ersetzen', width: '32rem' });
            box.querySelector('[data-video-overwrite]').addEventListener('click', function () {
                core.windows.close(win, true);
                apply(true);
            });
            box.querySelector('[data-video-keep]').addEventListener('click', function () { core.windows.close(win, true); });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            apply(false);
        });

        /* ── opening, further files, closing ─────────────────────────────── */

        var waiting = null; // files of the run that just ended

        function add(id) {
            if (ids.indexOf(id) !== -1) return;
            ids.push(id);
            if (waiting) { waiting.push(id); return; }
            waiting = [id];
            setTimeout(function () { // all files of the run in one request
                var fresh = waiting;
                waiting = null;
                if (step === 'poster') closePoster();
                ask(fresh, '');
                // The new files stand in the selects or among the refused ones now.
                Array.prototype.slice.call(list.querySelectorAll('.z77-upload-row--done')).forEach(function (row) { row.remove(); });
            }, 0);
        }

        /* `keep`: the window is only drawn anew, its uploads stay on the server. */
        function leave(keep) {
            if (gone) return;
            gone = true;
            clearTimeout(timer);
            all('.dms-video__stage').forEach(release);
            Object.keys(urls).forEach(function (key) { URL.revokeObjectURL(urls[key]); });
            if (current && current.root === root) current = null;
            if (keep) return;
            // Files under way stop, and what they already left goes with the rest.
            var up = zone.querySelector('form') ? zone.querySelector('form')._z77Upload : null;
            if (up) {
                up.commands.forEach(function (cmd) { if (cmd.action === 'dms-video' && ids.indexOf(cmd.id) === -1) ids.push(cmd.id); });
                up.commands = [];
                up.announced = true; // no flash about files nobody waits for
                up.items.forEach(function (item) { up.cancel(item); });
            }
            discard();
        }

        ids = (root.getAttribute('data-uploads') || '').split(',').filter(Boolean);
        current = { root: root, url: cfg.urls.window, add: add, leave: leave };
        var dialog = root.closest('dialog');
        if (dialog && !dialog._dmsVideoClose) {
            dialog._dmsVideoClose = true;
            dialog.addEventListener('close', function () { if (current) current.leave(false); });
        }
        if (carried.length) {
            carried.forEach(function (row) { list.appendChild(row); });
            list.hidden = false;
            carried = [];
        }
        mount();
    }

    window._Z77 = window._Z77 || {};
    _Z77.scriptInit = _Z77.scriptInit || {};
    _Z77.scriptInit['dms-video-assign'] = init;

    if (_Z77.core && _Z77.core.fetch && _Z77.core.fetch.registerCommand) {
        _Z77.core.fetch.registerCommand('dms-video', function (cmd) {
            if (!cmd || !/^[0-9a-f]{32}$/.test(cmd.id) || typeof cmd.url !== 'string') return;
            if (current && current.root.isConnected && current.url === cmd.url) { current.add(cmd.id); return; }
            // Only the open upload window, which the answer replaces: a closed popup keeps its last body, and
            // below a window (the picker) the popup is a form that stays, with its rows.
            var front = _Z77.core.popup.root();
            if (front && front.open && !front.querySelector('[data-z77-windows] > [data-z77-window]')) {
                Array.prototype.forEach.call(front.querySelectorAll('[data-z77-popup-body] .z77-upload-row--error'), function (row) {
                    if (carried.indexOf(row) === -1) carried.push(row);
                });
            }
            if (_Z77.dms && _Z77.dms.collect) _Z77.dms.collect(cmd.url, 'uploads', cmd.id, typeof cmd.region === 'string' ? cmd.region : '');
        });
    }
}());
