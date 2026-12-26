<?php

namespace EasyAI\LaravelVoice\Console;

use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Managers\SpeechToTextManager;
use EasyAI\LaravelVoice\Managers\TextToSpeechManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * `php artisan voice:doctor` - checks the voice setup and says, in plain
 * words, what to fix: missing keys, providers that can't be reached,
 * speech models that are shut down or soon will be, missing tables, a
 * public audio disk, open routes. Changes nothing. Exit code 1 when
 * something is broken, so it also works as a deploy check.
 */
class DoctorCommand extends Command
{
    protected $signature = 'voice:doctor
        {--offline : Skip the live provider checks (no network calls)}';

    protected $description = 'Check the voice setup and explain how to fix any problem';

    /**
     * Speech models with an announced shutdown, per provider TYPE:
     * model => [date, replacement or null]. Kept in step with
     * easybdit/laraveleasyai's ModelLifecycle (used too when installed).
     */
    public const SHUTDOWNS = [
        'openai' => [
            'tts-1' => ['2027-01-06', null],
            'tts-1-hd' => ['2027-01-06', null],
            'gpt-4o-mini-tts' => ['2027-01-06', null],
            'whisper-1' => ['2027-02-26', 'gpt-transcribe'],
        ],
    ];

    private int $errors = 0;

    private int $warnings = 0;

    public function handle(): int
    {
        $this->line('');
        $this->line('<options=bold>Laravel Easy Voice - setup check</>');

        $this->checkEnvironment();
        $this->checkDatabase();
        $this->checkStorage();
        $this->checkRoutes();
        $this->checkQueue();
        $this->checkTelephony();
        $this->checkProviders();

        $this->line('');
        if ($this->errors === 0 && $this->warnings === 0) {
            $this->info('All good.');
        } else {
            $this->line(sprintf('<options=bold>%d problem(s), %d warning(s).</>', $this->errors, $this->warnings));
        }

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function checkEnvironment(): void
    {
        $this->section('Environment');

        version_compare(PHP_VERSION, '8.1.0', '>=')
            ? $this->good('PHP '.PHP_VERSION)
            : $this->problem('PHP '.PHP_VERSION.' is too old', 'Laravel Easy Voice needs PHP 8.1 or newer.');

        class_exists(\GuzzleHttp\Client::class)
            ? $this->good('Guzzle HTTP client installed')
            : $this->problem('Guzzle is not installed - every provider call will fail', 'Run: composer require guzzlehttp/guzzle');

        $version = null;
        if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('easybdit/laraveleasyai')) {
            $version = \Composer\InstalledVersions::getPrettyVersion('easybdit/laraveleasyai');
        }
        $this->good('easybdit/laraveleasyai '.($version ?? 'installed'));
    }

    private function checkDatabase(): void
    {
        $this->section('Database');

        try {
            $missing = array_values(array_filter(['voice_sessions', 'voice_turns', 'voice_memories'], fn ($t) => ! Schema::hasTable($t)));
            $hasKey = Schema::hasTable('voice_turns') && Schema::hasColumn('voice_turns', 'idempotency_key');
        } catch (\Throwable $e) {
            $this->problem('Could not reach the database', $e->getMessage());

            return;
        }

        if ($missing !== []) {
            $this->problem('Missing tables: '.implode(', ', $missing), 'Run: php artisan migrate');

            return;
        }

        $hasKey
            ? $this->good('Voice tables are migrated')
            : $this->problem('voice_turns has no idempotency_key column (an older migration set)', 'Run: php artisan migrate');
    }

    private function checkStorage(): void
    {
        $this->section('Audio storage');

        $disk = (string) config('voice.storage.disk', 'local');
        $config = config("filesystems.disks.{$disk}");

        if (! is_array($config)) {
            $this->problem("Disk [{$disk}] is not defined", 'Set VOICE_STORAGE_DISK to a disk in config/filesystems.php.');

            return;
        }

        $root = isset($config['root']) ? realpath((string) $config['root']) ?: (string) $config['root'] : null;
        $public = $disk === 'public'
            || ($config['visibility'] ?? null) === 'public'
            || ($root !== null && str_starts_with($root, rtrim(public_path(), '/')));

        $public
            ? $this->caution("Disk [{$disk}] is public - recorded speech could be downloaded by anyone with the path", 'Use a private disk (the default "local").')
            : $this->good("Audio goes to the private disk [{$disk}]");
    }

    private function checkRoutes(): void
    {
        $this->section('HTTP routes');

        if (! config('voice.routes.enabled', false)) {
            $this->good('Turn API is off (VOICE_ROUTES_ENABLED=false)');
        } else {
            $middleware = (array) config('voice.routes.middleware', []);
            $hasAuth = (bool) array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'auth'));

            if ($hasAuth) {
                $this->good('Turn API is on, behind '.implode(', ', array_filter($middleware, 'is_string')));
            } elseif (config('voice.routes.allow_guest', false)) {
                $this->caution('Turn API is open to guests - every turn is a billed STT/LLM/TTS call', 'Keep the throttle ('.config('voice.routes.throttle').') and agent limits() tight.');
            } else {
                $this->caution('Turn API has no auth middleware and guests are not allowed, so every request is refused', 'Add "auth" back, or set VOICE_ROUTES_ALLOW_GUEST=true on purpose.');
            }
        }

        config('voice.realtime.enabled', false)
            ? $this->good('Realtime token route is on')
            : $this->good('Realtime token route is off');
    }

    private function checkQueue(): void
    {
        if (! config('voice.queue.enabled', false)) {
            return;
        }

        $this->section('Queued turns');

        $connection = config('voice.queue.connection') ?: config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");

        $driver === 'sync'
            ? $this->caution("Queue connection [{$connection}] is sync - async turns run inside the request", 'Use database/redis and run php artisan queue:work.')
            : $this->good("Async turns go to [{$connection}]".($driver ? " ({$driver})" : ''));

        $timeout = (int) config('voice.queue.timeout', 280);
        $stale = (int) config('voice.turn_recovery.stale_after_seconds', 300);

        if ($stale < $timeout) {
            $this->caution("voice.turn_recovery.stale_after_seconds ({$stale}) is below the job timeout ({$timeout})", 'A retry could take over a turn that is still running. Set VOICE_TURN_STALE_AFTER_SECONDS above the job timeout.');
        }
    }

    private function checkTelephony(): void
    {
        if (! config('voice.telephony.enabled', false)) {
            return;
        }

        $this->section('Phone calls (PBX)');

        $token = (string) config('voice.telephony.token', '');

        if ($token === '') {
            $this->problem('VOICE_TELEPHONY_TOKEN is empty - every PBX request is refused', 'Set a long random token, and the same value in the PBX\'s voice-agent.conf.');
        } elseif (strlen($token) < 24) {
            $this->caution('VOICE_TELEPHONY_TOKEN is short ('.strlen($token).' characters)', 'Use at least 32 random characters.');
        } else {
            $this->good('PBX token set');
        }

        trim((string) config('voice.telephony.allowed_ips', '')) !== ''
            ? $this->good('PBX IP allow-list: '.config('voice.telephony.allowed_ips'))
            : $this->caution('No PBX IP allow-list - anyone with the token can place turns', 'Set VOICE_TELEPHONY_ALLOWED_IPS to your PBX address.');

        $agent = config('voice.telephony.agent');
        if (is_string($agent) && $agent !== '' && ! in_array($agent, Voice::registeredAgents(), true)) {
            $this->problem("VOICE_TELEPHONY_AGENT [{$agent}] is not a registered agent", 'Register it with Voice::registerAgent() in a service provider.');
        }

        if (config('voice.voicemail.enabled', false)) {
            $this->hasProgram((string) config('voice.long_audio.ffmpeg', 'ffmpeg'))
                ? $this->good('Voicemail on')
                : $this->caution('Voicemail on, but ffmpeg is not found - long messages cannot be cut for the speech provider', 'Install ffmpeg, or set VOICE_FFMPEG_BIN.');
        }
    }

    /** A program name on PATH, or a path to an executable file. */
    private function hasProgram(string $program): bool
    {
        if (str_contains($program, '/')) {
            return is_file($program) && is_executable($program);
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir.'/'.$program) && is_executable($dir.'/'.$program)) {
                return true;
            }
        }

        return false;
    }

    private function checkProviders(): void
    {
        $this->section('Speech providers');

        $inUse = ['stt' => [(string) config('voice.stt.default', 'openai') => 'default'], 'tts' => [(string) config('voice.tts.default', 'openai') => 'default']];

        foreach (Voice::registeredAgents() as $name) {
            try {
                $agent = Voice::agent($name);
            } catch (\Throwable $e) {
                $this->problem("Agent [{$name}] fails to build", $e->getMessage());

                continue;
            }
            foreach (['stt' => $agent->sttDriverName(), 'tts' => $agent->ttsDriverName()] as $kind => $driver) {
                if ($driver !== null) {
                    $inUse[$kind][$driver] ??= "agent {$name}";
                }
            }
        }

        foreach ($inUse as $kind => $drivers) {
            foreach ($drivers as $driver => $why) {
                $this->checkProvider($kind, (string) $driver, $why);
            }
        }
    }

    private function checkProvider(string $kind, string $name, string $why): void
    {
        $label = strtoupper($kind)." [{$name}] ({$why})";
        $config = config("voice.{$kind}.providers.{$name}");
        $classes = $kind === 'stt' ? SpeechToTextManager::DRIVERS : TextToSpeechManager::DRIVERS;

        if (! is_array($config)) {
            $this->problem("{$label}: not configured", "Add voice.{$kind}.providers.{$name} to config/voice.php.");

            return;
        }

        $type = (string) ($config['driver'] ?? $name);

        if (! isset($classes[$type])) {
            $this->caution("{$label}: custom driver [{$type}], not checked");

            return;
        }

        if ($type === 'whisper_cpp') {
            $model = (string) ($config['model'] ?? '');
            $binary = (string) ($config['binary'] ?? 'whisper-cli');
            if ($model === '' || ! is_file($model)) {
                $this->problem("{$label}: model file not found ({$model})", 'Set VOICE_WHISPER_CPP_MODEL to a ggml model file, e.g. ggml-large-v3-turbo-q5_0.bin.');
            } elseif (! $this->hasProgram($binary) || ! $this->hasProgram((string) ($config['ffmpeg'] ?? 'ffmpeg'))) {
                $this->problem("{$label}: {$binary} or ffmpeg not found", 'Build whisper.cpp (whisper-cli) and install ffmpeg, or set VOICE_WHISPER_CPP_BIN / VOICE_FFMPEG_BIN.');
            } else {
                $this->good("{$label}: ".basename($model).' on this server');
            }

            return;
        }

        $needsKey = ! ($type === 'openai' && $this->isLocal((string) ($config['url'] ?? '')));
        $key = trim((string) ($config['api_key'] ?? ''));

        if ($needsKey && $key === '') {
            $this->problem("{$label}: no API key", 'Set the key for this provider in .env (see config/voice.php).');

            return;
        }

        if ($type === 'azure' && trim((string) ($config['region'] ?? '')) === '' && trim((string) ($config['url'] ?? '')) === '') {
            $this->problem("{$label}: no region", 'Set VOICE_AZURE_SPEECH_REGION, e.g. southeastasia.');

            return;
        }

        $model = $config['model'] ?? null;
        $isRealOpenAi = $type === 'openai' && str_contains((string) ($config['url'] ?? 'api.openai.com'), 'api.openai.com');
        if ($isRealOpenAi && ($shutdown = $this->shutdown('openai', is_string($model) ? $model : null)) !== null) {
            [$date, $replacement] = $shutdown;
            $retired = $date <= now()->format('Y-m-d');
            $fix = $replacement
                ? "Switch to {$replacement} (check its request shape first), or another provider."
                : 'OpenAI has named no replacement yet - switch this provider (Deepgram, ElevenLabs, Azure, Google, local).';
            $retired
                ? $this->problem("{$label}: model {$model} was shut down on {$date}", $fix)
                : $this->caution("{$label}: model {$model} shuts down on {$date}", $fix);
        }

        if ($this->option('offline')) {
            $this->good("{$label}: key set");

            return;
        }

        [$ok, $detail] = $this->ping($kind, $type, $config);

        $ok
            ? $this->good("{$label}: reachable")
            : $this->problem("{$label}: {$detail}", 'Check the key, URL and network; run with --offline to skip this check.');
    }

    /**
     * @return array{0: string, 1: ?string}|null
     */
    private function shutdown(string $provider, ?string $model): ?array
    {
        if ($model === null || $model === '') {
            return null;
        }

        if (class_exists(\EasyAI\LaravelAI\Support\ModelLifecycle::class)) {
            $upstream = \EasyAI\LaravelAI\Support\ModelLifecycle::check($provider, $model);
            if ($upstream !== null) {
                return [$upstream['date'], $upstream['replacement']];
            }
        }

        return self::SHUTDOWNS[$provider][$model] ?? null;
    }

    private function isLocal(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && (in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_starts_with($host, '10.') || str_starts_with($host, '192.168.') || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host));
    }

    /**
     * One free, read-only request per provider: a list of models,
     * voices or projects. Never a billed transcription or synthesis.
     *
     * @return array{0: bool, 1: string}
     */
    private function ping(string $kind, string $type, array $config): array
    {
        $key = (string) ($config['api_key'] ?? '');
        $url = rtrim((string) ($config['url'] ?? ''), '/');

        try {
            $response = match ($type) {
                'openai' => ($key !== '' ? Http::withToken($key) : Http::withHeaders([]))->timeout(10)->get(($url ?: 'https://api.openai.com/v1').'/models'),
                'deepgram' => Http::withHeaders(['Authorization' => 'Token '.$key])->timeout(10)->get(($url ?: 'https://api.deepgram.com/v1').'/projects'),
                'elevenlabs' => Http::withHeaders(['xi-api-key' => $key])->timeout(10)->get(($url ?: 'https://api.elevenlabs.io/v1').'/voices'),
                'azure' => Http::withHeaders(['Ocp-Apim-Subscription-Key' => $key])->timeout(10)
                    ->get($url !== '' ? preg_replace('#/cognitiveservices/v1$#', '/cognitiveservices/voices/list', $url) : 'https://'.$config['region'].'.tts.speech.microsoft.com/cognitiveservices/voices/list'),
                'google' => $kind === 'tts'
                    ? Http::withHeaders(['X-Goog-Api-Key' => $key])->timeout(10)->get(($url ?: 'https://texttospeech.googleapis.com/v1').'/voices', ['languageCode' => 'en-US'])
                    : null,
                default => null,
            };
        } catch (\Throwable $e) {
            return [false, 'cannot be reached ('.class_basename($e).')'];
        }

        if ($response === null) {
            // Google STT has no free read-only endpoint: only the key is checked.
            return [true, 'key set'];
        }

        if ($response->successful()) {
            return [true, 'ok'];
        }

        return [false, match ($response->status()) {
            401, 403 => "the key was refused (HTTP {$response->status()})",
            404 => 'the URL looks wrong (HTTP 404)',
            default => "answered HTTP {$response->status()}",
        }];
    }

    private function section(string $title): void
    {
        $this->line('');
        $this->line("<fg=cyan>{$title}</>");
    }

    private function good(string $message): void
    {
        $this->line("  <fg=green>✓</> {$message}");
    }

    private function caution(string $message, ?string $fix = null): void
    {
        $this->warnings++;
        $this->line("  <fg=yellow>!</> {$message}");
        if ($fix) {
            $this->line("    → {$fix}");
        }
    }

    private function problem(string $message, ?string $fix = null): void
    {
        $this->errors++;
        $this->line("  <fg=red>✗</> {$message}");
        if ($fix) {
            $this->line("    → {$fix}");
        }
    }
}
