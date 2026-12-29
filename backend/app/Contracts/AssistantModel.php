<?php

namespace App\Contracts;

interface AssistantModel
{
    /**
     * Generate a grounded answer using only the supplied context.
     *
     * @return array{answer: string, answered: bool}
     */
    public function generate(string $prompt): array;
}
