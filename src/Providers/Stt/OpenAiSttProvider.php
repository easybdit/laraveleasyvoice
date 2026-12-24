<?php

namespace EasyAI\LaravelVoice\Providers\Stt;

use EasyAI\LaravelVoice\Contracts\SpeechToTextProvider;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Support\TranscriptionResult;
use Illuminate\Support\Facades\Http;

class OpenAiSttProvider implements SpeechToTextProvider
{
    public function __construct(protected array $config)
    {
    }

    public function transcribe(string $audioFilePath, array $options = []): TranscriptionResult
    {
        if (! is_file($audioFilePath)) {
            throw new \InvalidArgumentException("Audio file not found: {$audioFilePath}");
        }

        $maxSize = (int) ($this->config['max_file_size'] ?? 25 * 1024 * 1024);
        $size = filesize($audioFilePath);

        if ($size === false || $size > $maxSize) {
            throw new \InvalidArgumentException("Audio file exceeds the maximum allowed size of {$maxSize} bytes.");
        }
        // An empty upload (a recording that captured nothing) would
        // otherwise reach the provider - or, on Laravel 10, be dropped from
        // the multipart body - and come back as a confusing error.
        if ($size === 0) {
            throw new \InvalidArgumentException('Audio file is empty.');
        }

        $url = rtrim($this->config['url'] ?? '', '/').'/audio/transcriptions';

        try {
            $http = Http::timeout((int) ($this->config['timeout'] ?? 60));

            // A local OpenAI-compatible server often needs no key; an
            // empty "Bearer " header is then left out, not sent.
            if (trim((string) ($this->config['api_key'] ?? '')) !== '') {
                $http = $http->withToken((string) $this->config['api_key']);
            }

            $response = $http
                ->retry((int) ($this->config['retries'] ?? 2), (int) ($this->config['retry_sleep_ms'] ?? 250))
                ->attach('file', file_get_contents($audioFilePath), basename($audioFilePath))
                ->post($url, array_filter([
                    'model' => $options['model'] ?? $this->config['model'] ?? 'whisper-1',
                    // Whisper-style endpoints take ISO-639-1 only ("bn"),
                    // and reject a regional tag like "bn-BD" with a 400.
                    'language' => self::isoLanguage($options['language'] ?? null),
                    'prompt' => $options['prompt'] ?? null,
                    // verbose_json is the only response_format that returns
                    // 'duration' - without it TranscriptionResult's
                    // durationSeconds (and every usage/latency figure
                    // downstream that relies on it) would silently stay
                    // null forever. The 'text' field is present in both
                    // formats, so nothing else about parsing changes.
                    'response_format' => 'verbose_json',
                ], fn ($value) => $value !== null));

            if (! $response->successful()) {
                throw new ProviderException(
                    "openai transcribe error: {$response->status()} - {$response->body()}",
                    'openai',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            $data = $response->json() ?? [];

            return new TranscriptionResult(
                text: (string) ($data['text'] ?? ''),
                language: self::isoLanguage($options['language'] ?? null) ?? ($data['language'] ?? null),
                durationSeconds: isset($data['duration']) ? (float) $data['duration'] : null,
                raw: $data,
            );
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ConnectionException(
                "openai transcribe connection failed: {$e->getMessage()}",
                'openai',
                ['url' => $url],
                0,
                $e
            );
        }
    }

    /**
     * "bn-BD" -> "bn"; "bn" and null stay as they are.
     */
    public static function isoLanguage(?string $language): ?string
    {
        if ($language === null || trim($language) === '') {
            return null;
        }

        return strtolower(preg_split('/[-_]/', trim($language))[0]);
    }
}
