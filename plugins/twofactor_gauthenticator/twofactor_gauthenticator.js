/* global rcmail, QRCode */
'use strict';
rcmail.addEventListener('init', () => {
    const root = document.getElementById('rc-security');
    if (!root) return;
    const cfg = JSON.parse(root.dataset.auth);
    root.removeAttribute('data-auth');
    const t = cfg.texts;
    const supported = cfg.available && window.isSecureContext && window.PublicKeyCredential
        && navigator.credentials;
    const login = cfg.mode === 'login';
    const pairing = cfg.mode === 'enroll' || cfg.mode === 'verify';
    const form = root.closest('form');
    if (form) form.addEventListener('submit', ev => {
        ev.preventDefault();
        ev.stopImmediatePropagation();
        root.querySelector('.rc-primary')?.click();
    }, true);

    let controller, status, busy = false;
    function element(tag, label, cls, parent = root) {
        const node = document.createElement(tag);
        node.textContent = label;
        if (cls) node.className = cls;
        parent.append(node);
        return node;
    }
    function page(title) {
        controller?.abort();
        root.replaceChildren();
        root.classList.remove('rc-manage');
        const heading = element('h2', title);
        heading.tabIndex = -1;
        heading.focus();
        element('bdi', cfg.account, 'rc-account');
        if (cfg.client) element('p', t.client + ' ' + cfg.client, 'rc-client');
        status = element('div', '', 'rc-status');
        status.setAttribute('role', 'alert');
    }
    function action(text, fn, primary = false, parent = root) {
        const b = element('button', text, primary ? 'btn btn-primary rc-primary' : 'rc-link', parent);
        b.type = 'button';
        b.onclick = () => { if (!busy) fn(); };
        return b;
    }
    function cancel() {
        if (login) run(async () => post('cancel'));
        else if (pairing) location.assign('./?_task=mail');
        else location.reload();
    }
    function input(label, length, numeric = false) {
        const box = element('input', '', 'form-control rc-entry');
        box.type = 'text';
        box.setAttribute('aria-label', label);
        box.maxLength = length;
        box.autocomplete = length === 6 ? 'one-time-code' : 'off';
        if (numeric) box.inputMode = 'numeric';
        box.addEventListener('keydown', ev => {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                root.querySelector('.rc-primary')?.click();
            }
        });
        box.focus();
        return box;
    }
    async function post(op, values = {}, signal) {
        const response = await fetch(cfg.endpoint, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', signal,
            body: new URLSearchParams({_token: cfg.token, op, ...values})
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'failed');
        if (data.redirect) location.assign(data.redirect);
        return data;
    }
    async function run(fn) {
        if (busy) return;
        busy = true;
        status.textContent = '';
        try {
            await fn();
        } catch (e) {
            if (e.message === 'reauth') {
                verify(() => setTimeout(() => run(fn), 0), false, true);
            } else if (e.name !== 'AbortError' && e.name !== 'NotAllowedError') {
                status.textContent = t[e.message] || t.failed;
            }
        } finally {
            busy = false;
        }
    }

    // Convert only the binary fields defined by WebAuthn. Older browsers lack toJSON().
    const decode = value => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    const encode = value => btoa(Array.from(new Uint8Array(value), n => String.fromCharCode(n)).join(''))
        .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    async function ceremony(create, label, signal) {
        const op = create ? 'register' : 'assert';
        const {options} = await post(op + '-start', {}, signal);
        options.challenge = decode(options.challenge);
        if (options.user) options.user.id = decode(options.user.id);
        for (const id of options.allowCredentials || options.excludeCredentials || []) id.id = decode(id.id);
        const key = await navigator.credentials[create ? 'create' : 'get']({publicKey: options, signal});
        const response = {};
        for (const field of ['clientDataJSON','attestationObject','authenticatorData','signature','userHandle']) {
            if (key.response[field]) response[field] = encode(key.response[field]);
        }
        if (create && key.response.getTransports) response.transports = key.response.getTransports();
        const credential = JSON.stringify({id:key.id, rawId:encode(key.rawId), type:key.type, response,
            clientExtensionResults:key.getClientExtensionResults()});
        return post(op + '-finish', {credential, label}, signal);
    }

    function verify(done, automatic = true, step = false) {
        const hasKey = supported && cfg.hasKeys;
        function keyView() {
            page(t.verify);
            element('p', t.keyHint);
            const start = () => {
                if (controller && !controller.signal.aborted) controller.abort();
                const current = controller = new AbortController();
                button.disabled = true;
                ceremony(false, '', current.signal).then(result => {
                    if (!result.redirect && !current.signal.aborted) done();
                }).catch(e => {
                    if (!current.signal.aborted && e.name !== 'NotAllowedError') status.textContent = t[e.message] || t.failed;
                }).finally(() => { if (controller === current) button.disabled = false; });
            };
            const button = action(t.key, start, true);
            button.id = 'passkey-login';
            action(t.useCode, () => codeView(false));
            action(t.cancel, cancel);
            if (automatic) start();
            else button.focus();
        }
        function codeView(recovery) {
            page(t.verify);
            const hint = recovery ? t.recoveryHint : t.otpHint;
            element('p', hint);
            const box = input(hint, recovery ? 10 : 6, !recovery);
            const submit = () => run(async () => {
                const code = box.value.trim();
                if (code.length !== box.maxLength) throw new Error('invalid');
                box.value = '';
                const result = await post(recovery ? 'recovery' : 'totp', {code});
                if (!result.redirect) done();
            });
            action(t.confirm, submit, true);
            if (recovery) {
                action(t.back, () => codeView(false));
            } else {
                box.addEventListener('input', () => {
                    box.value = box.value.replace(/\D/g, '');
                    if (box.value.length === 6) submit();
                });
                box.addEventListener('paste', ev => {
                    const value = ev.clipboardData.getData('text').replace(/\s/g, '');
                    if (/^\d{6}$/.test(value)) {
                        ev.preventDefault();
                        box.value = value;
                        submit();
                    }
                });
                if (hasKey) action(t.useKey, keyView);
                if (login && !step && cfg.remaining) action(t.useRecovery, () => codeView(true));
            }
            action(t.cancel, cancel);
        }
        if (hasKey) keyView();
        else codeView(false);
    }

    function finish() { location.reload(); }
    function showCodes(codes, offer) {
        page(t.codes);
        element('p', t.saveCodes);
        for (const code of codes) element('code', code);
        if (offer && supported) action(t.add, () => edit(null, true), true);
        action(t.continue, finish, !(offer && supported));
    }
    function setup() {
        if (cfg.active && !window.confirm(t.replaceHint)) return;
        run(async () => {
            const {secret} = await post('setup');
            page(t.start);
            element('p', t.setupHint);
            const qr = element('div', '', 'rc-qr');
            new QRCode(qr, {width:180, height:180,
                text:'otpauth://totp/' + encodeURIComponent(location.hostname + ':' + cfg.account) +
                    '?secret=' + secret + '&issuer=' + encodeURIComponent(location.hostname)});
            element('code', secret);
            element('p', t.otpHint);
            const box = input(t.otpHint, 6, true);
            action(t.confirm, () => run(async () => {
                const result = await post('activate', {code:box.value});
                showCodes(result.codes, true);
            }), true);
            action(t.cancel, cancel);
        });
    }
    function edit(key, enrolled = false) {
        page(key ? t.rename : t.add);
        const name = input(t.name, 80);
        name.placeholder = t.name;
        name.value = key ? key.label : '';
        action(key ? t.rename : t.add, () => {
            const label = name.value.trim();
            if (!label) return name.focus();
            run(async () => {
                if (key) await post('rename', {id:key.id, label});
                else await ceremony(true, label, new AbortController().signal);
                finish();
            });
        }, true);
        action(t.cancel, enrolled ? finish : settings);
    }
    function settings() {
        page(t.security);
        if (!cfg.active) {
            element('p', t.required);
            action(t.start, setup, true);
            if (pairing) action(t.cancel, cancel);
            return;
        }
        root.classList.add('rc-manage');
        element('p', t.active, 'rc-active');
        element('h3', t.passkeys);
        element('p', supported ? t.keyHint : t.unavailable);
        for (const key of cfg.keys) {
            const row = element('div', '', 'rc-key');
            element('bdi', key.label, '', row);
            const date = n => new Date(n * 1000).toLocaleDateString();
            element('small', t.created + ' ' + date(key.created) +
                (key.last ? ' · ' + t.last + ' ' + date(key.last) : ''), '', row);
            action(t.rename, () => edit(key), false, row);
            action(t.remove, () => {
                if (window.confirm(t.remove + ' ' + key.label + '?')) run(async () => {
                    await post('remove', {id:key.id});
                    finish();
                });
            }, false, row);
        }
        if (supported) action(t.add, () => edit(null));
        element('h3', 'Authenticator');
        action(t.replace, setup);
        element('h3', t.codes);
        element('p', t.remaining + ' ' + cfg.remaining);
        action(t.regenerate, () => {
            if (window.confirm(t.regenerate + '?')) run(async () => showCodes((await post('regenerate')).codes, false));
        });
        if (cfg.agents) element('a', t.agents, 'rc-link').href = cfg.agents;
        action(t.disable, () => {
            if (window.confirm(t.disableHint)) run(() => post('disable'));
        }).classList.add('rc-danger');
    }
    if (login || cfg.mode === 'verify') verify(finish);
    else settings();
});
