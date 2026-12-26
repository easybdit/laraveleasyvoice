<?php

namespace EasyAI\LaravelVoice\Providers\Stt;

use EasyAI\LaravelVoice\Contracts\SpeechToTextProvider;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Support\CommandRunner;
use EasyAI\LaravelVoice\Support\TranscriptionResult;

/**
 * Speech-to-text on your own server with whisper.cpp (https://github.com/ggml-org/whisper.cpp): no API key, no audio
 * leaves the machine, any length. The audio is turned into 16 kHz mono WAV with ffmpeg, then whisper-cli writes
 * JSON with timed segments, which come back in raw['segments'] as [start, end, text] (seconds).
 */
class WhisperCppSttProvider implements SpeechToTextProvider
{
    public function __construct(protected array $config)
    {
    }

    public function transcribe(string $audioFilePath, array $options = []): TranscriptionResult
    {
        if (! is_file($audioFilePath)) {
            throw new \InvalidArgumentException("Audio file not found: {$audioFilePath}");
        }
        $maxSize = (int) ($this->config['max_file_size'] ?? 500 * 1024 * 1024);
        $size = filesize($audioFilePath);
        if ($size === false || $size > $maxSize) {
            throw new \InvalidArgumentException("Audio file exceeds the maximum allowed size of {$maxSize} bytes.");
        }
        if ($size === 0) {
            throw new \InvalidArgumentException('Audio file is empty.');
        }

        $binary = (string) ($this->config['binary'] ?? 'whisper-cli');
        $model = (string) ($options['model'] ?? $this->config['model'] ?? '');
        if ($model === '' || ! is_file($model)) {
            throw new ProviderException(
                "whisper_cpp: model file not found ({$model}). Set VOICE_WHISPER_CPP_MODEL to a ggml model, e.g. ggml-large-v3-turbo-q5_0.bin.",
                'whisper_cpp'
            );
        }

        $timeout = (int) ($this->config['timeout'] ?? 1800);
        $work = sys_get_temp_dir().'/voice-whisper-'.bin2hex(random_bytes(6));
        @mkdir($work, 0700, true);

        try {
            $wav = $work.'/audio.wav';
            [$code, , $err] = CommandRunner::run([
                $this->config['ffmpeg'] ?? 'ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-i', $audioFilePath,
                '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav,
            ], $timeout);
            if ($code !== 0 || ! is_file($wav)) {
                throw new ProviderException('whisper_cpp: ffmpeg could not read the audio: '.self::tail($err), 'whisper_cpp', ['exit' => $code]);
            }

            $language = OpenAiSttProvider::isoLanguage($options['language'] ?? $this->config['language'] ?? null) ?? 'auto';
            $command = [
                $binary, '-m', $model, '-f', $wav, '-l', $language,
                '-t', (int) ($this->config['threads'] ?? 4),
                '-bs', (int) ($this->config['beam_size'] ?? 5),
                '-oj', '-of', $work.'/out', '-np',
            ];
            $vad = (string) ($this->config['vad_model'] ?? '');
            if ($vad !== '' && is_file($vad)) {
                array_push($command, '--vad', '-vm', $vad);
            }
            if (! empty($options['prompt'])) {
                array_push($command, '--prompt', (string) $options['prompt']);
            }
            foreach ((array) ($this->config['extra_args'] ?? []) as $arg) {
                $command[] = (string) $arg;
            }

            [$code, , $err] = CommandRunner::run($command, $timeout);
            $json = @file_get_contents($work.'/out.json');
            if ($code !== 0 || $json === false) {
                throw new ProviderException('whisper_cpp: transcription failed: '.self::tail($err), 'whisper_cpp', ['exit' => $code]);
            }

            // whisper.cpp may cut a multi-byte letter (Bangla, Hindi) at a segment edge
            $data = json_decode(mb_convert_encoding($json, 'UTF-8', 'UTF-8'), true) ?: [];
            $segments = [];
            foreach ((array) ($data['transcription'] ?? []) as $s) {
                $text = trim((string) ($s['text'] ?? ''));
                if ($text !== '') {
                    $segments[] = [
                        'start' => round(((int) ($s['offsets']['from'] ?? 0)) / 1000, 2),
                        'end' => round(((int) ($s['offsets']['to'] ?? 0)) / 1000, 2),
                        'text' => $text,
                    ];
                }
            }
            $detected = $data['result']['language'] ?? null;

            return new TranscriptionResult(
                text: trim(implode(' ', array_column($segments, 'text'))),
                language: $language !== 'auto' ? $language : (is_string($detected) ? $detected : null),
                durationSeconds: $segments !== [] ? (float) end($segments)['end'] : null,
                raw: ['segments' => $segments, 'model' => basename($model)],
            );
        } finally {
            foreach (glob($work.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($work);
        }
    }

    private static function tail(string $text): string
    {
        return trim(mb_substr(trim($text), -500)) ?: 'no details';
    }
}
