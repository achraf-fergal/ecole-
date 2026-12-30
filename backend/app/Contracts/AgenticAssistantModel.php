<?php

namespace App\Contracts;

use App\Models\Center;

interface AgenticAssistantModel extends AssistantModel
{
    /**
     * @param  array<string, array{description:string,parameters:array<string,mixed>}>  $tools
     * @param  callable(string, array<string, mixed>): array<string, mixed>  $executeTool
     * @return array{answer:string,answered:bool,sources:array<int,array<string,mixed>>,handoff_required:bool}
     */
    public function generateWithTools(string $prompt, Center $center, array $tools, callable $executeTool, ?int $conversationId = null): array;
}
