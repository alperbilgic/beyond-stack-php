<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Llm\DisabledLlmClient;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmOutageSwitch;
use Illuminate\Support\ServiceProvider;

class LlmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(LlmOutageSwitch::class);
        $this->app->bind(LlmClientInterface::class, DisabledLlmClient::class);
    }
}
