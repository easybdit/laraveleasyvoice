<?php

namespace EasyAI\LaravelVoice\Managers;

use EasyAI\LaravelVoice\Providers\Tts\AzureTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\DeepgramTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\ElevenLabsTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\GoogleTtsProvider;
use EasyAI\LaravelVoice\Providers\Tts\OpenAiTtsProvider;
use Illuminate\Support\Manager;

class TextToSpeechManager extends Manager
{
    /**
     * Provider type => class. A config entry under voice.tts.providers
     * may name its type with 'driver' (e.g. the shipped 'local'
     * entry is 'driver' => 'openai'), so any number of
     * OpenAI-compatible endpoints can sit side by side under their own
     * names. An entry without 'driver' uses its own name as the type.
     */
    public const DRIVERS = [
        'openai' => OpenAiTtsProvider::class,
        'elevenlabs' => ElevenLabsTtsProvider::class,
        'deepgram' => DeepgramTtsProvider::class,
        'azure' => AzureTtsProvider::class,
        'google' => GoogleTtsProvider::class,
    ];

    public function getDefaultDriver()
    {
        return $this->config->get('voice.tts.default', 'openai');
    }

    protected function createDriver($driver)
    {
        if (isset($this->customCreators[$driver])) {
            return parent::createDriver($driver);
        }

        $config = $this->config->get("voice.tts.providers.{$driver}");
        $type = is_array($config) && isset($config['driver']) ? (string) $config['driver'] : $driver;

        if (isset(static::DRIVERS[$type])) {
            $class = static::DRIVERS[$type];

            return new $class(is_array($config) ? $config : []);
        }

        return parent::createDriver($driver);
    }
}
