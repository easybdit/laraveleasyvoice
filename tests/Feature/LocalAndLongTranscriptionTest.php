<?php

namespace EasyAI\LaravelVoice\Tests\Feature;

use EasyAI\LaravelVoice\Exceptions\ProviderException;
use EasyAI\LaravelVoice\Facades\Voice;
use EasyAI\LaravelVoice\Providers\Stt\WhisperCppSttProvider;
use EasyAI\LaravelVoice\Support\CommandRunner;
use EasyAI\LaravelVoice\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/** v0.6.0: whisper.cpp on this server, and Voice::transcribeLong() for recordings of any length. */
class LocalAndLongTranscriptionTest extends TestCase
{
    protected string $audio;

    protected string $model;

    protected array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->audio = tempnam(sys_get_temp_dir(), 'vt').'.mp3';
        file_put_contents($this->audio, str_repeat("\1", 2000));
        $this->model = tempnam(sys_get_temp_dir(), 'ggml');
        config(['voice.stt.providers.whisper_cpp' => [
            'binary' => '/opt/whisper/whisper-cli', 'model' => $this->model, 'vad_model' => $this->model,
            'threads' => 8, 'beam_size' => 5, 'ffmpeg' => 'ffmpeg', 'timeout' => 60,
        ]]);
    }

    protected function tearDown(): void
    {
        CommandRunner::fake(null);
        @unlink($this->audio);
        @unlink($this->model);
        parent::tearDown();
    }

    /** ffmpeg writes its output file, whisper-cli writes out.json, ffprobe tells a duration. */
    protected function fakePrograms(float $duration = 30.0, ?array $whisperJson = null, int $whisperExit = 0): void
    {
        CommandRunner::fake(function (array $c) use ($duration, $whisperJson, $whisperExit) {
            $this->commands[] = $c;
            if ($c[0] === 'ffprobe') {
                return [0, $duration."\n", ''];
            }
            if ($c[0] === 'ffmpeg' && in_array('segment', $c, true)) {
                $pattern = end($c);
                for ($i = 0; $i < (int) ceil($duration / (int) $c[array_search('-segment_time', $c, true) + 1]); $i++) {
                    file_put_contents(sprintf($pattern, $i), 'part');
                }

                return [0, '', ''];
            }
            if ($c[0] === 'ffmpeg') {
                file_put_contents(end($c), 'RIFF');

                return [0, '', ''];
            }
            $out = $c[array_search('-of', $c, true) + 1].'.json';
            if ($whisperExit === 0) {
                file_put_contents($out, json_encode($whisperJson ?? ['result' => ['language' => 'bn'], 'transcription' => [
                    ['offsets' => ['from' => 0, 'to' => 2100], 'text' => ' আমার ইন্টারনেট'],
                    ['offsets' => ['from' => 2100, 'to' => 4800], 'text' => ' কাজ করছে না।'],
                ]]));
            }

            return [$whisperExit, '', $whisperExit ? 'error: failed to load model' : ''];
        });
    }

    public function test_whisper_cpp_turns_the_audio_into_wav_and_reads_the_timed_text(): void
    {
        $this->fakePrograms();

        $result = Voice::stt('whisper_cpp')->transcribe($this->audio, ['language' => 'bn-BD', 'prompt' => 'EasyIT']);

        $this->assertSame('আমার ইন্টারনেট কাজ করছে না।', $result->text);
        $this->assertSame('bn', $result->language);
        $this->assertSame(4.8, $result->durationSeconds);
        $this->assertSame([['start' => 0.0, 'end' => 2.1, 'text' => 'আমার ইন্টারনেট'], ['start' => 2.1, 'end' => 4.8, 'text' => 'কাজ করছে না।']], $result->raw['segments']);

        [$ffmpeg, $whisper] = $this->commands;
        $this->assertSame(['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-i', $this->audio, '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le'], array_slice($ffmpeg, 0, 13));
        $this->assertSame('/opt/whisper/whisper-cli', $whisper[0]);
        foreach ([['-l', 'bn'], ['-t', '8'], ['-bs', '5'], ['-vm', $this->model], ['--prompt', 'EasyIT']] as [$flag, $value]) {
            $this->assertSame($value, $whisper[array_search($flag, $whisper, true) + 1], $flag);
        }
        $this->assertContains('--vad', $whisper);
        $this->assertSame([], glob(dirname($whisper[array_search('-of', $whisper, true) + 1]).'/*') ?: []);   // temp files removed
    }

    public function test_whisper_cpp_detects_the_language_on_auto(): void
    {
        $this->fakePrograms();

        $result = Voice::stt('whisper_cpp')->transcribe($this->audio);

        $this->assertSame('bn', $result->language);
        $this->assertSame('auto', $this->commands[1][array_search('-l', $this->commands[1], true) + 1]);
    }

    public function test_whisper_cpp_errors_are_clear(): void
    {
        $this->fakePrograms(whisperExit: 1);
        try {
            Voice::stt('whisper_cpp')->transcribe($this->audio);
            $this->fail('expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('failed to load model', $e->getMessage());
        }

        $provider = new WhisperCppSttProvider(['model' => '/nowhere/ggml.bin']);
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('model file not found');
        $provider->transcribe($this->audio);
    }

    public function test_long_audio_is_cut_into_parts_with_the_last_words_as_a_hint(): void
    {
        $this->fakePrograms(1500.0);   // 25 minutes, parts of 10
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::sequence()
            ->push(['text' => 'Part one text about Karim.', 'duration' => 600, 'language' => 'english', 'segments' => []])
            ->push(['text' => 'Part two.', 'duration' => 600])
            ->push(['text' => 'Part three.', 'duration' => 300])]);

        $result = Voice::transcribeLong($this->audio, ['language' => 'en']);

        $this->assertSame("Part one text about Karim.\nPart two.\nPart three.", $result->text);
        $this->assertSame(1500.0, $result->durationSeconds);
        $this->assertSame([0.0, 600.0, 1200.0], array_column($result->raw['parts'], 'start'));
        $sent = Http::recorded();
        $this->assertCount(3, $sent);
        $this->assertStringContainsString('name="prompt"', $sent[1][0]->body());
        $this->assertStringContainsString('Part one text about Karim.', $sent[1][0]->body());
        $this->assertSame([], glob(sys_get_temp_dir().'/voice-long-*') ?: []);
    }

    public function test_short_audio_and_whisper_cpp_are_sent_whole(): void
    {
        $this->fakePrograms(42.0);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'short', 'duration' => 42])]);

        $this->assertSame('short', Voice::transcribeLong($this->audio)->text);
        $this->assertSame('আমার ইন্টারনেট কাজ করছে না।', Voice::transcribeLong($this->audio, [], 'whisper_cpp')->text);
        Http::assertSentCount(1);
        $this->assertEmpty(array_filter($this->commands, fn ($c) => in_array('segment', $c, true)));
    }
}
