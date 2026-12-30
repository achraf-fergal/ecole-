<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\Course;
use App\Models\CourseTranslation;
use Illuminate\Support\Str;

class AssistantKnowledgeResolver
{
    private const STOP_WORDS = [
        'a', 'an', 'the', 'is', 'are', 'was', 'were', 'do', 'does', 'did', 'what', 'which', 'who',
        'how', 'when', 'where', 'why', 'can', 'could', 'would', 'should', 'please', 'tell', 'me',
        'about', 'and', 'or', 'for', 'of', 'to', 'in', 'on', 'at', 'with', 'from', 'my', 'your',
        'its', 'it', 'this', 'that', 'these', 'those', 'their', 'there', 'we', 'you', 'i',
        'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'est', 'sont', 'pour', 'dans', 'sur',
        'avec', 'et', 'ou', 'quel', 'quelle', 'quels', 'quelles', 'comment', 'combien', 'quand',
        'je', 'vous', 'mon', 'ma', 'mes', 'votre', 'vos', 'ce', 'cette', 'ces', 'son', 'sa', 'ses',
        'في', 'من', 'على', 'عن', 'ما', 'ماذا', 'كيف', 'هل', 'هو', 'هي', 'هذا', 'هذه', 'و', 'أو',
        'مع', 'إلى', 'الى', 'ديال', 'ديالو', 'ديالها', 'هاد', 'هاذ', 'واش', 'شنو', 'اشنو', 'علاش',
        'فين', 'كيفاش', 'بغيت', 'بغينا',
    ];

    private const COURSE_INTENT_TOKENS = [
        'course', 'courses', 'cours', 'programme', 'programmes',
        'price', 'prices', 'cost', 'costs', 'fee', 'fees', 'tuition', 'much',
        'prix', 'tarif', 'tarifs', 'combien',
        'duration', 'durée', 'duree', 'length', 'schedule', 'schedules', 'timetable',
        'horaire', 'horaires', 'level', 'niveau', 'class', 'classes', 'scheduled', 'times',
        'السعر', 'الثمن', 'شحال', 'وشحال', 'بشحال', 'قداش', 'بكم', 'مواعيد', 'المواعيد',
        'جدول', 'مدة', 'مستوى', 'دورة', 'دورات', 'برنامج', 'وقتاش', 'فاش', 'اشمن', 'نهار',
        'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wa9tach', 'waqtach', 'w9tach', 'fash', 'fin', 'fayn', 'imta', 'mta', 's3a', 'sa3a',
    ];

    /**
     * Variant -> canonical token, applied to both the query and the
     * haystack inside tokens(). This widens matching to common synonyms
     * ("tuition", "enrol", "الثمن") without loosening the score gates:
     * both sides collapse to one token, so only a real shared topic scores.
     * Keys are in TextNormalizer output form (lowercase, hamza unified).
     *
     * @var array<string, string>
     */
    private const SYNONYMS = [
        'tuition' => 'price', 'fees' => 'price', 'fee' => 'price',
        'cost' => 'price', 'costs' => 'price', 'pricing' => 'price', 'prices' => 'price',
        'timetable' => 'schedule', 'schedules' => 'schedule',
        'enrolment' => 'registration', 'enrollment' => 'registration',
        'enroll' => 'registration', 'enrol' => 'registration', 'register' => 'registration',
        'inscription' => 'registration', 'inscrire' => 'registration',
        'tarifs' => 'prix', 'tarif' => 'prix', 'cout' => 'prix', 'coute' => 'prix', 'coutent' => 'prix',
        'horaires' => 'horaire',
        'telephone' => 'phone', 'téléphone' => 'phone', 'tel' => 'phone',
        'location' => 'address',
        'certification' => 'certificate', 'certificates' => 'certificate', 'certificats' => 'certificate',
        'examination' => 'exam', 'exams' => 'exam',
        'courses' => 'course', 'classes' => 'class',
        'الثمن' => 'السعر', 'اسعار' => 'السعر', 'التكلفة' => 'السعر',
        'دورات' => 'دورة',
        'التسجيل' => 'تسجيل',
        'الهاتف' => 'هاتف',
    ];

    public function __construct(
        private PublicCoursePricingResolver $pricing,
        private PublicCourseAvailabilityService $availability,
        private AssistantTextNormalizer $textNormalizer,
    ) {
    }

    /**
     * @return array{faqs: array<int, array<string, mixed>>, courses: array<int, array<string, mixed>>, sources: array<int, array<string, mixed>>}
     */
    public function resolve(Center $center, string $question, string $locale, array $history = []): array
    {
        $recentUserContext = '';

        if ($this->shouldUseRecentContext($question)) {
            $recentUserContext = collect($history)
                ->where('direction', 'inbound')
                ->pluck('text')
                ->filter(fn ($text): bool => is_string($text) && trim($text) !== '')
                ->take(-2)
                ->implode(' ');
        }

        $searchText = trim($question.' '.$recentUserContext);
        $tokens = $this->tokens($searchText);

        $locales = array_values(array_unique([$locale, Str::before($locale, '-'), $center->default_locale]));

        $faqs = CenterFaq::query()
            ->forCenter($center->id)
            ->published()
            ->whereIn('locale', $locales)
            ->latest('published_at')
            ->limit(150)
            ->get()
            ->map(fn (CenterFaq $faq): array => [
                'record' => $faq,
                'score' => $this->faqScore($question, $faq, $tokens),
            ])
            ->filter(fn (array $row): bool => $row['score'] > 0)
            ->sortByDesc('score')
            ->take(5)
            ->values();

        $courseFacts = $this->courseFacts($center, $searchText, $tokens, $locales);

        $faqContext = $faqs->map(fn (array $row): array => [
            'id' => (int) $row['record']->id,
            'locale' => $row['record']->locale,
            'question' => $row['record']->question,
            'answer' => $row['record']->answer,
            'match_score' => $row['score'],
        ])->all();

        $faqSources = $faqs->map(fn (array $row): array => [
            'type' => 'faq',
            'id' => (int) $row['record']->id,
            'label' => $row['record']->question,
        ])->all();

        $sources = collect($faqSources)->merge(collect($courseFacts)->map(fn (array $course): array => [
            'type' => 'course',
            'id' => $course['id'],
            'label' => $course['title'],
            'slug' => $course['slug'],
            'href' => '/courses/'.$course['slug'],
        ]))->values()->all();

        return [
            'faqs' => $faqContext,
            'courses' => $courseFacts,
            'sources' => $sources,
        ];
    }

    /**
     * @param array<int, string> $tokens
     * @return array<int, array<string, mixed>>
     */
    private function courseFacts(Center $center, string $question, array $tokens, array $locales): array
    {
        if ($tokens === []) {
            return [];
        }

        $courseRelated = $this->containsAny($question, [
            'course', 'courses', 'cours', 'programme', 'programmes',
            'price', 'prices', 'fee', 'fees', 'cost', 'prix', 'tarif', 'tuition', 'how much', 'combien', 'بكم', 'duration', 'durée', 'length', 'how long', 'مدة',
            'schedule', 'schedules', 'scheduled', 'class', 'classes', 'class times', 'when are classes', 'classes scheduled', 'horaire', 'horaires', 'level',
            'niveau', 'دورة', 'دورات', 'برنامج', 'السعر', 'الثمن', 'شحال', 'بشحال', 'قداش', 'شحال كيدير', 'الثمن ديال',
            'مواعيد', 'جدول', 'مستوى', 'وقتاش', 'فاش', 'اشمن نهار', 'اشمن ساعة', 'وقتاش كيبدا', 'نهار شحال',
            'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wa9tach', 'waqtach', 'w9tach', 'fash', 'fin', 'fayn', 'imta', 'mta', 's3a', 'sa3a',
        ]);

        if (! $courseRelated) {
            return [];
        }

        $courses = Course::query()
            ->where('center_id', $center->id)
            ->published()
            ->whereHas('language', fn ($query) => $query->where('is_active', true))
            ->whereHas('level', fn ($query) => $query->where('is_active', true))
            ->with([
                'language:id,center_id,code,name,native_name',
                'level:id,center_id,code,name',
                'translations' => fn ($query) => $query
                    ->published()
                    ->whereIn('locale', $locales)
                    ->orderBy('locale'),
            ])
            ->orderBy('sort_order')
            ->orderByDesc('published_at')
            ->limit(50)
            ->get();

        $courseTokens = array_values(array_diff($tokens, self::COURSE_INTENT_TOKENS));

        $ranked = $courses->map(function (Course $course) use ($courseTokens, $locales): array {
            $content = $this->preferredCourseContent($course, $locales);

            if ($content === null) {
                return ['course' => $course, 'content' => null, 'score' => 0];
            }

            $haystack = implode(' ', [
                $content->title,
                $content->short_description,
                $content->description,
                $course->language?->name,
                $course->language?->native_name,
                $course->level?->name,
                $course->slug,
            ]);

            return [
                'course' => $course,
                'content' => $content,
                'score' => $this->score($courseTokens, $haystack),
            ];
        })
            ->filter(fn (array $row): bool => $row['content'] !== null && $row['score'] > 0)
            ->sortByDesc('score')
            ->take(4)
            ->values();

        if (
            $ranked->isEmpty()
            && $this->isGeneralCatalogueRequest($question)
        ) {
            $ranked = $courses->take(4)->map(function (Course $course) use ($locales): ?array {
                $content = $this->preferredCourseContent($course, $locales);

                return $content === null ? null : [
                    'course' => $course,
                    'content' => $content,
                    'score' => 1,
                ];
            })->filter()->values();
        }

        return $ranked->map(function (array $row) use ($center): array {
            /** @var Course $course */
            $course = $row['course'];
            $content = $row['content'];

            return [
                'id' => (int) $course->id,
                'slug' => $course->slug,
                'title' => $content->title,
                'description' => $content->short_description,
                'language' => $course->language?->name,
                'level' => $course->level?->name,
                'study_format' => $course->study_format,
                'duration_hours' => $course->duration_hours,
                'pricing' => $this->pricing->resolve($course),
                'available_groups' => $this->availability->groups($center, $course),
            ];
        })->all();
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $normalized = $this->textNormalizer->normalize($text);
        $parts = preg_split('/\\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $stopWords = [];

        foreach (self::STOP_WORDS as $word) {
            $normalizedWord = $this->textNormalizer->normalize($word);

            if ($normalizedWord !== '') {
                $stopWords[$normalizedWord] = true;
            }
        }

        $tokens = array_values(array_unique(array_filter(
            $parts,
            fn (string $part): bool => mb_strlen($part) >= 2 && ! isset($stopWords[$part])
        )));

        return array_values(array_unique(array_map(
            fn (string $part): string => self::SYNONYMS[$part] ?? $part,
            $tokens
        )));
    }

    /**
     * Exact normalized FAQ questions outrank partial keyword matches. This is
     * especially important for short Arabic questions whose useful terms
     * otherwise receive a score below the conservative matching threshold.
     *
     * @param array<int, string> $tokens
     */
    private function faqScore(string $question, CenterFaq $faq, array $tokens): int
    {
        $normalizedQuestion = $this->textNormalizer->normalize($question);
        $normalizedFaqQuestion = $this->textNormalizer->normalize($faq->question);

        if ($normalizedQuestion !== '' && $normalizedQuestion === $normalizedFaqQuestion) {
            return 1000;
        }

        return $this->score(
            $tokens,
            $faq->question.' '.($faq->category ?? '').' '.implode(' ', $faq->keywords ?? [])
        );
    }

    /**
     * @param array<int, string> $tokens
     */
    private function score(array $tokens, string $text): int
    {
        // Match complete Unicode tokens, never substrings inside unrelated
        // words. A one-character typo ("Englsh") earns partial credit
        // against a long token instead of scoring zero: half the exact
        // weight, so the existing FAQ threshold (>= 2, untied) still needs
        // corroboration, while course ranking (> 0) can use the near miss.
        $haystackTokens = array_fill_keys($this->tokens($text), true);
        $score = 0;

        foreach ($tokens as $token) {
            if (isset($haystackTokens[$token])) {
                $score += mb_strlen($token) >= 5 ? 2 : 1;
                continue;
            }

            if (mb_strlen($token) < 5) {
                continue;
            }

            foreach (array_keys($haystackTokens) as $haystackToken) {
                if (mb_strlen($haystackToken) >= 5 && $this->isOneEditAway($token, $haystackToken)) {
                    $score += 1;
                    break;
                }
            }
        }

        return $score;
    }

    /**
     * Unicode-aware Levenshtein distance == 1 (one substitution, insertion
     * or deletion). Compared per character, not per byte, so Arabic words
     * behave the same as Latin ones.
     */
    private function isOneEditAway(string $a, string $b): bool
    {
        $aChars = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $bChars = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (abs(count($aChars) - count($bChars)) > 1) {
            return false;
        }

        $previous = range(0, count($bChars));

        foreach ($aChars as $i => $aChar) {
            $current = [$i + 1];
            foreach ($bChars as $j => $bChar) {
                $current[$j + 1] = min(
                    $previous[$j + 1] + 1,
                    $current[$j] + 1,
                    $previous[$j] + ($aChar === $bChar ? 0 : 1),
                );
            }
            $previous = $current;
        }

        return $previous[count($bChars)] === 1;
    }

    private function preferredCourseContent(Course $course, array $locales): Course|CourseTranslation|null
    {
        foreach ($locales as $locale) {
            $translation = $course->translations->first(
                fn ($item): bool => strcasecmp($item->locale, $locale) === 0
            );

            if ($translation !== null) {
                return $translation;
            }
        }

        foreach ($locales as $locale) {
            if (strcasecmp($course->source_locale, $locale) === 0) {
                return $course;
            }
        }

        return null;
    }

    private function isGeneralCatalogueRequest(string $question): bool
    {
        return $this->containsAny($question, [
            'what courses', 'which courses', 'available courses', 'all courses',
            'nos cours', 'quels cours', 'cours disponibles', 'les cours',
            'الدورات المتاحة', 'ما هي الدورات', 'شنو من دورات', 'كورسات',
        ]);
    }

    private function shouldUseRecentContext(string $question): bool
    {
        $tokens = $this->tokens($question);
        $contextOnly = array_merge(self::COURSE_INTENT_TOKENS, [
            'same', 'more', 'details', 'tell', 'course', 'courses', 'cours', 'class', 'classes', 'scheduled', 'times',
            'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wa9tach', 'waqtach', 'w9tach', 'fash', 'fin', 'fayn', 'imta', 'mta', 's3a', 'sa3a',
        ]);
        $topicTokens = array_values(array_diff($tokens, $contextOnly));

        if ($topicTokens !== []) {
            return false;
        }

        return $this->containsAny($question, [
            'what about', 'how about', 'tell me about', 'more about', 'same course',
            'price', 'prices', 'cost', 'fee', 'fees', 'how much', 'schedule', 'timetable',
            'duration', 'how long', 'level', 'more', 'details', 'when are classes', 'class times', 'classes scheduled',
            'et le prix', 'et la durée', 'prix', 'tarif', 'combien', 'horaire', 'durée', 'niveau',
            'الثمن', 'السعر', 'شحال', 'وشحال', 'بشحال', 'قداش', 'مواعيد', 'المواعيد',
            'جدول', 'مدة', 'مستوى', 'وقتاش', 'فاش', 'نهار شحال',
            'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wa9tach', 'waqtach', 'w9tach', 'fash', 'fin', 'fayn', 'imta', 'mta', 's3a', 'sa3a',
        ]);
    }

    /**
     * @param array<int, string> $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        $haystack = mb_strtolower($haystack);
        $haystack = preg_replace('/[^\\pL\\pN]+/u', ' ', $haystack) ?? $haystack;
        $haystack = ' '.trim(preg_replace('/\\s+/u', ' ', $haystack) ?? $haystack).' ';

        foreach ($needles as $needle) {
            $needle = mb_strtolower($needle);
            $needle = preg_replace('/[^\\pL\\pN]+/u', ' ', $needle) ?? $needle;
            $needle = trim(preg_replace('/\\s+/u', ' ', $needle) ?? $needle);

            if ($needle !== '' && str_contains($haystack, ' '.$needle.' ')) {
                return true;
            }
        }

        return false;
    }
}
