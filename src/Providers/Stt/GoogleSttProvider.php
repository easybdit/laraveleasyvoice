<?php

namespace EasyAI\LaravelVoice\Providers\Stt;

use EasyAI\LaravelVoice\Contracts\SpeechToTextProvider;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Support\TranscriptionResult;
use Illuminate\Support\Facades\Http;

/**
 * Google Cloud Speech-to-Text (REST v1 speech:recognize, API-key auth).
 *
 * This is Google's synchronous endpoint: about one minute of audio and
 * 10 MB per request at most, which fits one spoken voice turn. The audio
 * encoding is taken from the file extension; .m4a/.aac are not accepted
 * by Google and are rejected here before any network call.
 */
class GoogleSttProvider implements SpeechToTextProvider
{
    /** File extension => Google RecognitionConfig.encoding */
    private const ENCODINGS = [
        'wav' => 'LINEAR16',
        'flac' => 'FLAC',
        'webm' => 'WEBM_OPUS',
        'ogg' => 'OGG_OPUS',
        'opus' => 'OGG_OPUS',
        'mp3' => 'MP3',
        'mpga' => 'MP3',
    ];

    public function __construct(protected array $config)
    {
    }

    public function transcribe(string $audioFilePath, array $options = []): TranscriptionResult
    {
        if (! is_file($audioFilePath)) {
            throw new \InvalidArgumentException("Audio file not found: {$audioFilePath}");
        }

        $maxSize = (int) ($this->config['max_file_size'] ?? 10 * 1024 * 1024);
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

        $extension = strtolower(pathinfo($audioFilePath, PATHINFO_EXTENSION));
        $encoding = $options['encoding'] ?? self::ENCODINGS[$extension] ?? null;

        if ($encoding === null) {
            throw new \InvalidArgumentException("Google Speech-to-Text cannot read .{$extension} audio. Send wav, flac, webm, ogg or mp3.");
        }

        if (trim((string) ($this->config['api_key'] ?? '')) === '') {
            throw new \InvalidArgumentException('Google Cloud API key is not configured. Set VOICE_GOOGLE_API_KEY or voice.stt.providers.google.api_key.');
        }

        $languageCode = $this->languageCode($options['language'] ?? null);

        // Google needs the rate for Opus (it reads WAV/FLAC/MP3 from the
        // file header); browsers record Opus at 48 kHz.
        $sampleRate = in_array($encoding, ['WEBM_OPUS', 'OGG_OPUS'], true)
            ? (int) ($options['sample_rate'] ?? $this->config['sample_rate'] ?? 48000)
            : (isset($options['sample_rate']) ? (int) $options['sample_rate'] : null);

        $url = rtrim($this->config['url'] ?? 'https://speech.googleapis.com/v1', '/').'/speech:recognize';

        try {
            $response = Http::timeout((int) ($this->config['timeout'] ?? 60))
                ->withHeaders(['X-Goog-Api-Key' => (string) $this->config['api_key']])
                ->retry((int) ($this->config['retries'] ?? 2), (int) ($this->config['retry_sleep_ms'] ?? 250))
                ->post($url, [
                    'config' => array_filter([
                        'encoding' => $encoding,
                        'sampleRateHertz' => $sampleRate,
                        'languageCode' => $languageCode,
                        'model' => $options['model'] ?? $this->config['model'] ?? null,
                        'enableAutomaticPunctuation' => true,
                    ], fn ($value) => $value !== null),
                    'audio' => ['content' => base64_encode((string) file_get_contents($audioFilePath))],
                ]);

            if (! $response->successful()) {
                throw new ProviderException(
                    "google transcribe error: {$response->status()} - {$response->body()}",
                    'google',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            $data = $response->json() ?? [];

            if (! is_array($data)) {
                throw new ProviderException('google transcribe error: the response was not JSON', 'google', ['status' => $response->status()], $response->status());
            }

            $texts = [];
            $detected = null;
            foreach ((array) ($data['results'] ?? []) as $result) {
                $alternative = $result['alternatives'][0]['transcript'] ?? null;
                if (is_string($alternative) && trim($alternative) !== '') {
                    $texts[] = trim($alternative);
                }
                $detected ??= $result['languageCode'] ?? null;
            }

            // totalBilledTime is a duration string such as "4.5s". It is
            // what Google bills, so it is what the usage counters record.
            $duration = null;
            if (isset($data['totalBilledTime']) && preg_match('/^([\d.]+)s$/', (string) $data['totalBilledTime'], $m)) {
                $duration = (float) $m[1];
            }

            return new TranscriptionResult(
                text: implode(' ', $texts),
                language: $detected ?? $languageCode,
                durationSeconds: $duration,
                raw: $data,
            );
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ConnectionException(
                "google transcribe connection failed: {$e->getMessage()}",
                'google',
                ['url' => $url],
                0,
                $e
            );
        }
    }

    protected function languageCode(?string $language): string
    {
        $language = $language ?: ($this->config['language'] ?? 'en-US');
        $aliases = (array) ($this->config['language_aliases'] ?? []);

        return (string) ($aliases[$language] ?? $aliases[strtolower($language)] ?? $language);
    }
}
