<?php

namespace EasyAI\LaravelVoice\Providers\Tts;

use EasyAI\LaravelVoice\Contracts\TextToSpeechProvider;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Support\AudioResult;
use Illuminate\Support\Facades\Http;

/**
 * Google Cloud Text-to-Speech (REST v1, API-key auth).
 *
 * Google's Bengali voices are listed under "bn-IN"; a plain "bn"
 * language is mapped through voice.tts.providers.google.language_aliases
 * (shipped as bn => bn-IN) so the call does not depend on Google
 * accepting a bare language code.
 */
class GoogleTtsProvider implements TextToSpeechProvider
{
    public function __construct(protected array $config)
    {
    }

    public function synthesize(string $text, array $options = []): AudioResult
    {
        $text = trim($text);

        if ($text === '') {
            throw new \InvalidArgumentException('Cannot synthesize empty text.');
        }

        // Google's limit is in BYTES (5000), not characters - Bangla text
        // is three bytes per letter in UTF-8, so a character count would
        // let a too-long request through to a guaranteed 400.
        $maxBytes = (int) ($this->config['max_input_bytes'] ?? 5000);

        if (strlen($text) > $maxBytes) {
            throw new \InvalidArgumentException("Text exceeds the maximum allowed length of {$maxBytes} bytes.");
        }

        if (trim((string) ($this->config['api_key'] ?? '')) === '') {
            throw new \InvalidArgumentException('Google Cloud API key is not configured. Set VOICE_GOOGLE_API_KEY or voice.tts.providers.google.api_key.');
        }

        $url = rtrim($this->config['url'] ?? 'https://texttospeech.googleapis.com/v1', '/').'/text:synthesize';
        $format = strtoupper((string) ($options['format'] ?? $this->config['format'] ?? 'MP3'));
        $voiceName = $options['voice'] ?? $this->config['voice'] ?? null;

        $voice = array_filter([
            'languageCode' => $this->languageCode($options, $voiceName),
            'name' => $voiceName ?: null,
        ]);

        try {
            $response = Http::timeout((int) ($this->config['timeout'] ?? 60))
                ->withHeaders(['X-Goog-Api-Key' => (string) $this->config['api_key']])
                ->retry((int) ($this->config['retries'] ?? 2), (int) ($this->config['retry_sleep_ms'] ?? 250))
                ->post($url, [
                    'input' => ['text' => $text],
                    'voice' => $voice,
                    'audioConfig' => array_filter([
                        'audioEncoding' => $format,
                        'speakingRate' => isset($options['speed']) ? (float) $options['speed'] : null,
                    ]),
                ]);

            if (! $response->successful()) {
                throw new ProviderException(
                    "google speech error: {$response->status()} - {$response->body()}",
                    'google',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            $binary = base64_decode((string) ($response->json('audioContent') ?? ''), true);

            if ($binary === false || $binary === '') {
                throw new ProviderException(
                    'google speech error: the response had no audioContent',
                    'google',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            return new AudioResult(
                binary: $binary,
                mimeType: self::mimeTypeForFormat($format),
                raw: ['voice' => $voice],
            );
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ConnectionException(
                "google speech connection failed: {$e->getMessage()}",
                'google',
                ['url' => $url],
                0,
                $e
            );
        }
    }

    protected function languageCode(array $options, ?string $voiceName): string
    {
        // A voice name starts with its own language ("bn-IN-Wavenet-A").
        if (is_string($voiceName) && preg_match('/^([a-z]{2,3}-[A-Z]{2})-/', $voiceName, $m)) {
            return $m[1];
        }

        $language = $options['language'] ?? $this->config['language'] ?? 'en-US';
        $aliases = (array) ($this->config['language_aliases'] ?? []);

        return (string) ($aliases[$language] ?? $aliases[strtolower((string) $language)] ?? $language);
    }

    private static function mimeTypeForFormat(string $format): string
    {
        return match ($format) {
            'MP3' => 'audio/mpeg',
            'LINEAR16' => 'audio/wav',
            'OGG_OPUS' => 'audio/ogg',
            'MULAW', 'ALAW' => 'audio/wav',
            default => 'application/octet-stream',
        };
    }
}
