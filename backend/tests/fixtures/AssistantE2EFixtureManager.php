<?php

namespace Tests\Fixtures;

use App\Models\Center;
use App\Models\CenterFaq;

$originalArgv = $GLOBALS['argv'] ?? [];
$GLOBALS['argv'] = [$originalArgv[0] ?? __FILE__];
require_once __DIR__.'/E2EFixtureManager.php';
$GLOBALS['argv'] = $originalArgv;

class AssistantE2EFixtureManager
{
    public static function setup(): array
    {
        E2EFixtureManager::bootstrap();

        $fixture = E2EFixtureManager::setup(false);
        $center = Center::query()->findOrFail((int) $fixture['centerId']);
        // Preserve the fixture manager's matching name/slug identity token so
        // its ownership guard can safely remove only this generated center.
        $center->update([
            'email' => 'assistant-e2e@example.test',
            'phone' => '+212600000123',
            'default_locale' => 'en',
        ]);

        $faqs = [
            [
                'locale' => 'ar',
                'question' => 'ما هي الوثائق المطلوبة للتسجيل؟',
                'answer' => 'يرجى تقديم وثيقة الهوية وآخر شهادة دراسية إلى فريق المركز.',
                'keywords' => ['الوثائق', 'المطلوبة', 'للتسجيل'],
            ],
            [
                'locale' => 'fr',
                'question' => 'Quels documents sont nécessaires pour l’inscription ?',
                'answer' => 'Veuillez fournir une pièce d’identité et le dernier certificat scolaire à l’équipe du centre.',
                'keywords' => ['documents', 'nécessaires', 'inscription'],
            ],
            [
                'locale' => 'en',
                'question' => 'What documents are required for registration?',
                'answer' => 'Please provide your identity document and latest school certificate to the center team.',
                'keywords' => ['documents', 'required', 'registration'],
            ],
        ];

        foreach ($faqs as $faq) {
            CenterFaq::query()->create([
                ...$faq,
                'center_id' => $center->id,
                'category' => 'registration',
                'status' => CenterFaq::STATUS_PUBLISHED,
                'published_at' => now(),
            ]);
        }

        return [
            ...$fixture,
            'centerSlug' => $center->slug,
            'faqCount' => count($faqs),
        ];
    }

    public static function teardown(int $centerId): void
    {
        E2EFixtureManager::teardown($centerId);
    }
}

if (PHP_SAPI === 'cli' && isset($originalArgv[1])) {
    try {
        $result = match ($originalArgv[1]) {
            'setup' => AssistantE2EFixtureManager::setup(),
            'teardown' => (function () use ($originalArgv): array {
                $centerId = isset($originalArgv[2]) ? (int) $originalArgv[2] : 0;
                if ($centerId <= 0) {
                    throw new \InvalidArgumentException('A valid center ID is required for teardown.');
                }

                AssistantE2EFixtureManager::teardown($centerId);

                return ['status' => 'cleaned', 'centerId' => $centerId];
            })(),
            default => throw new \InvalidArgumentException('Unknown command. Use setup or teardown.'),
        };

        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $exception) {
        fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
        exit(1);
    }
}
