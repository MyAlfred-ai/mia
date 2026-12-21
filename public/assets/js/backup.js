/*
 * Page Sauvegarde (Administration → Maintenance → Données).
 *
 * - Dates des archives dans le fuseau du navigateur (le serveur rend l'heure UTC).
 * - Confirmation « REMPLACER » avant toute restauration.
 * - Archive envoyée PAR MORCEAUX (POST /admin/backup/upload) : une sauvegarde
 *   plus lourde que la limite d'envoi de PHP se restaure quand même. Une fois
 *   l'archive entière sur le serveur, la restauration part par un formulaire
 *   ordinaire (`archive` = son nom). Sans script, le formulaire part tel quel.
 *
 * Aucun texte ici : tout vient des attributs data-* rendus (et traduits) par
 * le serveur.
 */
(function () {
    'use strict';

    // ---- Dates locales -------------------------------------------------
    var lang = document.documentElement.lang || undefined;
    document.querySelectorAll('time[data-local]').forEach(function (el) {
        var d = new Date(el.getAttribute('datetime'));
        if (isNaN(d.getTime())) return;
        try {
            el.textContent = new Intl.DateTimeFormat(lang, { dateStyle: 'medium', timeStyle: 'short' }).format(d);
        } catch (e) { /* le texte du serveur reste */ }
    });

    // ---- Confirmation « REMPLACER » --------------------------------------
    function confirmed(form) {
        var field = form.querySelector('input[name="confirm"]');
        if (!field) return true;
        if (field.value.trim().toUpperCase() === 'REMPLACER') {
            field.setCustomValidity('');
            return true;
        }
        field.setCustomValidity(form.getAttribute('data-backup-confirm') || '');
        field.reportValidity();
        field.addEventListener('input', function () { field.setCustomValidity(''); }, { once: true });
        return false;
    }
    document.querySelectorAll('form[data-backup-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            if (!confirmed(form)) ev.preventDefault();
        });
    });

    // ---- Export : un seul à la fois --------------------------------------
    document.querySelectorAll('form[data-backup-export]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var btn = form.querySelector('button[type="submit"]');
            var label = form.querySelector('[data-label]');
            if (!btn) return;
            var before = label ? label.textContent : '';
            // Après l'envoi du formulaire, sinon le clic ne partirait pas.
            setTimeout(function () {
                btn.disabled = true;
                if (label) label.textContent = form.getAttribute('data-busy-label') || before;
            }, 0);
            // Le téléchargement ne change pas de page : le bouton revient.
            setTimeout(function () {
                btn.disabled = false;
                if (label) label.textContent = before;
            }, 15000);
        });
    });

    // ---- Restauration : envoi par morceaux --------------------------------
    var form = document.getElementById('backupRestoreForm');
    if (!form || !window.fetch || !window.Blob || !Blob.prototype.slice || !window.crypto || !crypto.getRandomValues) {
        return;
    }

    var box = form.querySelector('[data-backup-progress]');
    var bar = box ? box.querySelector('progress') : null;
    var status = form.querySelector('[data-backup-status]');
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');

    function say(text, pct) {
        if (box) box.hidden = false;
        if (status) status.textContent = text;
        if (bar && typeof pct === 'number') bar.value = pct;
    }

    function busy(on) {
        form.querySelectorAll('input, button').forEach(function (el) {
            if (el.type !== 'hidden') el.disabled = on;
        });
    }

    function fail(text) {
        busy(false);
        say(text || form.getAttribute('data-msg-network') || '');
        if (box) box.classList.add('is-error');
    }

    function uploadId() {
        var bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) {
            return ('0' + b.toString(16)).slice(-2);
        }).join('');
    }

    function restore(name, confirmValue) {
        say(form.getAttribute('data-msg-restoring') || '', 100);
        var f = document.createElement('form');
        f.method = 'POST';
        f.action = form.action;
        f.hidden = true;
        function add(n, v) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = n;
            input.value = v;
            f.appendChild(input);
        }
        form.querySelectorAll('input[type="hidden"]').forEach(function (h) { add(h.name, h.value); });
        add('archive', name);
        add('confirm', confirmValue);
        document.body.appendChild(f);
        f.submit();
    }

    function upload(file, confirmValue) {
        var url = form.getAttribute('data-upload-url') || '/admin/backup/upload';
        var chunk = parseInt(form.getAttribute('data-chunk'), 10) || 8388608;
        var total = file.size;
        var id = uploadId();
        var offset = 0;
        var tries = 0;
        var token = csrfMeta ? csrfMeta.getAttribute('content') : '';
        var uploading = form.getAttribute('data-msg-uploading') || '';

        function progress() {
            var pct = total > 0 ? Math.floor(offset * 100 / total) : 0;
            say(uploading.replace('{pct}', String(pct)), pct);
        }

        function next() {
            var end = Math.min(offset + chunk, total);
            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/octet-stream',
                    'Accept': 'application/json',
                    'X-CSRF-Token': token,
                    'X-Upload-Id': id,
                    'X-Upload-Offset': String(offset),
                    'X-Upload-Total': String(total)
                },
                body: file.slice(offset, end)
            }).then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (json) {
                    return { status: r.status, json: json || {} };
                });
            }).then(function (res) {
                if (res.status === 409 && typeof res.json.received === 'number') {
                    offset = res.json.received; // reprise là où le serveur s'est arrêté
                    progress();
                    next();
                    return;
                }
                if (!res.json.ok) {
                    fail(res.json.error || res.json.message);
                    return;
                }
                tries = 0;
                offset = res.json.received;
                progress();
                if (res.json.done) {
                    restore(res.json.name, confirmValue);
                    return;
                }
                next();
            }).catch(function () {
                tries++;
                if (tries <= 3) {
                    setTimeout(next, 1500 * tries);
                } else {
                    fail();
                }
            });
        }

        busy(true);
        if (box) box.classList.remove('is-error');
        progress();
        next();
    }

    form.addEventListener('submit', function (ev) {
        if (ev.defaultPrevented) return; // confirmation refusée
        var input = form.querySelector('input[type="file"]');
        var file = input && input.files ? input.files[0] : null;
        if (!file) return; // la validation du navigateur s'en charge
        ev.preventDefault();
        if (file.size === 0) {
            fail(form.getAttribute('data-msg-empty'));
            return;
        }
        var confirmField = form.querySelector('input[name="confirm"]');
        upload(file, confirmField ? confirmField.value.trim() : '');
    });
})();
