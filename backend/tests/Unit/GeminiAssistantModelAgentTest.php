<?php

namespace Tests\Unit;

use App\Models\Center;
use App\Services\Assistant\GeminiAssistantModel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiAssistantModelAgentTest extends TestCase
{
    public function test_it_executes_a_model_function_call_and_returns_the_final_text(): void
    {
        config()->set('services.gemini.api_key', 'test-key');
        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push([
                'candidates' => [[
                    'content' => [
                        'role' => 'model',
                        'parts' => [['functionCall' => ['name' => 'get_center_contact', 'args' => []]]],
                    ],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'Contact the center at hello@example.test.']]],
                ]],
            ], 200);

        $tool = [
            'get_center_contact' => [
                'description' => 'Get public contact details.',
                'parameters' => ['type' => 'OBJECT', 'properties' => []],
            ],
        ];
        $result = app(GeminiAssistantModel::class)->generateWithTools(
            'What is the public contact?',
            new Center,
            $tool,
            static fn (string $name, array $arguments): array => ['ok' => true, 'email' => 'hello@example.test']
        );

        $this->assertSame('Contact the center at hello@example.test.', $result['answer']);
        $this->assertTrue($result['answered']);
        $this->assertSame(2, Http::recorded()->count());
        Http::assertSent(static fn (Request $request): bool => str_contains(
            json_encode($request['contents'], JSON_THROW_ON_ERROR),
            'functionResponse'
        ));
    }
}
