<?php

namespace EasyAI\LaravelVoice\Providers\Tts;

use EasyAI\LaravelVoice\Contracts\TextToSpeechProvider;
use EasyAI\LaravelVoice\Exceptions\ConnectionException;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Support\AudioResult;
use Illuminate\Support\Facades\Http;

/**
 * Azure AI Speech text-to-speech (REST, SSML in, audio out).
 *
 * Azure has Bangladeshi Bangla neural voices (bn-BD-NabanitaNeural,
 * bn-BD-PradeepNeural), which is why this provider exists. The voice is
 * picked in this order: the "voice" option, the configured voice for
 * the call's language (voice.tts.providers.azure.voices), then the
 * configured default voice.
 */
class AzureTtsProvider implements TextToSpeechProvider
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

        $maxLength = (int) ($this->config['max_input_length'] ?? 5000);

        if (mb_strlen($text) > $maxLength) {
            throw new \InvalidArgumentException("Text exceeds the maximum allowed length of {$maxLength} characters.");
        }

        if (trim((string) ($this->config['api_key'] ?? '')) === '') {
            throw new \InvalidArgumentException('Azure Speech key is not configured. Set VOICE_AZURE_SPEECH_KEY or voice.tts.providers.azure.api_key.');
        }

        $url = $this->endpoint();
        $voice = $this->voiceFor($options);
        $format = $options['format'] ?? $this->config['format'] ?? 'audio-24khz-48kbitrate-mono-mp3';

        try {
            $response = Http::timeout((int) ($this->config['timeout'] ?? 60))
                ->withHeaders([
                    'Ocp-Apim-Subscription-Key' => (string) $this->config['api_key'],
                    'X-Microsoft-OutputFormat' => $format,
                    'User-Agent' => 'laraveleasyvoice',
                ])
                ->retry((int) ($this->config['retries'] ?? 2), (int) ($this->config['retry_sleep_ms'] ?? 250))
                ->withBody(self::ssml($text, $voice), 'application/ssml+xml')
                ->post($url);

            if (! $response->successful()) {
                throw new ProviderException(
                    "azure speech error: {$response->status()} - {$response->body()}",
                    'azure',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            $binary = $response->body();

            if ($binary === '') {
                throw new ProviderException(
                    'azure speech error: received an empty audio response',
                    'azure',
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
                "azure speech connection failed: {$e->getMessage()}",
                'azure',
                ['url' => $url],
                0,
                $e
            );
        }
    }

    protected function endpoint(): string
    {
        $url = trim((string) ($this->config['url'] ?? ''));

        if ($url !== '') {
            return rtrim($url, '/');
        }

        $region = trim((string) ($this->config['region'] ?? ''));

        if ($region === '') {
            throw new \InvalidArgumentException('Azure Speech region is not configured. Set VOICE_AZURE_SPEECH_REGION (e.g. southeastasia) or voice.tts.providers.azure.url.');
        }

        return "https://{$region}.tts.speech.microsoft.com/cognitiveservices/v1";
    }

    protected function voiceFor(array $options): string
    {
        if (! empty($options['voice'])) {
            return (string) $options['voice'];
        }

        $voices = (array) ($this->config['voices'] ?? []);
        $language = $options['language'] ?? null;

        if (is_string($language) && $language !== '') {
            foreach ([$language, strtolower($language), strtolower(preg_split('/[-_]/', $language)[0])] as $key) {
                if (! empty($voices[$key])) {
                    return (string) $voices[$key];
                }
            }
        }

        return (string) ($this->config['voice'] ?? 'en-US-JennyNeural');
    }

    /**
     * A neural voice name starts with its locale: "bn-BD-NabanitaNeural"
     * speaks "bn-BD". The text is XML-escaped, so a reply containing
     * "<" or "&" cannot break (or inject into) the SSML document.
     */
    public static function ssml(string $text, string $voice): string
    {
        $parts = explode('-', $voice);
        $locale = count($parts) >= 2 ? $parts[0].'-'.$parts[1] : 'en-US';
        $esc = fn (string $value) => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<speak version='1.0' xml:lang='{$esc($locale)}'><voice name='{$esc($voice)}'>{$esc($text)}</voice></speak>";
    }

    private static function mimeTypeForFormat(string $format): string
    {
        return match (true) {
            str_contains($format, 'mp3') => 'audio/mpeg',
            str_starts_with($format, 'riff-') => 'audio/wav',
            str_starts_with($format, 'ogg-') => 'audio/ogg',
            str_starts_with($format, 'webm-') => 'audio/webm',
            str_starts_with($format, 'raw-') => 'audio/pcm',
            default => 'application/octet-stream',
        };
    }
}
