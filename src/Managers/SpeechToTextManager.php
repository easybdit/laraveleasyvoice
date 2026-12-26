<?php

namespace EasyAI\LaravelVoice\Managers;

use EasyAI\LaravelVoice\Providers\Stt\DeepgramSttProvider;
use EasyAI\LaravelVoice\Providers\Stt\GoogleSttProvider;
use EasyAI\LaravelVoice\Providers\Stt\OpenAiSttProvider;
use EasyAI\LaravelVoice\Providers\Stt\WhisperCppSttProvider;
use Illuminate\Support\Manager;

class SpeechToTextManager extends Manager
{
    /**
     * Provider type => class. A config entry under voice.stt.providers
     * may name its type with 'driver' (e.g. the shipped 'groq' and
     * 'local' entries are 'driver' => 'openai'), so any number of
     * OpenAI-compatible endpoints can sit side by side under their own
     * names. An entry without 'driver' uses its own name as the type.
     */
    public const DRIVERS = [
        'openai' => OpenAiSttProvider::class,
        'deepgram' => DeepgramSttProvider::class,
        'google' => GoogleSttProvider::class,
        'whisper_cpp' => WhisperCppSttProvider::class,
    ];

    public function getDefaultDriver()
    {
        return $this->config->get('voice.stt.default', 'openai');
    }

    protected function createDriver($driver)
    {
        if (isset($this->customCreators[$driver])) {
            return parent::createDriver($driver);
        }

        $config = $this->config->get("voice.stt.providers.{$driver}");
        $type = is_array($config) && isset($config['driver']) ? (string) $config['driver'] : $driver;

        if (isset(static::DRIVERS[$type])) {
            $class = static::DRIVERS[$type];

            return new $class(is_array($config) ? $config : []);
        }

        return parent::createDriver($driver);
    }
}
