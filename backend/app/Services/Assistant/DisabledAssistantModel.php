<?php

namespace App\Services\Assistant;

use App\Contracts\AssistantModel;
use RuntimeException;

class DisabledAssistantModel implements AssistantModel
{
    public function generate(string $prompt): array
    {
        throw new RuntimeException('The public assistant AI provider is disabled.');
    }
}
