<?php

namespace EasyAI\LaravelVoice\Support;

/**
 * Splits a reply into pieces small enough for one TTS request, on
 * sentence ends first (". ! ?" and the Bangla/Devanagari danda "।" "॥"),
 * then on spaces, and only cuts inside a word when a single word is
 * longer than the limit. Lengths are counted in characters (mb_strlen).
 */
final class SpeechChunker
{
    /**
     * @return string[] non-empty pieces, in order
     */
    public static function split(string $text, int $maxChars): array
    {
        $maxChars = max(1, $maxChars);
        $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? $text);

        if ($text === '') {
            return [];
        }

        if (mb_strlen($text) <= $maxChars) {
            return [$text];
        }

        $sentences = preg_split('/(?<=[.!?।॥])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];

        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }

            foreach (self::fitSentence($sentence, $maxChars) as $piece) {
                $candidate = $current === '' ? $piece : $current.' '.$piece;

                if (mb_strlen($candidate) <= $maxChars) {
                    $current = $candidate;

                    continue;
                }

                if ($current !== '') {
                    $chunks[] = $current;
                }
                $current = $piece;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @return string[] pieces of one sentence, each at most $maxChars
     */
    private static function fitSentence(string $sentence, int $maxChars): array
    {
        if (mb_strlen($sentence) <= $maxChars) {
            return [$sentence];
        }

        $pieces = [];
        $current = '';

        foreach (preg_split('/\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            while (mb_strlen($word) > $maxChars) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }
                $pieces[] = mb_substr($word, 0, $maxChars);
                $word = mb_substr($word, $maxChars);
            }

            $candidate = $current === '' ? $word : $current.' '.$word;

            if (mb_strlen($candidate) <= $maxChars) {
                $current = $candidate;
            } else {
                $pieces[] = $current;
                $current = $word;
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * Whether audio of this mime type can be joined by putting the files
     * one after another (MP3/AAC frames, raw PCM, mu-law), or as WAV by
     * merging the data chunks. Containers like Ogg/WebM cannot.
     */
    public static function canJoin(string $mimeType): bool
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0]));

        return in_array($mime, ['audio/mpeg', 'audio/mp3', 'audio/aac', 'audio/pcm', 'audio/l16', 'audio/basic', 'audio/wav', 'audio/wave', 'audio/x-wav'], true);
    }

    /**
     * Joins audio pieces of one mime type into one file.
     *
     * @param  AudioResult[]  $pieces
     */
    public static function join(array $pieces): AudioResult
    {
        if (count($pieces) === 1) {
            return $pieces[0];
        }

        $mime = $pieces[0]->mimeType;
        $isWav = in_array(strtolower(trim(explode(';', $mime)[0])), ['audio/wav', 'audio/wave', 'audio/x-wav'], true);

        $binary = $isWav
            ? self::joinWav(array_map(fn (AudioResult $p) => $p->binary, $pieces))
            : implode('', array_map(fn (AudioResult $p) => $p->binary, $pieces));

        $durations = array_map(fn (AudioResult $p) => $p->durationSeconds, $pieces);
        $duration = in_array(null, $durations, true) ? null : array_sum($durations);

        return new AudioResult($binary, $mime, $duration, ['chunks' => count($pieces)]);
    }

    /**
     * Keeps the first file's header (format), appends every file's
     * "data" chunk, and rewrites the two size fields.
     *
     * @param  string[]  $files
     */
    private static function joinWav(array $files): string
    {
        $header = null;
        $data = '';

        foreach ($files as $file) {
            [$fmtPart, $dataPart] = self::wavParts($file);
            $header ??= $fmtPart;
            $data .= $dataPart;
        }

        if ($header === null) {
            return implode('', $files);
        }

        $body = $header.'data'.pack('V', strlen($data)).$data;

        return 'RIFF'.pack('V', 4 + strlen($body)).'WAVE'.$body;
    }

    /**
     * @return array{0: ?string, 1: string} [all chunks before "data", the data bytes]
     */
    private static function wavParts(string $file): array
    {
        if (strlen($file) < 12 || substr($file, 0, 4) !== 'RIFF' || substr($file, 8, 4) !== 'WAVE') {
            return [null, $file];
        }

        $offset = 12;
        $before = '';
        $length = strlen($file);

        while ($offset + 8 <= $length) {
            $id = substr($file, $offset, 4);
            $size = unpack('V', substr($file, $offset + 4, 4))[1];

            if ($id === 'data') {
                // Streaming encoders may write 0 or 0xFFFFFFFF as the size.
                $available = $length - $offset - 8;
                $size = ($size === 0 || $size > $available) ? $available : $size;

                return [$before, substr($file, $offset + 8, $size)];
            }

            $chunk = substr($file, $offset, 8 + $size + ($size % 2));
            $before .= $chunk;
            $offset += 8 + $size + ($size % 2);
        }

        return [null, $file];
    }
}
