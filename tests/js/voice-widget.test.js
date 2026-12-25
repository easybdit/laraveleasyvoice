// Run with: node --test tests/js/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');

const VoiceWidget = require(path.join(__dirname, '../../resources/js/voice-widget.js'));
const {VoiceActivityDetector} = VoiceWidget;

function feed(detector, frames) {
    // frames: [[level, durationMs], ...] at ~33ms per tick
    let t = 0;
    for (const [level, ms] of frames) {
        const end = t + ms;
        for (; t < end; t += 33) {
            if (detector.push(level, t) === 'stop') {
                return t;
            }
        }
    }
    return null;
}

test('silence before any speech never stops the turn', () => {
    const d = new VoiceActivityDetector({silenceMs: 1000, maxMs: 30000});
    assert.strictEqual(feed(d, [[0.0, 5000]]), null);
});

test('speech then silence stops after silenceMs', () => {
    const d = new VoiceActivityDetector({silenceMs: 1000, threshold: 0.06, minSpeechMs: 250});
    const stoppedAt = feed(d, [[0.0, 500], [0.3, 1500], [0.01, 3000]]);
    assert.ok(stoppedAt !== null, 'should stop');
    assert.ok(stoppedAt >= 2000 + 1000 - 40 && stoppedAt <= 2000 + 1000 + 70, `stopped at ${stoppedAt}`);
});

test('a short click is not speech', () => {
    const d = new VoiceActivityDetector({silenceMs: 800, minSpeechMs: 250});
    assert.strictEqual(feed(d, [[0.5, 100], [0.0, 4000]]), null);
});

test('a pause shorter than silenceMs keeps recording', () => {
    const d = new VoiceActivityDetector({silenceMs: 1200});
    assert.strictEqual(feed(d, [[0.3, 1000], [0.0, 800], [0.3, 1000], [0.0, 500]]), null);
});

test('maxMs stops even while the caller keeps talking', () => {
    const d = new VoiceActivityDetector({maxMs: 3000});
    const stoppedAt = feed(d, [[0.4, 10000]]);
    assert.ok(stoppedAt >= 3000 && stoppedAt < 3040, `stopped at ${stoppedAt}`);
});

test('options default to off and parse true / objects', () => {
    assert.strictEqual(new VoiceWidget({agent: 'a'}).autoStop, null);
    assert.deepStrictEqual(new VoiceWidget({agent: 'a', autoStop: true}).autoStop, {});
    assert.deepStrictEqual(new VoiceWidget({agent: 'a', autoStop: {silenceMs: 900}}).autoStop, {silenceMs: 900});
    assert.strictEqual(new VoiceWidget({agent: 'a'}).async, false);
});

// ---- sendTurn with fake XHR / fetch / FormData -------------------------------

function installFakes({postStatus, postBody, polls}) {
    const sent = {headers: {}, form: []};
    global.FormData = class { append(k, v) { sent.form.push([k, v]); } };
    global.Blob = class {};
    global.XMLHttpRequest = class {
        constructor() { this.upload = {addEventListener() {}}; this.listeners = {}; }
        open(method, url) { sent.method = method; sent.url = url; }
        setRequestHeader(k, v) { sent.headers[k] = v; }
        addEventListener(name, fn) { this.listeners[name] = fn; }
        send() {
            this.status = postStatus;
            this.response = postBody;
            setImmediate(() => this.listeners.load());
        }
    };
    let n = 0;
    global.fetch = async (url) => {
        sent.polled = (sent.polled || 0) + 1;
        sent.pollUrl = url;
        const [status, body] = polls[Math.min(n++, polls.length - 1)];
        return {status, json: async () => body};
    };
    return sent;
}

test('a sync turn sends an Idempotency-Key and no async field', async () => {
    const sent = installFakes({postStatus: 200, postBody: {transcript: 'hi', audio_url: null}, polls: []});
    const w = new VoiceWidget({agent: 'a', csrfToken: 't'});
    w.session = {id: 5};
    const body = await w.sendTurn(new Blob());
    assert.strictEqual(body.transcript, 'hi');
    assert.ok(sent.headers['Idempotency-Key']);
    assert.ok(!sent.form.some(([k]) => k === 'async'));
    assert.strictEqual(sent.url, '/voice/sessions/5/turns');
    assert.strictEqual(w.state, 'ready');
});

test('an async turn polls status_url until completed', async () => {
    const sent = installFakes({
        postStatus: 202,
        postBody: {status: 'queued', status_url: '/voice/sessions/5/queued-turns/k'},
        polls: [[202, {status: 'queued'}], [202, {status: 'processing'}], [200, {status: 'completed', transcript: 'done', audio_url: null}]],
    });
    const responses = [];
    const w = new VoiceWidget({agent: 'a', csrfToken: 't', async: true, pollMs: 1, onResponse: (b) => responses.push(b)});
    w.session = {id: 5};
    const body = await w.sendTurn(new Blob());
    assert.strictEqual(body.transcript, 'done');
    assert.strictEqual(sent.polled, 3);
    assert.strictEqual(sent.pollUrl, '/voice/sessions/5/queued-turns/k');
    assert.ok(sent.form.some(([k, v]) => k === 'async' && v === '1'));
    assert.strictEqual(responses.length, 1);
    assert.strictEqual(w.state, 'ready');
});

test('an async turn that fails rejects and calls onError', async () => {
    installFakes({
        postStatus: 202,
        postBody: {status: 'queued', status_url: '/s'},
        polls: [[200, {status: 'failed', error: 'The voice turn failed.'}]],
    });
    const errors = [];
    const w = new VoiceWidget({agent: 'a', csrfToken: 't', async: true, pollMs: 1, onError: (e) => errors.push(e)});
    w.session = {id: 5};
    await assert.rejects(w.sendTurn(new Blob()), /voice turn failed/);
    assert.strictEqual(errors.length, 1);
});

test('an async turn gives up after pollTimeoutMs', async () => {
    installFakes({postStatus: 202, postBody: {status: 'queued', status_url: '/s'}, polls: [[202, {status: 'processing'}]]});
    const w = new VoiceWidget({agent: 'a', csrfToken: 't', async: true, pollMs: 2, pollTimeoutMs: 20});
    w.session = {id: 5};
    await assert.rejects(w.sendTurn(new Blob()), /too long/);
});
