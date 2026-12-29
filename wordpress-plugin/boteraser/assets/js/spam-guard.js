(function () {
    'use strict';


    function guard(field) {
        var form = field.form;
        if (!form) return;
        var start = Date.now();
        var focus = false, keys = 0, paste = false, pointer = false;

        function write() {
            field.value = JSON.stringify({
                t: Date.now() - start,
                f: focus ? 1 : 0,
                k: keys,
                p: paste ? 1 : 0,
                m: pointer ? 1 : 0
            });
        }

        form.addEventListener('focusin', function () { focus = true; write(); }, { passive: true });
        form.addEventListener('keydown', function () { keys++; }, { passive: true });
        form.addEventListener('input', function () { keys++; write(); }, { passive: true });
        form.addEventListener('paste', function () { paste = true; write(); }, { passive: true });

        ['mousemove', 'touchstart', 'pointerdown'].forEach(function (ev) {
            document.addEventListener(ev, function () {
                if (!pointer) { pointer = true; write(); }
            }, { once: true, passive: true });
        });

        form.addEventListener('submit', write, true);
        form.addEventListener('click', function (e) {
            var t = e.target;
            if (t && /submit/i.test(t.type || '')) write();
        }, true);

        var stamp = form.querySelector('input[name="be_cg"]');
        if (stamp && form.classList.contains('wpcf7-form') && window.beSpamGuard) {
            var done = false;
            form.addEventListener('focusin', function () {
                if (done) return;
                done = true;
                var b = new FormData();
                b.append('action', 'boteraser_form_stamp');
                b.append('post_id', String(window.beSpamGuard.post_id));
                fetch(window.beSpamGuard.ajax, { method: 'POST', body: b, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) { if (j && j.success && j.data && j.data.stamp) stamp.value = j.data.stamp; })
                    .catch(function () {});
            });
        }

        write();
    }

    function init() {
        var fields = document.querySelectorAll('input[name="be_sg"]');
        for (var i = 0; i < fields.length; i++) guard(fields[i]);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
