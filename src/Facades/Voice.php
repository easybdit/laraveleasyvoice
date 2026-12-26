<?php

namespace EasyAI\LaravelVoice\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \EasyAI\LaravelVoice\Contracts\SpeechToTextProvider stt(?string $driver = null)
 * @method static \EasyAI\LaravelVoice\Contracts\TextToSpeechProvider tts(?string $driver = null)
 * @method static void registerAgent(string $name, \Closure $factory)
 * @method static \EasyAI\LaravelVoice\Agent\VoiceAgent agent(string $name)
 * @method static \EasyAI\LaravelVoice\Support\TranscriptionResult transcribeLong(string $audioFilePath, array $options = [], ?string $driver = null)
 * @method static array|null callNotes(\EasyAI\LaravelVoice\Models\VoiceSession $session, array $options = [])
 *
 * @see \EasyAI\LaravelVoice\VoiceManager
 */
class Voice extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'laravel-voice';
    }
}
