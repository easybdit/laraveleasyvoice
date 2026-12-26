<h1 align="center">Laravel Easy Voice</h1>

<p align="center">
  <strong>Voice AI agents for Laravel.</strong><br>
  Speech-to-text, text-to-speech and tool-calling voice agents, on top of <a href="https://github.com/easybdit/laraveleasyai">Laravel Easy AI</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/easybdit/laraveleasyvoice"><img src="https://img.shields.io/packagist/v/easybdit/laraveleasyvoice.svg?style=flat-square&label=version" alt="Latest Version"></a>
  <a href="https://github.com/easybdit/laraveleasyvoice/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/easybdit/laraveleasyvoice/tests.yml?branch=main&style=flat-square&label=tests" alt="Tests"></a>
  <img src="https://img.shields.io/badge/license-MIT-blue?style=flat-square" alt="License">
  <img src="https://img.shields.io/badge/php-%5E8.1-777bb4?style=flat-square" alt="PHP Version">
  <img src="https://img.shields.io/badge/laravel-10%E2%80%9313-ff2d20?style=flat-square" alt="Laravel 10-13">
</p>

<p align="center">Built by <a href="https://www.easyit.com.bd">Easy IT</a></p>

---

**Laravel Easy Voice** (`easybdit/laraveleasyvoice`) lets a Laravel app talk and listen. A caller speaks; the package turns the speech into text, lets an AI agent answer (and call your own PHP functions as tools, behind Laravel Gates), turns the answer back into speech and stores every turn. It works with **OpenAI, Deepgram, ElevenLabs, Azure, Google, Groq** or **your own speech server**, speaks **Bangla** (Bangladeshi bn-BD voices through Azure), and comes with an HTTP API, a queue mode, a browser widget, realtime tokens and **phone calls through your own Asterisk PBX**. The AI part (OpenAI, Anthropic Claude, Gemini, Groq, DeepSeek, Together, Ollama, ...) comes from [Laravel Easy AI](https://github.com/easybdit/laraveleasyai).

## How it works

1. The caller's audio arrives (the browser widget, your own upload, or a queued job).
2. **Speech-to-text** turns it into text, in the caller's language.
3. The **agent** (Laravel Easy AI) reads the conversation so far and answers. It may call your **tools** first - each one checked by a Laravel Gate.
4. **Text-to-speech** turns the answer into audio (long answers piece by piece, if you want).
5. Both turns are saved (`voice_sessions`, `voice_turns`) with timing, tokens and cost; events fire at each step.
6. The caller gets the text and a private audio URL.

## Contents

[Install](#install) · [Quick start](#quick-start) · [Providers](#providers) · [Bangla](#bangla-voice-agent) · [Agent options](#agent-options) · [HTTP API](#http-api-opt-in) · [Queued turns](#queued-turns-opt-in) · [Long replies](#long-replies-spoken-in-pieces-opt-in) · [Browser widget](#browser-widget) · [Realtime](#realtime-voice) · [Phone calls](#phone-calls-through-your-own-pbx-opt-in) · [Long recordings, notes, voicemail](#long-recordings-after-call-notes-and-voicemail-opt-in-v06) · [Cookbook](#cookbook) · [Events](#events) · [Usage and cost](#usage-and-cost) · [Doctor](#setup-check-voicedoctor) · [Security](#security--trust) · [Testing](#testing) · [FAQ](#faq)

## Install

```bash
composer require easybdit/laraveleasyvoice
php artisan voice:install     # publishes config, runs migrations, asks for keys
php artisan voice:doctor      # checks the setup and says what to fix
```

By hand instead: `php artisan vendor:publish --tag=voice-config && php artisan migrate`.

**Requirements:** PHP 8.1+, Laravel 10-13 (tested in CI on each), and [`easybdit/laraveleasyai`](https://github.com/easybdit/laraveleasyai) `^2.21`, which is installed with it. The package has no LLM code of its own; `^2.21` is needed for correct token/cost totals on tool-calling turns.

<details>
<summary>Developing this package next to a local Laravel Easy AI checkout</summary>

Add a path repository to your own (uncommitted) local composer config rather than to this package's `composer.json`, so a real install for anyone else is never affected:

```json
"repositories": [
    { "type": "path", "url": "../path/to/laraveleasyai", "options": { "symlink": true } }
]
```
</details>

## Quick start

```php
use EasyAI\LaravelVoice\Agent\AuthorizedTool;
use EasyAI\LaravelVoice\Facades\Voice;

// Register an agent once, in a service provider's boot() - never in
// config/voice.php, since tool handlers are closures.
Voice::registerAgent('receptionist', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')
        ->systemPrompt('You are a friendly front-desk receptionist. Keep replies short - they are spoken aloud.')
        ->tools([
            AuthorizedTool::make(
                name: 'check_appointment',
                description: "Look up today's appointments",
                parameters: ['type' => 'object', 'properties' => []],
                ability: 'view-appointments',
                handler: fn (array $args) => Appointment::today()->get(),
            ),
        ])
        ->limits(maxTurns: 50, maxSessionSeconds: 1800);
});

// Then, per caller:
$agent = Voice::agent('receptionist');
$session = $agent->startSession(['user_id' => auth()->id()]);

$assistantTurn = $agent->handleTurn($session, $uploadedAudioPath);
// $assistantTurn->transcript  -> the AI's text reply
// $assistantTurn->audio_path  -> synthesized speech, on your private disk
```

## Providers

Pick a provider per agent (`->stt('groq')->tts('azure')`) or set the default with `VOICE_STT_PROVIDER` / `VOICE_TTS_PROVIDER`. Mix freely.

| Name | Speech-to-text | Text-to-speech | Key (`.env`) | Good for |
|---|:-:|:-:|---|---|
| `openai` | ✓ | ✓ | `VOICE_OPENAI_API_KEY` (or `OPENAI_API_KEY`) | the default; see the [shutdown note](#openai-speech-model-shutdowns) |
| `deepgram` | ✓ | ✓ | `VOICE_DEEPGRAM_API_KEY` | fast STT, Aura voices |
| `elevenlabs` | | ✓ | `VOICE_ELEVENLABS_API_KEY` + `VOICE_ELEVENLABS_VOICE_ID` | natural voices, multilingual model |
| `azure` | | ✓ | `VOICE_AZURE_SPEECH_KEY` + `VOICE_AZURE_SPEECH_REGION` | **Bangla bn-BD voices** (Nabanita, Pradeep) |
| `google` | ✓ | ✓ | `VOICE_GOOGLE_API_KEY` | bn-BD speech recognition, bn-IN voices |
| `groq` | ✓ | | `VOICE_GROQ_API_KEY` (or `GROQ_API_KEY`) | very fast, cheap Whisper |
| `local` | ✓ | ✓ | none needed | your own server - no audio leaves your network |
| `whisper_cpp` | ✓ | | none needed | [whisper.cpp](https://github.com/ggml-org/whisper.cpp) on this machine: no server, any length, timed segments (v0.6) |

**whisper.cpp on the same machine (v0.6).** No API, no key: the package runs `whisper-cli` itself (ffmpeg turns the audio into 16 kHz WAV first). Build whisper.cpp, download a model, then:

```env
VOICE_STT_PROVIDER=whisper_cpp
VOICE_WHISPER_CPP_BIN=/opt/whisper.cpp/build/bin/whisper-cli
VOICE_WHISPER_CPP_MODEL=/opt/whisper.cpp/models/ggml-large-v3-turbo-q5_0.bin
VOICE_WHISPER_CPP_VAD_MODEL=/opt/whisper.cpp/models/ggml-silero-v6.2.0.bin   # optional: skips silence
VOICE_WHISPER_CPP_LANGUAGE=bn       # set it for Bangla: on auto, whisper may write Bangla speech in another script
VOICE_WHISPER_CPP_THREADS=4
```

`raw['segments']` holds `[start, end, text]` in seconds. Speed depends on the CPU: on a 72-core server with 8 threads, an 11-second clip took about 40 seconds with the large-v3-turbo model (most of it loading the model), so use it for recordings and voicemail rather than live turns, or pick a smaller model. `voice:doctor` checks the binary, ffmpeg and model file.

**Your own server or any proxy.** Any OpenAI-compatible speech server works (for example [Speaches](https://github.com/speaches-ai/speaches) with faster-whisper, or openedai-speech): set `VOICE_LOCAL_STT_URL`, `VOICE_LOCAL_STT_MODEL`, `VOICE_LOCAL_TTS_URL`, `VOICE_LOCAL_TTS_MODEL`, `VOICE_LOCAL_TTS_VOICE`. No `Authorization` header is sent when the key is empty. To add more, give a config entry its type with `'driver'`:

```php
// config/voice.php, under 'stt' => ['providers' => [...]]
'office-whisper' => [
    'driver' => 'openai',            // openai | deepgram | google  (TTS: openai | deepgram | elevenlabs | azure | google)
    'url' => 'http://10.0.0.5:8000/v1',
    'model' => 'Systran/faster-whisper-medium',
],
```

Fully custom providers still work through Laravel's manager: `app(SpeechToTextManager::class)->extend('mine', fn () => new MySttProvider(...))`.

Every provider checks what it can before any network call - a missing or **empty** file, an oversized file or text, a missing key - and throws `\InvalidArgumentException`. After the call, a non-2xx answer is a `ProviderException` and a timeout/DNS failure is a `ConnectionException`; neither includes your key.

<details>
<summary>Provider notes (Google, Azure, Groq)</summary>

- **Google STT** uses the synchronous `speech:recognize` endpoint: about one minute and 10 MB per turn, which fits one spoken turn. The encoding comes from the file extension (wav, flac, webm, ogg, mp3); `.m4a` is refused before any call. Opus audio is sent as 48 kHz (`VOICE_GOOGLE_STT_SAMPLE_RATE`). The usage counters record Google's billed time.
- **Google TTS** counts its 5000 limit in **bytes**, not letters - Bangla is three bytes a letter, so about 1,600 Bangla letters fit. Use [`speakInChunks()`](#long-replies-spoken-in-pieces-opt-in) for longer replies.
- **Azure TTS** builds SSML for you and XML-escapes the text, so a reply containing `<` or `&` cannot break it. `voice.tts.providers.azure.voices` maps a language to a voice; `voice` overrides it per call.
- **Groq** uses the OpenAI provider class with Groq's URL (`whisper-large-v3-turbo` by default).
- **Whisper-style** endpoints (`openai`, `groq`, `local`) take a two-letter language; `bn-BD` is sent as `bn`.

</details>

<details>
<summary>Deepgram in detail</summary>

**Speech-to-text with Deepgram** — a second STT provider alongside OpenAI, useful if you already have a Deepgram account or want its pricing/latency profile instead:

```env
VOICE_STT_PROVIDER=deepgram        # or leave the default (openai) and pass 'deepgram' per call instead
VOICE_DEEPGRAM_API_KEY=...
# optional overrides - all have working defaults:
# VOICE_DEEPGRAM_BASE_URL=https://api.deepgram.com/v1
# VOICE_DEEPGRAM_STT_MODEL=nova-2
# VOICE_DEEPGRAM_STT_TIMEOUT=60
# VOICE_STT_MAX_FILE_SIZE=26214400   # 25MB, shared with the openai STT provider
# VOICE_STT_RETRIES=2                # connection-level failures only, never retries a non-2xx response
# VOICE_STT_RETRY_SLEEP_MS=250
```

```php
use EasyAI\LaravelVoice\Facades\Voice;

$result = Voice::stt('deepgram')->transcribe($audioPath, [
    'model' => 'nova-2',   // optional - falls back to voice.stt.providers.deepgram.model
    'language' => 'bn',    // optional ISO-639-1 code - omit it to let Deepgram auto-detect where the model supports it
]);

$result->text;              // transcript string, '' if Deepgram heard no speech
$result->durationSeconds;   // audio duration Deepgram reported, or null
$result->raw;                // full decoded Deepgram response, for anything not already normalized
```

Or wire it into an agent the same way as OpenAI: `$agent->stt('deepgram')->tts('openai')->llm('openai')`.

`DeepgramSttProvider::transcribe()` validates everything it can before making a network call - a missing/unreadable file, an oversized file (`max_file_size`), an empty (0-byte) file, and a missing/blank API key all throw `\InvalidArgumentException` immediately, no request sent. Once the request is made: a non-2xx response, an unparseable (non-JSON) response body, or a response missing the expected `results` field all throw `EasyAI\LaravelVoice\Exceptions\ProviderException`; a timeout, DNS failure, or other connection-level problem throws `EasyAI\LaravelVoice\Exceptions\ConnectionException`. Neither exception ever includes your API key - only Deepgram's own returned status/body. A genuinely empty transcript (Deepgram understood the audio but heard no speech) is *not* an error - it comes back as a normal result with `text === ''`.

**Text-to-speech with Deepgram** — a third TTS provider alongside OpenAI and ElevenLabs, using Deepgram's Aura voices. Shares the same `VOICE_DEEPGRAM_API_KEY` as Deepgram STT above (one Deepgram account, one key) — no separate `VOICE_DEEPGRAM_TTS_API_KEY` exists or is needed:

```env
VOICE_TTS_PROVIDER=deepgram        # or leave the default (openai) and pass 'deepgram' per call instead
VOICE_DEEPGRAM_API_KEY=...         # reused from the STT config above - set it once
# optional overrides - all have working defaults:
# VOICE_DEEPGRAM_BASE_URL=https://api.deepgram.com/v1   # shared with Deepgram STT
# VOICE_DEEPGRAM_TTS_MODEL=aura-2-thalia-en
# VOICE_DEEPGRAM_TTS_FORMAT=mp3
# VOICE_DEEPGRAM_TTS_TIMEOUT=60
# VOICE_DEEPGRAM_TTS_MAX_INPUT_LENGTH=2000   # Deepgram's own documented per-request character cap
```

```php
use EasyAI\LaravelVoice\Facades\Voice;

$result = Voice::tts('deepgram')->synthesize('Hello there', [
    'model' => 'aura-2-thalia-en',   // optional - falls back to voice.tts.providers.deepgram.model
    'format' => 'mp3',               // optional - Deepgram's own "encoding" value (mp3, linear16, mulaw, alaw, flac, aac, opus)
]);

$result->binary;             // raw audio bytes
$result->mimeType;           // e.g. audio/mpeg for mp3
$result->durationSeconds;    // always null - Deepgram's /v1/speak response doesn't include one, so this package doesn't invent it
$result->raw;                 // always [] - the response body is audio, not JSON, so there's no structured payload to keep
```

Or wire it into an agent the same way as the others: `$agent->stt('openai')->tts('deepgram')->llm('openai')`.

Unlike OpenAI/ElevenLabs, Deepgram has **no separate "voice" parameter** — the `model` value itself selects the voice (e.g. `aura-2-thalia-en` is the "Thalia" voice), confirmed against Deepgram's own current API reference, so this provider has no `voice` option to set. `DeepgramTtsProvider::synthesize()` validates empty text, `max_input_length` (Deepgram's own documented 2000-character cap — a longer request would otherwise get a 413 from Deepgram itself), and a missing/blank API key before making any network call, all as `\InvalidArgumentException`. Once the request is made: a non-2xx response or an empty audio body both throw `ProviderException`; a timeout, DNS failure, or other connection-level problem throws `ConnectionException`. Neither exception ever includes your API key. This is a buffered implementation only — the full audio is generated and returned in one response, the same way the OpenAI and ElevenLabs providers already work; streaming isn't implemented for any TTS provider yet.

**A full voice agent on Deepgram end-to-end** — `VoiceAgent::handleTurn()` (audio → STT → LaravelEasyAI → TTS → stored `AudioResult`) is provider-agnostic by construction, so pointing both ends at Deepgram is just driver selection, no different from any other combination:

```php
Voice::registerAgent('deepgram-assistant', function ($agent) {
    $agent->stt('deepgram')->tts('deepgram')->llm('openai')
        ->systemPrompt('You are a helpful voice assistant. Keep replies short - they will be spoken aloud.');
});
```

Providers can also be mixed freely per agent, e.g. `->stt('deepgram')->tts('openai')` — `VoiceAgent` never special-cases which driver is behind either interface.

**Tool-calling on Deepgram + Together** — the tool-calling pattern shown earlier isn't OpenAI-only either; the same `AuthorizedTool` handler, Gate check, and `ToolCallStarted`/`ToolCallCompleted` events work unchanged with a non-OpenAI STT/TTS pair and a non-OpenAI LLM:

```php
Voice::registerAgent('school-attendance', function ($agent) {
    $agent->stt('deepgram')->tts('deepgram')->llm('together')->tools([
        AuthorizedTool::make(
            name: 'check_attendance',
            description: "Check today's attendance",
            parameters: ['type' => 'object', 'properties' => []],
            ability: 'view-attendance',
            handler: fn (array $args) => ['present' => 42],
            tier: AuthorizedTool::TIER_READ,
        ),
    ]);
});
```

Verified live end-to-end, not just against `Http::fake()`: a real speech WAV transcribed by Deepgram, a genuine tool call made by Together's LLM, the handler executing and its result being fed back, Together's final response being persisted, and Deepgram TTS synthesizing it into real audio — from a separate Laravel R&D app installing this package from its published GitHub commit. `VoiceAgent` doesn't special-case which LLM sits behind `llm()` any more than it special-cases which STT/TTS driver is behind `stt()`/`tts()`.

</details>

## Bangla voice agent

```env
VOICE_LANGUAGE=bn                 # default language for every agent (optional)
VOICE_STT_PROVIDER=groq           # or openai, google, local
VOICE_GROQ_API_KEY=...
VOICE_TTS_PROVIDER=azure
VOICE_AZURE_SPEECH_KEY=...
VOICE_AZURE_SPEECH_REGION=southeastasia
```

```php
Voice::registerAgent('helpdesk', function ($agent) {
    $agent->stt('groq')->tts('azure')->llm('openai')
        ->language('bn')                       // STT hint + picks the bn-BD voice
        ->speakInChunks(400)                   // long replies are spoken piece by piece
        ->systemPrompt('তুমি একজন সাহায্যকারী। সবসময় ছোট, সহজ বাংলায় উত্তর দাও।');
});
```

**Which language is used**, first one set wins: the call's own `$options['stt'|'tts']['language']` → the session's `language` (also the HTTP API's `language` field) → the agent's `language()` → `VOICE_LANGUAGE`. With none set, the STT model detects the language itself. The session's `voice` column, when set, is used as the TTS voice.

Voices: Azure `bn-BD-NabanitaNeural` (female, the default for `bn`) and `bn-BD-PradeepNeural` (male); Google `bn-IN-*` voices; ElevenLabs' multilingual model with a voice of your choice. Tell the model to answer in Bangla in the system prompt - the language setting does not change what the LLM writes.

## Agent options

| Method | Default | What it does |
|---|---|---|
| `stt($name)` / `tts($name)` / `llm($name)` | config defaults | providers for this agent |
| `systemPrompt($text)` | none | instructions for the LLM |
| `tools([...])` | none | `AuthorizedTool`s the LLM may call |
| `maxSteps($n)` | 5 | tool-calling rounds per turn |
| `limits($maxTurns, $maxSessionSeconds)` | 50, 1800 | ends the session past either limit |
| `contextTurns($n)` | 10 | earlier turns sent as context |
| `language($code)` | none | STT hint and TTS language (see above) |
| `speakInChunks($maxChars)` | off | speak long replies piece by piece |
| `streamResponses()` | off | `ResponseChunkReceived` event per text delta |

Per call: `handleTurn($session, $audioPath, ['stt' => [...], 'tts' => [...], 'idempotency_key' => '...'])`.

## HTTP API (opt-in)

```env
VOICE_ROUTES_ENABLED=true
```

The routes run under `['web', 'auth']` by default - every request triggers billed STT/LLM/TTS calls, so there is no guest-open default.

```
POST /voice/sessions                    {"agent": "receptionist", "language": "bn"}  -> 201 {"id": 1, "agent": "receptionist", "status": "active"}
POST /voice/sessions/1/turns            multipart: audio=<file>                     -> {"id": 5, "transcript": "...", "audio_url": "...", "tool_calls": [...], "latency_ms": 900}
POST /voice/sessions/1/turns            multipart: audio=<file>, async=1             -> 202 {"status": "queued", "idempotency_key": "...", "status_url": "..."}
GET  /voice/sessions/1/queued-turns/KEY                                             -> 202 queued|processing, 200 completed (same fields as a turn) or failed, 404 unknown
GET  /voice/sessions/1/turns/5/audio                                                -> the audio, owner only
POST /voice/sessions/1/end              {}                                          -> {"id": 1, "status": "ended"}
```

Every session route answers 403 to anyone but the session's owner (`VoiceSession::isOwnedBy()`), and checks the tenant too when `voice.routes.tenant_resolver` is set. Status codes: 422 bad audio (wrong type, too big, empty), 429 limit reached, 409 session not active or the same `Idempotency-Key` still running, 502 provider down (the real error is logged, never shown).

To allow anonymous callers, set both `VOICE_ROUTES_ALLOW_GUEST=true` **and** `VOICE_ROUTES_REQUIRE_AUTH=false`. A long-lived signed cookie (separate from Laravel Easy AI's own guest cookie) then identifies a returning guest. `VOICE_ROUTES_REQUIRE_AUTH` is an env var on purpose: a hand edit to the published config's `middleware` array is lost on the next `vendor:publish --force`.

<details>
<summary>Safe retries (<code>Idempotency-Key</code>) and crash recovery</summary>

**Retrying a turn safely — `Idempotency-Key` (optional):** a network timeout doesn't tell you whether the server actually finished processing your last request. Send the same client-generated key on a retry and `POST /voice/sessions/{id}/turns` becomes safe to repeat — STT/LLM/tools/TTS never run twice for it, and you get back the exact same response instead of a second billed turn:

```
POST /voice/sessions/1/turns
Idempotency-Key: <a client-generated id, unique per attempt>
multipart: audio=<file>
```

A key already tied to a turn still being processed returns `409`; a key tied to one that already finished returns the original result again, unchanged. A key already tied to one that failed returns that same failure — retrying under that exact key is not re-attempted, so use a new key if you genuinely want to try again. Omit the header entirely for the exact behavior this package has always had.

**Recovering from a crashed attempt:** if the process handling a turn dies mid-flight (a killed worker, a server restart) before it ever reaches a final `completed`/`failed` state, its row is left stuck at `pending`. A retry sent with that *same* `Idempotency-Key`, once the stuck row has been `pending` for longer than `voice.turn_recovery.stale_after_seconds` (`VOICE_TURN_STALE_AFTER_SECONDS`, default 300 seconds), safely resumes it instead of returning `409` forever:

- If STT itself never finished, it runs again from your retry's audio.
- If STT already finished and persisted a transcript, it is **not** re-run — only the LLM/tool-calling/TTS portion resumes, reusing that same transcript.
- A `409` still applies to a `pending` turn that hasn't been stuck for longer than the threshold — a genuinely slow but still-alive attempt is never mistaken for an abandoned one.

`stale_after_seconds` is a timestamp-based heuristic, not a computed safe value — it has no way to distinguish a crashed process from one that's simply still working, and the shipped default of 300 seconds is **not** guaranteed to be enough for every legitimate turn. Concretely, this package's own shipped defaults alone already sum to more than 300 seconds in the worst case, before your agent's own tools are even counted:

| Stage | Shipped default | Worst case |
|---|---|---|
| STT | 60s timeout × 2 attempts | ~120s |
| LLM/tool loop | 60s timeout/call × `maxSteps` (5) | ~300s |
| TTS | 60s timeout × 2 attempts | ~120s |
| **Combined provider-timeout budget** | | **~540s** |

That ~540s is the sum of the shipped provider-timeout *budgets*, not a guaranteed absolute ceiling — a real turn usually finishes far faster, but nothing stops it from using the full budget against a slow provider or a loaded model. On top of it, every tool call your agent makes runs your own closure (`Tool::execute()`) with **no timeout enforced anywhere** in this package or in LaravelEasyAI, so real tool-handler latency (a database query, an external API call) can push the true worst case higher still.

Set `VOICE_TURN_STALE_AFTER_SECONDS` above the real maximum time one of your own turns can legitimately take — computed from *your* configured STT/TTS timeouts and retries, *your* agent's `maxSteps` and LLM provider timeout, and *your* slowest tool handler's expected duration, plus a safety margin — before relying on this in production. Leaving every default untouched is not, by itself, a safe configuration for this setting; this package has no reliable way to know your configured LLM provider's own timeout or your tools' real latency, so it does not guess a safe value for you.

**Recovery is at-least-once, not exactly-once:** if a stale attempt is recovered after its LLM step already called a tool, that tool may run again — there is no way for this package to know whether an arbitrary tool handler's own external side effect (an email sent, a record charged) already happened right before the original process died. Any tool with a real side effect should be made idempotent by the application itself (e.g. accept and de-duplicate on its own idempotency argument) — this package does not and cannot solve that for you.

This same at-least-once boundary applies to provider usage/cost accounting, not just tool side effects: a provider call can succeed — and be billed by the provider — moments before the process handling it crashes, before this package ever gets to record that call's usage. Recovery may then run that same provider work again. Because usage/cost is persisted incrementally as each step completes (not batched until the whole turn finishes), an abandoned attempt's already-recorded partial usage is never rolled back or deduplicated against the attempt that eventually succeeds — `voice_sessions.total_prompt_tokens`/`total_completion_tokens`/`estimated_cost` can therefore end up reflecting more than one execution's worth of work for what is, from the caller's side, a single logical turn. This package does not claim exactly-once billing across a crash/recovery boundary — it is an inherent limitation of recovering from a crash without a distributed lease/coordination system, not a bug to be silently papered over.

Every write this package makes to a turn or its session counters after a recovery attempt begins is itself ownership-fenced: if another execution has already reclaimed a turn, an execution that was merely slow (not actually dead) is prevented from overwriting the recovered result or crediting usage for work whose outcome was already discarded — it stops and raises a conflict instead. What is *not* prevented, and cannot be, is a genuine provider-side charge that already happened before that detection.

</details>

## Queued turns (opt-in)

A voice turn can take several seconds (STT + LLM + tools + TTS). Run it on a queue worker instead of inside the web request:

```php
$key = Voice::agent('receptionist')->queueTurn($session, $audioPath);   // copies the audio, dispatches ProcessVoiceTurn

VoiceAgent::turnStatus($session, $key);
// ['status' => 'queued' | 'processing' | 'completed' (+ 'turn') | 'failed' (+ 'error') | 'unknown']
```

```env
VOICE_QUEUE_ENABLED=true          # lets the HTTP API accept async=1 (queueTurn() itself always works)
VOICE_QUEUE_CONNECTION=redis      # optional
VOICE_QUEUE_NAME=voice            # optional
VOICE_QUEUE_TIMEOUT=280           # keep below VOICE_TURN_STALE_AFTER_SECONDS (300)
```

Every queued turn carries an idempotency key, so a job delivered twice never bills the same turn twice - the second run gets the stored result. The agent is rebuilt from its `registerAgent()` factory inside the worker; only `$options['stt']` and `$options['tts']` travel with the job. The uploaded audio is deleted once the turn is done or has failed. Needs a running `php artisan queue:work`.

## Long replies spoken in pieces (opt-in)

A long LLM answer can be over a TTS provider's limit (Deepgram 2,000 characters, Google 5,000 bytes) and would then fail the whole turn. With `->speakInChunks(400)` the reply is cut on sentence ends (`.` `!` `?` and the Bangla `।`), each piece is one TTS request, and the pieces are joined into the stored audio file:

```php
Event::listen(SpeechChunkSynthesized::class, function ($e) {
    // $e->index, $e->total, $e->text, $e->audio->binary - ready before the rest of the reply
    broadcast(new YourAudioChunkEvent($e->session->id, $e->index, base64_encode($e->audio->binary)));
});
```

Joining works for MP3, AAC, WAV, PCM and mu-law output. For formats that cannot be joined end to end (Ogg/Opus, WebM) the reply is sent as one request, as before.

## Streaming text responses (opt-in)

```php
Voice::registerAgent('receptionist', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')->streamResponses();
});
```

```php
Event::listen(ResponseChunkReceived::class, function ($event) {
    // $event->chunk  -> the partial text delta
    // $event->type   -> 'content' or 'thinking' (reasoning-capable models)
    broadcast(new YourOwnBroadcastEvent($event->session->id, $event->chunk));
});
```

Text only — TTS still synthesizes the complete reply once at the end of the turn, since none of the shipped TTS providers support streaming audio output. Full duplex audio streaming is a realtime-transport feature, tracked separately below.

## Browser widget

```env
VOICE_ROUTES_ENABLED=true
```

```bash
php artisan vendor:publish --tag=voice-assets
```

```html
<script src="/vendor/laraveleasyvoice/voice-widget.js"></script>
<meta name="csrf-token" content="{{ csrf_token() }}">

<button id="talk">Hold to talk</button>
<script>
  const widget = new VoiceWidget({
      agent: 'receptionist',
      language: 'bn',                       // optional, becomes the session's language
      onStateChange: (state) => console.log('state:', state), // idle, starting, ready, recording, uploading, thinking, speaking, ended
      onResponse: (turn) => console.log('assistant said:', turn.transcript),
      onError: (error) => console.error(error),

      // Optional, all off by default:
      autoStop: true,                       // stop recording by itself when the caller goes quiet
      async: false,                         // true = queued turns + polling (needs VOICE_QUEUE_ENABLED)
      onLevel: (level) => {},               // 0-1 mic level while recording
      onPlaybackLevel: (level) => {},       // 0-1 reply level while speaking
      onUploadProgress: (percent) => {},    // 0-100 while the turn uploads
  });

  const button = document.getElementById('talk');

  (async () => {
      await widget.start();

      button.addEventListener('mousedown', () => widget.startRecording());
      button.addEventListener('mouseup', () => widget.stopRecording());   // not needed with autoStop
  })();
</script>
```

**`autoStop`** waits for real speech first (a pause before speaking does not end the turn), then sends the turn after 1.2 s of quiet, or after 30 s anyway. Tune it with `{silenceMs, threshold, minSpeechMs, maxMs}`. The turn's result then arrives through `onResponse` / `onError`.

Every turn is sent with its own `Idempotency-Key`. A synchronous turn stays `uploading` for the whole server round trip; with `async: true` the widget switches to `thinking` once the server has accepted the turn, polls its `status_url`, then plays the reply. `widget.stopSpeaking()` stops local playback (a "stop talking" button), which is **not** server-side barge-in - see [Realtime](#realtime-voice). The widget only talks to this package's own HTTP API and ships no third-party code. A full page with a polished UI is in [examples/](examples/).

<details>
<summary>Troubleshooting: "Turn failed" / a provider 401 that only happens through the browser, never from the CLI</summary>

If `php artisan tinker` or `vendor/bin/phpunit` can reach your STT/TTS provider fine but the widget can't, check whether your `php artisan serve` process is older than your last `.env` edit. Laravel's `.env` loader does not override a variable that's already present in the process environment - if the shell you launched `serve` from had already exported an (empty or stale) value for one of these keys, `.env`'s value is silently ignored for the lifetime of that server process, even though `config:show`/tinker from a clean shell resolve it correctly. Restarting `php artisan serve` from a shell without that variable set fixes it.

</details>

## Realtime voice

**Realtime voice (browser-direct, OpenAI)**

```env
VOICE_REALTIME_ENABLED=true
VOICE_REALTIME_OPENAI_API_KEY=sk-...   # a real OpenAI key - deliberately separate from
                                         # VOICE_OPENAI_API_KEY (voice.stt/tts), which may be
                                         # pointed at a different, OpenAI-compatible provider
VOICE_REALTIME_OPENAI_VOICE=alloy
```

```html
<script src="/vendor/laraveleasyvoice/voice-realtime.js"></script>
<meta name="csrf-token" content="{{ csrf_token() }}">
<button id="start">Start realtime call</button>
<button id="stop">Interrupt</button>
<script>
  const session = new VoiceRealtimeSession({
      onConnected: () => console.log('live'),
      onEvent: (event) => console.log('event:', event.type, event), // transcripts, turn boundaries, etc. - see OpenAI's Realtime event reference
      onRemoteLevel: (level) => {}, // 0-1 amplitude of the model's voice, for a live waveform
      onError: (error) => console.error(error),
  });

  document.getElementById('start').addEventListener('click', () => session.connect());
  document.getElementById('stop').addEventListener('click', () => session.interrupt());
</script>
```

Publish it with the same `voice-assets` tag as the turn-based widget. `VoiceRealtimeSession` mints a token from `/voice/realtime/token`, then opens a `RTCPeerConnection` **directly from the browser to OpenAI** — Laravel is never in the audio path. `interrupt()` sends OpenAI's `response.cancel` event as an explicit "stop" control; note that OpenAI's own server-side voice-activity detection already auto-interrupts a response when it detects you speaking in the default session config, so `interrupt()` is a backstop, not the only thing making this feel like a real conversation.

**Realtime is provider-selectable, like `voice.stt`/`voice.tts`** — `voice.realtime.default` and `voice.realtime.providers.<name>`, same shape, same reason (so you can choose per your own cost/latency/data-residency needs rather than being locked to one vendor). The token endpoint accepts a `provider` parameter (`'openai'` or `'deepgram'`, both live-verified), and each provider has its own browser client class — `VoiceRealtimeSession` (OpenAI, WebRTC) and `VoiceRealtimeDeepgramSession` (Deepgram, WebSocket) — since the two protocols are not close enough to share one class's connection logic. Requesting an unsupported provider from the token endpoint returns a clear 422, rather than silently misconnecting.

<details>
<summary>Realtime voice (browser-direct, Deepgram)</summary>

```env
VOICE_REALTIME_ENABLED=true
VOICE_REALTIME_DEEPGRAM_API_KEY=...   # needs Owner/Admin role (or explicit keys:write scope) -
                                        # a default/member key gets a live 403 INSUFFICIENT_PERMISSIONS,
                                        # confirmed against a real account, since minting a scoped
                                        # key is itself a privileged key-management operation
```

```html
<script src="/vendor/laraveleasyvoice/voice-realtime-deepgram.js"></script>
<meta name="csrf-token" content="{{ csrf_token() }}">
<button id="start">Start realtime call</button>
<button id="stop">Interrupt</button>
<script>
  const session = new VoiceRealtimeDeepgramSession({
      greeting: 'Hello! How can I help you today?',
      onConnected: () => console.log('live'),
      onTranscript: (text, role) => console.log(role, text), // 'user' or 'assistant'
      onEvent: (event) => console.log('event:', event.type, event),
      onLocalLevel: (level) => {}, // 0-1 mic input amplitude
      onRemoteLevel: (level) => {}, // 0-1 agent speech amplitude
      onError: (error) => console.error(error),
  });

  document.getElementById('start').addEventListener('click', () => session.connect());
  document.getElementById('stop').addEventListener('click', () => session.interrupt());
</script>
```

Publish it with the same `voice-assets` tag as the other clients. `VoiceRealtimeDeepgramSession` mints a scoped key from `/voice/realtime/token`, then opens a raw WebSocket **directly from the browser to Deepgram** at `wss://agent.deepgram.com/v1/agent/converse` — Laravel is never in the audio path. By default, the agent's "think" (LLM) stage uses Deepgram-managed `open_ai`/`gpt-4o-mini` — Deepgram bills this through your Deepgram account, so **no separate OpenAI key is required** to use this client at all (override via the `think` option if you want a different provider/model, or your own `agent.think.endpoint` for a fully custom LLM). `listen`/`speak` similarly default to Deepgram's own `nova-3` STT and `aura-2-thalia-en` TTS voice, both overridable.

Every protocol detail here (connection URL, browser auth via `Sec-WebSocket-Protocol` subprotocols, the `Settings` message shape, event names) was verified against Deepgram's own official SDK source code, not prose documentation alone — two independent Deepgram doc pages disagreed with each other on both the URL and the event-naming convention before that cross-check. See the top of `voice-realtime-deepgram.js` for the full list of what was confirmed and how.

**Honesty note on `interrupt()`**: unlike OpenAI's `response.cancel`, Deepgram's protocol has no confirmed explicit "stop the current response" message — `interrupt()` here is a best-effort local mute/playback-clear only. Real barge-in relies on Deepgram's own server-side turn detection reacting to continuous mic streaming, which this client always does, including while the agent is talking.

</details>

<details>
<summary>Why a second realtime provider (e.g. Together AI's Cartesia Sonic) isn't just a config entry</summary>

Realtime/live-voice protocols are **not** standardized the way simple request/response STT/TTS endpoints often are. OpenAI's Realtime API is one integrated WebRTC session that does speech-in, the LLM turn, speech-out, voice-activity detection, and turn-taking, all server-side — which is *why* this package's entire realtime footprint could be "mint a token, then do one WebRTC handshake." Cartesia Sonic (available on Together AI) is a fast, genuinely impressive **streaming text-to-speech** API — but it's one-way (text in, audio out) over a WebSocket, with no speech-in, no LLM orchestration, and no turn-taking of its own.

A Together/Cartesia-based realtime provider is a real project, not a quick addition, and would need, in order:
1. **Streaming STT** — confirmation of whether Together's STT models expose a genuine low-latency streaming/WebSocket mode (not just the batch endpoint this package already uses), verified against current docs.
2. **Cartesia's exact WebSocket protocol** — the literal `wss://` URL and auth format weren't fully confirmed even during this research; needed before writing a client against it.
3. **A place to run turn-taking/VAD/interruption logic** — OpenAI does this server-side, invisibly. Stitching STT + an LLM call + TTS yourself means *this package* (or the host app) has to decide when the user has stopped talking and it's the model's turn to respond, and how to cut off TTS playback mid-stream on interruption. That's a meaningful design decision, not a config value - most likely a `RealtimeConnection` implementation that runs the loop over WebSockets (browser-to-Laravel-to-Together, or browser-direct to Together with a scoped token if Cartesia supports one - unconfirmed).

If/when this gets built, it'll be its own reviewed increment, following the same verify-then-implement discipline as everything else in this README - not merged in as a same-day follow-up to a different feature.

</details>

**What's actually been verified live vs. what hasn't.** `OpenAiRealtimeTokenBroker` and `DeepgramRealtimeTokenBroker` (the server-side token-minting halves) have both been tested against real accounts with real credentials — and that testing genuinely mattered: two documentation-review passes on OpenAI's request body both missed fields a real API call rejected outright (`session.type` was required and missing; `session.voice` doesn't exist, it's nested under `session.audio.output.voice`), and Deepgram's `scopes` field turned out to be required despite being documented as optional. All fixed and re-verified live. **Deepgram's full browser connection has been verified live, end-to-end**: a real browser session against a real Deepgram account, mic audio in, `ConversationText` transcripts for both sides of the conversation, synthesized speech played back, clean disconnect. **OpenAI's WebRTC connection has not** — token minting works, but the connection step itself is still blocked on that particular account's billing (see the 429 troubleshooting note below), separate from anything this package controls. Neither browser connection can be exercised by `vendor/bin/phpunit` at all — there is no way to open a real WebRTC/WebSocket connection or use real microphone/speaker hardware from a PHP test process — so this live-testing distinction matters more than usual here. Expect the occasional event-reliability rough edge on OpenAI's side specifically (`response.cancel`/`conversation.item.truncate` community reports) once its connection is unblocked — that's OpenAI's API surface, not something this package can smooth over.

<details>
<summary>Troubleshooting: connect() fails with "HTTP 429" even though the token mints successfully</summary>

Token minting (`POST /v1/realtime/client_secrets`) and the actual WebRTC connection (`POST /v1/realtime/calls`) are billed/gated differently on OpenAI's side — minting a token can succeed with zero account balance, while the connection itself is the metered part. A `429` specifically at the `connect()` step (not at token minting) almost always means **no billing/credits configured on the OpenAI account**, not genuine rate-limiting or a bug here — confirmed live: minting worked, connecting 429'd, and the account's own dashboard showed `Credit remaining: $0.00` with "Add credits" still an unchecked setup step. Add a small amount of credit on [platform.openai.com/settings/billing](https://platform.openai.com/settings/organization/billing) and retry. (Phase 13's fix to surface OpenAI's real error body makes this diagnosable from the error message itself, rather than a bare status code.)

</details>

## Phone calls through your own PBX (opt-in)

Put the agent on a phone line with your own **Asterisk** (FreeSWITCH can call the same HTTP API). The caller dials a normal local number from your IPTSP or SIP trunk; Asterisk records each sentence (it stops when the caller goes quiet), the package answers, and Asterisk plays the reply. No foreign number, no per-minute platform fee beyond your trunk.

```
caller ──SIP──> Asterisk ──AGI──> voice-agent.agi ──HTTPS + token──> Laravel /voice/telephony/*
                                     (record, convert, play)            (STT → agent + tools → TTS)
```

**1. Laravel** (`.env`):

```env
VOICE_TELEPHONY_ENABLED=true
VOICE_TELEPHONY_TOKEN=a-long-random-secret      # the PBX's password; with none set, every request is refused
VOICE_TELEPHONY_ALLOWED_IPS=203.0.113.10        # optional: your PBX's address
VOICE_TELEPHONY_AGENT=helpdesk
VOICE_TELEPHONY_LANGUAGE=bn
VOICE_TELEPHONY_GREETING="আসসালামু আলাইকুম। এই কলটি একটি স্বয়ংক্রিয় সহকারী গ্রহণ করছে।"
VOICE_TELEPHONY_TRANSFER_TO=PJSIP/support       # optional: where "talk to a person" goes
```

```php
use EasyAI\LaravelVoice\Agent\Tools\EndCallTool;
use EasyAI\LaravelVoice\Agent\Tools\TransferToHumanTool;

// A phone caller is a guest: gate abilities must accept a null user.
Gate::define('voice-end-call', fn (?User $user) => true);
Gate::define('voice-transfer-call', fn (?User $user) => true);

Voice::registerAgent('helpdesk', function ($agent) {
    $agent->stt('groq')->tts('azure')->llm('openai')->language('bn')
        ->systemPrompt('তুমি ফোনে গ্রাহকের সাহায্যকারী। ছোট উত্তর দাও। কাজ শেষ হলে বিদায় বলে end_call ডাকো। গ্রাহক মানুষ চাইলে transfer_to_human ডাকো।')
        ->tools([EndCallTool::make(), TransferToHumanTool::make(), /* your own AuthorizedTools */]);
});
```

**2. Asterisk** - copy the two files (`php artisan vendor:publish --tag=voice-asterisk` puts them in `asterisk/`):

```bash
cp asterisk/voice-agent.agi /var/lib/asterisk/agi-bin/ && chmod +x /var/lib/asterisk/agi-bin/voice-agent.agi
cp asterisk/extensions_voice.conf /etc/asterisk/     # then: #include extensions_voice.conf in extensions.conf
apt install ffmpeg                                   # converts reply audio to 8 kHz for the phone
```

```ini
; /etc/asterisk/voice-agent.conf  (chmod 600 - it holds the token)
[voice-agent]
base_url = https://app.example.com/voice/telephony
token = a-long-random-secret
```

Send your DID to it: `exten => 09612000000,1,Goto(voice-agent,s,1)`. The script needs only Python 3 (standard library) and ffmpeg or sox.

**What happens on a call:** the greeting plays; each caller sentence is recorded until 2 s of quiet (`silence_seconds`), checked for real sound first (a silent recording is never sent to the paid STT API; two silent turns in a row play a goodbye and hang up), posted with an `Idempotency-Key`, and the reply is played. `end_call` makes the next response say `hangup: true`; `transfer_to_human` returns `transfer_to` and the dialplan dials it. When the caller hangs up, the session is ended. A 5xx answer is retried once with the same key.

**Who is calling:** a phone session has no Laravel user. The caller's number is kept in `$session->metadata['caller']` (set `VOICE_TELEPHONY_STORE_CALLER=false` to leave it out), so your tools can look the customer up - `CurrentVoiceSession::get()->metadata['caller']`. The session's `guest_token` is an HMAC of the number, so the memory tools recognize the caller on the next call.

**Endpoints** (all need `Authorization: Bearer <VOICE_TELEPHONY_TOKEN>`; they reach only `phone` sessions, never a web user's):

```
POST /voice/telephony/calls                       {"caller": "+8801711000000", "call_id": "..."}  -> 201 {"session_id", "greeting_audio_url"}
POST /voice/telephony/calls/{id}/turns            multipart audio=<wav>                         -> {"caller_said", "transcript", "audio_url", "hangup", "transfer_to"}
GET  /voice/telephony/calls/{id}/audio/{turn|greeting}                                          -> the audio
POST /voice/telephony/calls/{id}/end                                                            -> {"status": "ended"}
```

Tested against a real Asterisk 22 (calls placed through Local channels with a scripted caller): a full two-turn Bangla call ending with `end_call`, a caller hanging up mid-call, a transfer to a human extension, and a silent caller. Not yet tested with a real SIP trunk and handset. **Telling callers that an automated system handles the call (and that it is recorded, if you keep audio) is your duty** - put it in the greeting.

## Cookbook

Real, runnable patterns. Everything here is composition of what is documented above - Laravel Easy Voice orchestrates, Laravel Easy AI thinks. Complete drop-in pages are in **[examples/](examples/)** (turn-based widget, OpenAI realtime, Deepgram realtime).

**Basic voice assistant**

```php
Voice::registerAgent('assistant', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')
        ->systemPrompt('You are a helpful voice assistant. Keep replies short - they will be spoken aloud.');
});
```

**Tool-calling (customer support: "Where is my order?")**

```php
Voice::registerAgent('support', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')->tools([
        AuthorizedTool::make(
            name: 'get_order_status',
            description: 'Look up the shipping status of an order by its order number',
            parameters: ['type' => 'object', 'properties' => [
                'order_number' => ['type' => 'string'],
            ], 'required' => ['order_number']],
            ability: 'view-own-orders',
            handler: fn (array $args) => Order::where('number', $args['order_number'])
                ->where('user_id', auth()->id()) // never trust the model to scope this itself
                ->firstOrFail()
                ->only(['status', 'estimated_delivery']),
        ),
    ]);
});
```

If a handler throws (e.g. `firstOrFail()` above on a nonexistent order), the turn doesn't fail — LaravelEasyAI's own `Tool::execute()` catches the exception and hands the model `{"error": "..."}` instead, so the agent can react conversationally ("I couldn't find that order") rather than the whole turn erroring out. Verified end-to-end through both `VoiceAgent::handleTurn()` and the real HTTP turn endpoint, not just assumed.

**RAG voice agent ("What is the admission policy?")** — no new API, just call `AI::rag()` from inside a tool or bake it into the system prompt per turn:

```php
Voice::registerAgent('school-info', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')->tools([
        AuthorizedTool::make(
            name: 'search_school_policies',
            description: 'Search the school knowledge base (admissions, fees, routine, policies)',
            parameters: ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
            ability: 'view-public-info', // define this Gate to always allow - it's public information
            handler: fn (array $args) => AI::rag()->source('school-kb')->search($args['query']),
        ),
    ]);
});
```

**Appointment/booking, with read vs. destructive tools distinguished**

```php
Voice::registerAgent('booking', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')
        ->systemPrompt('Before booking, always call check_availability first. Only call create_appointment after the user has explicitly confirmed the specific time.')
        ->tools([
            AuthorizedTool::make(
                name: 'check_availability',
                description: 'Check open appointment slots for a given date',
                parameters: ['type' => 'object', 'properties' => ['date' => ['type' => 'string']], 'required' => ['date']],
                ability: 'view-availability',
                handler: fn (array $args) => Appointment::availableSlots($args['date']),
                tier: AuthorizedTool::TIER_READ,
            ),
            AuthorizedTool::make(
                name: 'create_appointment',
                description: 'Book a confirmed appointment slot',
                parameters: ['type' => 'object', 'properties' => [
                    'date' => ['type' => 'string'], 'time' => ['type' => 'string'],
                ], 'required' => ['date', 'time']],
                ability: 'create-appointment',
                handler: fn (array $args) => Appointment::book(auth()->id(), $args['date'], $args['time']),
                tier: AuthorizedTool::TIER_WRITE,
            ),
        ]);
});
```

**School AI receptionist** — a single agent combining the RAG-info and booking patterns above, plus a couple more read-only tools (`check_attendance`, `get_class_routine`, `get_fee_status`), each gated by its own ability. No new capability needed; it's the same composition at a larger scale.

**Memory** — within one session, prior turns are already included as context (`contextTurns()`, default 10) — "My name is Murad" followed by "What's my name?" works today as long as both are in the same call. For the same fact to survive a *separate* call (the caller phoning back next week), opt an agent into the two memory tools:

```php
Voice::registerAgent('receptionist', function ($agent) {
    $agent->stt('openai')->tts('openai')->llm('openai')
        ->systemPrompt('If the caller shares their name or a preference, call remember_fact. If they ask you to recall something, call recall_fact first.')
        ->tools([
            RememberFactTool::make(),
            RecallFactTool::make(),
        ]);
});
```

This is a small, flat per-caller key-value store (`voice_memories`), not a general memory/retrieval system — no embeddings, no staleness handling, nothing is captured automatically. A session with no identity at all (no tenant, no user, no guest token) can't use it, since there'd be nothing to scope the fact to.

**Human handoff**

```php
// Inside a tool's handler, once the agent recognizes it can't help:
$agent->requestHandoff($session, 'Caller wants a refund - outside this agent\'s scope.');
```

```php
Event::listen(HandoffRequested::class, function ($event) {
    // Notify a human however your app already does - Slack, a support queue, email.
    Notification::route('slack', config('services.slack.support_channel'))
        ->notify(new VoiceHandoffRequested($event->session, $event->reason));
});
```

Once the human has actually taken over, call `$agent->completeHandoff($session, $reason)` to end the session with the reason recorded in its `metadata`.

**Tenant-scoped multi-agent SaaS**

```php
// config/voice.php (or .env-driven, same pattern as identity_resolver)
'tenant_resolver' => fn ($request) => $request->user()?->current_tenant_id,
```

Every session created through the HTTP API now carries `tenant_id`, and `VoiceSession::isOwnedBy()` enforces it on every subsequent request to that session - a 403 for a mismatched tenant, not just a mismatched user.

## Long recordings, after-call notes and voicemail (opt-in, v0.6)

**Any length:** `Voice::transcribeLong($path, ['language' => 'bn'], 'openai')` - providers with a size or length limit (OpenAI and Groq 25 MB, Google about 1 minute) get the audio in parts cut with ffmpeg (`VOICE_LONG_AUDIO_CHUNK_SECONDS`, default 600, at least 30; 48 kbit/s mono MP3), each with the last words of the part before as a hint, so names stay spelled the same. The result's `raw['parts']` gives each part's start and text, `raw['segments']` the timed segments moved to their place in the whole file. A recording shorter than one part, and `whisper_cpp`, go whole.

**After-call notes:** `VOICE_CALL_NOTES_ENABLED=true` - when a session with something the caller said ends, the AI writes notes into `$session->metadata['call_notes']` and fires `CallNotesReady`:

```php
['summary' => 'Internet down since morning; technician visits by 4 pm.', 'topic' => 'Outage',
 'sentiment' => 'negative', 'follow_up' => true, 'action_items' => ['Technician: visit by 4 pm'], 'generated_at' => '...']
```

It uses the agent's own LLM provider unless `VOICE_CALL_NOTES_PROVIDER` / `VOICE_CALL_NOTES_MODEL` say otherwise (local Ollama works), writes in the call's language (`VOICE_CALL_NOTES_LANGUAGE` to fix one), and runs as a queued job when your queue is not `sync` (`VOICE_CALL_NOTES_QUEUE_CONNECTION`, `VOICE_CALL_NOTES_QUEUE`). A failing AI never breaks the end of a call: the reason is saved in `metadata['call_notes_error']`. By hand: `Voice::callNotes($session)`. Very long calls are summarized first with LaravelEasyAI 2.24's `AI::summarize()` when installed.

**AI voicemail:** `VOICE_VOICEMAIL_ENABLED=true` (needs the phone setup above). In the dialplan, send callers nobody answers - or out-of-hours calls - to `[voice-voicemail]` (in `extensions_voice.conf`), which runs `AGI(voice-agent.agi,mode=voicemail,reason=no-answer)`: the caller hears `voicemail_intro_sound` (`vm-intro`; record your own for Bangla), a beep, speaks up to `voicemail_max_seconds` (120) until 5 s of quiet or `#`, and hears `voicemail_saved_sound`. A silent recording is not sent; a caller who hangs up mid-message still leaves what they said. The app saves it as an ended `phone` session (`metadata.voicemail = true`, the caller's number, `voicemail_audio_path`), writes it to text with `transcribeLong()` (`VOICE_VOICEMAIL_STT`, default your STT provider), adds call notes (`VOICE_VOICEMAIL_NOTES`, on) and fires `VoicemailReceived($session, $transcript, $notes)` - also when the text could not be made (`$transcript` null, `metadata.voicemail_error` says why), so no message is lost. Hook your ticket or alert there:

```php
Event::listen(VoicemailReceived::class, function ($e) {
    Ticket::create(['phone' => $e->session->metadata['caller'] ?? null,
        'body' => $e->transcript ?? 'Voicemail (no text) - listen to the recording', 'urgent' => $e->notes['follow_up'] ?? true]);
});
```

```
POST /voice/telephony/voicemail   multipart audio=<wav>, caller, call_id, agent, language, reason   -> 201 {"session_id", "status": "received"}
```

## Events

All fired through Laravel's `Event` facade, so queue a listener, broadcast or log as you like.

| Event | When |
|---|---|
| `SessionStarted`, `SessionEnded` | a session starts / ends (also when a limit ends it) |
| `SpeechTranscribed` | the caller's turn has its transcript |
| `ToolCallStarted`, `ToolCallCompleted` | around each tool call, with its `tier` |
| `ResponseChunkReceived` | each text delta (`streamResponses()`) |
| `SpeechChunkSynthesized` | each spoken piece (`speakInChunks()`) |
| `ResponseSynthesized` | the reply audio is stored |
| `TurnRecovered` | a stale turn was taken over by a retry |
| `HandoffRequested`, `HandoffCompleted` | human handoff |
| `VoiceError` | a stage (`stt`, `llm`, `tts`) failed |
| `CallNotesReady` | after-call notes are saved (v0.6) |
| `VoicemailReceived` | a caller left a voicemail, with its text and notes when they could be made (v0.6) |

## Usage and cost

```bash
php artisan voice:usage                    # last 30 days
php artisan voice:usage --by-agent --days=7
php artisan voice:usage --tenant=42 --json
```

In code, `Analytics\VoiceUsage::summary(VoiceUsage::query()->where('agent', 'receptionist'))` and `VoiceUsage::forSession($session)` return sessions, turns, failed turns, STT/TTS time, tokens, estimated cost and average reply latency. Token and cost totals add up **every** LLM call of a turn, including the steps of a tool-calling turn. `estimated_cost` stays `null` (never a made-up `0`) when no `ai.pricing` rate is set.

## Setup check (`voice:doctor`)

```bash
php artisan voice:doctor            # also pings each provider with a free, read-only request
php artisan voice:doctor --offline  # no network calls
```

It checks PHP, Guzzle, the tables, that audio goes to a private disk, the routes' auth, the queue settings and every provider in use (the defaults and those of your registered agents): key present, Azure region set, reachable, and whether its speech model is shut down or soon will be. Exit code 1 on problems, so it works in a deploy script. It changes nothing.

### OpenAI speech model shutdowns

OpenAI has announced it will shut down `tts-1`, `tts-1-hd` and `gpt-4o-mini-tts` on **2027-01-06** (no `/v1/audio/speech` replacement named yet) and `whisper-1` on **2027-02-26** (successor `gpt-transcribe`). This package still ships `tts-1` and `whisper-1` as the defaults because changing a default changes every install, and no drop-in replacement is confirmed. Before those dates, move to another provider (`VOICE_TTS_PROVIDER=azure`, `deepgram`, `elevenlabs`, `google` or `local`; `VOICE_STT_PROVIDER=groq`, `deepgram`, `google` or `local`). `voice:doctor` warns while you are on one of these models.

## Security & Trust

This package assumes it will run in front of real, paid, third-party APIs and handle personal (often biometric) voice data, in applications it doesn't control the tenancy model of. Concretely, as of this phase:

- **Fail-closed authorization.** `AuthorizedTool` never invokes its handler without a passing `Gate::allows()` check; an undecidable check (e.g. a guest caller against an ability closure that doesn't declare a nullable `$user` parameter) is denied, not allowed.
- **Fail-closed ownership.** `VoiceSession::isOwnedBy()` denies access to any session without a verifiable matching identity — there's no "no identity recorded, so allow" fallback.
- **Cost and abuse limits are on by default.** `VoiceAgent::limits()` bounds both turns-per-session and session duration, and actually ends the session once exceeded — a voice turn triggers billed STT, LLM, and TTS calls, so unbounded usage was never treated as a safe default.
- **No SSRF surface.** STT only ever reads a local file path you already control; there is no remote-URL ingestion anywhere in this package.
- **Size limits before network calls.** Both STT (file size) and TTS (text length) reject oversized input before making any outbound request.
- **Private storage by default.** Synthesized audio is written to `voice.storage.disk` (default `local`), never a public disk.
- **No invented tenancy, but real enforcement once you plug in a resolver.** `tenant_id`/`user_id`/`guest_token` are nullable, FK-less columns — the same posture LaravelEasyAI itself takes, because this package cannot assume your app's tenant model — but once `voice.routes.tenant_resolver` is set, it's actually checked on every request, not just stored.
- **Routes are opt-in and authenticated by default.** `voice.routes.enabled` defaults to `false`; once enabled, `auth` stays in the middleware list unless you explicitly set `VOICE_ROUTES_REQUIRE_AUTH=false`, and guest access needs a second, explicit flag (`voice.routes.allow_guest`) on top of that.
- **Errors are redacted before they reach the client.** A provider-side failure over HTTP returns a generic "temporarily unavailable" message and a 502 — the real exception is still logged server-side via `report()`, never echoed back.
- **Double-checked upload limits.** The HTTP layer validates file size/type before touching disk; the STT provider re-checks independently, so a bypassed or custom-built controller still can't push an oversized file through to a billed API call.
- **Concurrent turns for one session can't corrupt data or lose usage.** `handleTurn()` locks the session row (`lockForUpdate()`, released before any STT/LLM/TTS call — never held across network latency) while claiming the next turn sequence, backed by a `voice_turns(voice_session_id, sequence)` unique index; `estimated_cost` accumulates via an atomic database-level addition rather than a read-then-write, so two turns updating it around the same time can never silently overwrite each other's contribution.

If you find a security issue, please report it privately rather than as a public GitHub issue.

- **Empty audio is refused.** A 0-byte recording is rejected (422) before any provider call.

If you find a security issue, please report it privately (see [SECURITY.md](SECURITY.md)) rather than as a public GitHub issue.

## Not implemented yet

**Hosted telephony** (Twilio and the like) is not built - your own Asterisk is ([Phone calls](#phone-calls-through-your-own-pbx-opt-in)); FreeSWITCH needs its own script for the same HTTP API. **Streaming TTS while the LLM is still writing** is not built - `speakInChunks()` starts after the reply is complete. **A PHP-mediated realtime connection** (`Contracts\RealtimeVoiceProvider`/`RealtimeConnection`) remains design-stage only, since the browser-direct clients make it unnecessary for OpenAI and Deepgram. **Barge-in guarantees** depend on each realtime provider's own server side. Azure **speech-to-text** is not offered: its short-audio REST API takes only WAV/Ogg up to 60 s, which a browser's WebM recording does not fit.

## Testing

```bash
composer install
vendor/bin/phpunit
node --test tests/js/*.test.js     # the browser widget
python3 -m unittest discover -s tests/agi   # the Asterisk AGI script
```

Tests use `Http::fake()` against the real provider URL patterns - no live API calls are made. CI runs PHP 8.1-8.4 on Laravel 10-13, a MySQL 8 leg, the widget tests and the AGI script tests.

**Optional: live Deepgram STT integration test.** `tests/Feature/DeepgramSttIntegrationTest.php` calls the real Deepgram API with a small bundled audio fixture (`tests/Fixtures/sample-tone.wav`) to confirm the full audio → Deepgram → transcript round trip. It's skipped automatically (no failure, no key required) unless a real key is present:

```bash
DEEPGRAM_API_KEY=your-real-key vendor/bin/phpunit --filter DeepgramSttIntegrationTest
```

**Optional: live Deepgram TTS integration test.** `tests/Feature/DeepgramTtsIntegrationTest.php` calls the real Deepgram API with a short fixed string to confirm the full text → Deepgram → audio round trip (checks for non-empty binary audio and the expected content type, not exact bytes). Same opt-in gate, same key:

```bash
DEEPGRAM_API_KEY=your-real-key vendor/bin/phpunit --filter DeepgramTtsIntegrationTest
```

Never commit a real key — pass it as an inline env var, as above, or in an uncommitted `.env`/`phpunit.xml.local` used only for local runs.

## FAQ

**Can it speak and understand Bangla?** Yes. Understanding: OpenAI/Groq/local Whisper or Google (`bn-BD`). Speaking: Azure's `bn-BD` neural voices, Google's `bn-IN` voices or ElevenLabs' multilingual model. See [Bangla voice agent](#bangla-voice-agent).

**Can I run it without sending audio to the cloud?** Yes - point `local` at your own OpenAI-compatible speech server (faster-whisper for STT, Piper/Kokoro for TTS) and use Laravel Easy AI's Ollama driver for the LLM.

**Which LLMs work?** Every provider Laravel Easy AI supports: OpenAI, Anthropic Claude, Google Gemini, Groq, DeepSeek, Together AI, Ollama and any OpenAI-compatible endpoint.

**Does it need a queue?** No. Turns run in the request by default; the queue is opt-in.

**Can it answer phone calls?** Yes, through your own Asterisk PBX and a local number - see [Phone calls](#phone-calls-through-your-own-pbx-opt-in).

**Which versions?** PHP 8.1+, Laravel 10-13.

**License?** MIT.

## License

MIT. See [LICENSE](LICENSE).
