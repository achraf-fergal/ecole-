<?php

namespace Tests\Feature\Assistant;

use App\Jobs\IndexPublicAssistantFaq;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Services\Assistant\QdrantHybridKnowledgeRetriever;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IndexPublicAssistantFaqTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_indexes_published_faqs_and_removes_them_when_unpublished(): void
    {
        Queue::fake();
        config()->set('services.gemini.api_key', 'test-key');
        config()->set('services.qdrant.url', 'http://qdrant.test');
        config()->set('services.qdrant.api_key', 'qdrant-test-key');
        config()->set('services.qdrant.collection', 'test-knowledge');
        config()->set('services.qdrant.vector_size', 3);

        $requests = [];
        Http::fake(static function (Request $request) use (&$requests) {
            $requests[] = $request;
            if (str_contains($request->url(), ':embedContent')) {
                return Http::response(['embedding' => ['values' => [0.1, 0.2, 0.3]]], 200);
            }
            if ($request->method() === 'GET' && str_contains($request->url(), '/collections/')) {
                return Http::response([], 404);
            }

            return Http::response(['result' => ['status' => 'acknowledged']], 200);
        });

        $center = Center::factory()->create();
        $faq = CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'How do I register?',
            'answer' => 'Use the public registration form.',
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        app(IndexPublicAssistantFaq::class, ['faqId' => (int) $faq->id])->handle(app(QdrantHybridKnowledgeRetriever::class));
        $faq->refresh();
        $this->assertSame('indexed', $faq->index_status);
        $this->assertSame(hash('sha256', $faq->question."\n".$faq->answer), $faq->content_hash);

        $faq->update(['status' => CenterFaq::STATUS_DRAFT, 'published_at' => null]);
        app(IndexPublicAssistantFaq::class, ['faqId' => (int) $faq->id])->handle(app(QdrantHybridKnowledgeRetriever::class));
        $this->assertSame('not_indexed', $faq->fresh()->index_status);
        $this->assertTrue(collect($requests)->contains(static fn (Request $request): bool => str_contains($request->url(), '/points/delete')));
    }
}
