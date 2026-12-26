<?php

namespace EasyAI\LaravelVoice\Support;

use EasyAI\LaravelVoice\Contracts\SpeechToTextProvider;
use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Providers\Stt\WhisperCppSttProvider;

/**
 * Recordings of any length on any speech-to-text provider (Voice::transcribeLong()). A provider with a size or length
 * limit (OpenAI and Groq 25 MB, Google about 1 minute) gets the audio in parts cut with ffmpeg; each part gets the end
 * of the text before it as a hint, so names and words stay the same across parts. The parts' timed segments are moved
 * to their place in the whole recording. whisper.cpp takes any length, so it gets the file as it is.
 */
class LongAudioTranscriber
{
    public function __construct(protected SpeechToTextProvider $stt, protected array $config = [])
    {
    }

    /**
     * @param array{language?: string, prompt?: string, chunk_seconds?: int, context?: bool} $options
     */
    public function transcribe(string $path, array $options = []): TranscriptionResult
    {
        if (! is_file($path)) {
            throw new \InvalidArgumentException("Audio file not found: {$path}");
        }

        $chunk = max(30, (int) ($options['chunk_seconds'] ?? $this->config['chunk_seconds'] ?? 600));
        $sttOptions = array_intersect_key($options, array_flip(['language', 'prompt', 'model']));

        if ($this->stt instanceof WhisperCppSttProvider) {
            return $this->stt->transcribe($path, $sttOptions);
        }

        $duration = $this->duration($path);
        if ($duration !== null && $duration <= $chunk) {
            return $this->stt->transcribe($path, $sttOptions);
        }

        $work = sys_get_temp_dir().'/voice-long-'.bin2hex(random_bytes(6));
        @mkdir($work, 0700, true);

        try {
            [$code, , $err] = CommandRunner::run([
                $this->config['ffmpeg'] ?? 'ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-i', $path,
                '-ac', '1', '-ar', '16000', '-c:a', 'libmp3lame', '-b:a', '48k',
                '-f', 'segment', '-segment_time', (string) $chunk, '-reset_timestamps', '1', $work.'/part-%04d.mp3',
            ], (int) ($this->config['timeout'] ?? 900));
            $parts = glob($work.'/part-*.mp3') ?: [];
            sort($parts);
            if ($code !== 0 || $parts === []) {
                throw new ProviderException('transcribeLong: ffmpeg could not cut the audio: '.trim(mb_substr($err, -400)), 'ffmpeg', ['exit' => $code]);
            }

            $texts = [];
            $segments = [];
            $partsInfo = [];
            $language = null;
            $offset = 0.0;
            foreach ($parts as $i => $part) {
                $opts = $sttOptions;
                if (($options['context'] ?? true) && $texts !== []) {
                    // the last words before this part: keeps spelling of names the same
                    $opts['prompt'] = trim(($sttOptions['prompt'] ?? '').' '.mb_substr(end($texts), -200));
                }
                $result = $this->stt->transcribe($part, $opts);
                $length = $result->durationSeconds ?? $this->duration($part) ?? (float) $chunk;
                if (trim($result->text) !== '') {
                    $texts[] = trim($result->text);
                }
                foreach ((array) ($result->raw['segments'] ?? []) as $s) {
                    if (isset($s['start'], $s['end'], $s['text'])) {
                        $segments[] = ['start' => round($s['start'] + $offset, 2), 'end' => round($s['end'] + $offset, 2), 'text' => $s['text']];
                    }
                }
                $partsInfo[] = ['index' => $i, 'start' => round($offset, 2), 'seconds' => round($length, 2), 'text' => $result->text];
                $language ??= $result->language;
                $offset += $length;
            }

            return new TranscriptionResult(
                text: implode("\n", $texts),
                language: $language,
                durationSeconds: round($duration ?? $offset, 2),
                raw: ['parts' => $partsInfo, 'segments' => $segments],
            );
        } finally {
            foreach (glob($work.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($work);
        }
    }

    /** Seconds, from ffprobe; null when ffprobe is missing or cannot read the file. */
    public function duration(string $path): ?float
    {
        [$code, $out] = CommandRunner::run([
            $this->config['ffprobe'] ?? 'ffprobe', '-v', 'error', '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1', $path,
        ], 60);

        return $code === 0 && is_numeric(trim($out)) ? (float) trim($out) : null;
    }
}
