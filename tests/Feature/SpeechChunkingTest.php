<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Agent\VoiceAgent;
use EasyAI\LaravelVoice\Events\SpeechChunkSynthesized;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Support\AudioResult;
use EasyAI\LaravelVoice\Support\SpeechChunker;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class SpeechChunkingTest extends TestCase
{
    public function test_short_text_is_one_piece(): void
    {
        $this->assertSame(['Hello there.'], SpeechChunker::split('  Hello there.  ', 100));
        $this->assertSame([], SpeechChunker::split('   ', 100));
    }

    public function test_it_cuts_on_sentence_ends_including_the_bangla_danda(): void
    {
        $text = 'আপনার বিল ৫০০ টাকা। মেয়াদ ৩১ তারিখে শেষ। আর কিছু জানতে চান?';

        $pieces = SpeechChunker::split($text, 25);

        $this->assertSame(['আপনার বিল ৫০০ টাকা।', 'মেয়াদ ৩১ তারিখে শেষ।', 'আর কিছু জানতে চান?'], $pieces);
    }

    public function test_short_sentences_are_packed_together_up_to_the_limit(): void
    {
        $this->assertSame(['One. Two.', 'Three.'], SpeechChunker::split('One. Two. Three.', 10));
    }

    public function test_a_long_sentence_is_cut_on_spaces_and_a_huge_word_inside_itself(): void
    {
        $pieces = SpeechChunker::split('aaaa bbbb cccc dddd', 9);
        $this->assertSame(['aaaa bbbb', 'cccc dddd'], $pieces);

        $pieces = SpeechChunker::split(str_repeat('x', 25), 10);
        $this->assertSame([str_repeat('x', 10), str_repeat('x', 10), str_repeat('x', 5)], $pieces);
    }

    public function test_no_piece_is_ever_over_the_limit_and_no_text_is_lost(): void
    {
        $text = str_repeat('The quick brown fox jumps over the lazy dog. দ্রুত বাদামি শিয়াল লাফ দেয়। ', 30);

        foreach ([7, 40, 120, 400] as $limit) {
            $pieces = SpeechChunker::split($text, $limit);

            foreach ($pieces as $piece) {
                $this->assertLessThanOrEqual($limit, mb_strlen($piece));
                $this->assertNotSame('', $piece);
            }

            $this->assertSame(
                preg_replace('/\s+/u', '', $text),
                preg_replace('/\s+/u', '', implode('', $pieces))
            );
        }
    }

    public function test_mp3_pieces_join_end_to_end_and_durations_add_up(): void
    {
        $joined = SpeechChunker::join([
            new AudioResult('AAA', 'audio/mpeg', 1.5),
            new AudioResult('BBB', 'audio/mpeg', 2.0),
        ]);

        $this->assertSame('AAABBB', $joined->binary);
        $this->assertSame(3.5, $joined->durationSeconds);

        $unknown = SpeechChunker::join([new AudioResult('A', 'audio/mpeg', 1.0), new AudioResult('B', 'audio/mpeg')]);
        $this->assertNull($unknown->durationSeconds);
    }

    protected static function wav(string $pcm): string
    {
        $fmt = 'fmt '.pack('V', 16).pack('vvVVvv', 1, 1, 16000, 32000, 2, 16);
        $body = $fmt.'data'.pack('V', strlen($pcm)).$pcm;

        return 'RIFF'.pack('V', 4 + strlen($body)).'WAVE'.$body;
    }

    public function test_wav_pieces_are_merged_into_one_valid_wav(): void
    {
        $joined = SpeechChunker::join([
            new AudioResult(self::wav('1111'), 'audio/wav'),
            new AudioResult(self::wav('222222'), 'audio/wav'),
        ]);

        $this->assertSame(self::wav('1111222222'), $joined->binary);
    }

    public function test_only_joinable_formats_are_joined(): void
    {
        $this->assertTrue(SpeechChunker::canJoin('audio/mpeg'));
        $this->assertTrue(SpeechChunker::canJoin('audio/wav'));
        $this->assertTrue(SpeechChunker::canJoin('audio/pcm'));
        $this->assertFalse(SpeechChunker::canJoin('audio/ogg;codecs=opus'));
        $this->assertFalse(SpeechChunker::canJoin('audio/webm'));
        $this->assertFalse(SpeechChunker::canJoin('application/octet-stream'));
    }

    // ---- through the agent ---------------------------------------------------

    protected function runTurn(?int $chunkChars, string $reply, string $ttsContentType = 'audio/mpeg'): \EasyAI\LaravelVoice\Models\VoiceTurn
    {
        Storage::fake('local');

        Voice::registerAgent('chunky', function (VoiceAgent $agent) use ($chunkChars) {
            $agent->stt('openai')->tts('openai')->llm('openai');
            if ($chunkChars !== null) {
                $agent->speakInChunks($chunkChars);
            }
        });

        $n = 0;
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'tell me']),
            'api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => $reply]]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
            ]),
            'api.openai.com/v1/audio/speech' => function () use (&$n, $ttsContentType) {
                $n++;

                return Http::response("[part{$n}]", 200, ['Content-Type' => $ttsContentType]);
            },
        ]);

        if ($ttsContentType !== 'audio/mpeg') {
            config(['voice.tts.providers.openai.format' => 'opus']);
        }

        $agent = Voice::agent('chunky');
        $session = $agent->startSession(['user_id' => 1]);
        $path = tempnam(sys_get_temp_dir(), 'voice_chunk_').'.mp3';
        file_put_contents($path, 'audio');

        try {
            return $agent->handleTurn($session, $path);
        } finally {
            @unlink($path);
        }
    }

    protected function speechInputs(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/audio/speech'))
            ->map(fn ($pair) => $pair[0]['input'])
            ->values()->all();
    }

    public function test_chunking_off_keeps_one_request_and_fires_no_chunk_event(): void
    {
        Event::fake([SpeechChunkSynthesized::class]);

        $turn = $this->runTurn(null, 'First sentence. Second sentence. Third sentence.');

        $this->assertSame(['First sentence. Second sentence. Third sentence.'], $this->speechInputs());
        Event::assertNotDispatched(SpeechChunkSynthesized::class);
        $this->assertSame('[part1]', Storage::disk('local')->get($turn->audio_path));
    }

    public function test_chunking_on_sends_one_request_per_piece_fires_events_and_stores_the_joined_audio(): void
    {
        Event::fake([SpeechChunkSynthesized::class]);

        $turn = $this->runTurn(20, 'First sentence. Second sentence. Third sentence.');

        $this->assertSame(['First sentence.', 'Second sentence.', 'Third sentence.'], $this->speechInputs());
        $this->assertSame('[part1][part2][part3]', Storage::disk('local')->get($turn->audio_path));
        $this->assertSame('First sentence. Second sentence. Third sentence.', $turn->transcript);

        Event::assertDispatchedTimes(SpeechChunkSynthesized::class, 3);
        Event::assertDispatched(SpeechChunkSynthesized::class, fn ($e) => $e->index === 2 && $e->total === 3 && $e->text === 'Third sentence.' && $e->audio->binary === '[part3]');
    }

    public function test_chunking_on_with_a_short_reply_is_one_request_and_one_event(): void
    {
        Event::fake([SpeechChunkSynthesized::class]);

        $this->runTurn(400, 'Short reply.');

        $this->assertSame(['Short reply.'], $this->speechInputs());
        Event::assertDispatchedTimes(SpeechChunkSynthesized::class, 1);
    }

    public function test_a_format_that_cannot_be_joined_falls_back_to_one_whole_request(): void
    {
        Event::fake([SpeechChunkSynthesized::class]);

        $turn = $this->runTurn(20, 'First sentence. Second sentence. Third sentence.', 'audio/ogg');

        $this->assertSame(['First sentence.', 'First sentence. Second sentence. Third sentence.'], $this->speechInputs());
        $this->assertSame('[part2]', Storage::disk('local')->get($turn->audio_path));
        Event::assertDispatchedTimes(SpeechChunkSynthesized::class, 1);
    }
}
