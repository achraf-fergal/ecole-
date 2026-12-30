<?php

namespace Database\Seeders;

use App\Models\Center;
use App\Models\CenterFaq;
use Illuminate\Database\Seeder;
use InvalidArgumentException;

/**
 * Initial public knowledge pack for the Ecole language-centre assistant.
 *
 * Safe by default:
 * - Requires an explicit ASSISTANT_FAQ_CENTER_SLUG.
 * - Creates new FAQs as drafts unless ASSISTANT_FAQ_AUTO_PUBLISH=true.
 * - Never overwrites an existing FAQ, its answer, or its publication status.
 * - Does not invent fees, street addresses, phone numbers, office hours or policies.
 */
class PublicAssistantFaqSeeder extends Seeder
{
    public function run(): void
    {
        $centerSlug = trim((string) env('ASSISTANT_FAQ_CENTER_SLUG', ''));

        if ($centerSlug === '') {
            throw new InvalidArgumentException(
                'Set ASSISTANT_FAQ_CENTER_SLUG in the backend environment before running PublicAssistantFaqSeeder.'
            );
        }

        $center = Center::query()->where('slug', $centerSlug)->firstOrFail();

        if (! $center->isActive()) {
            throw new InvalidArgumentException(
                "Center [{$centerSlug}] is inactive. FAQ seed cancelled."
            );
        }

        $autoPublish = filter_var(
            env('ASSISTANT_FAQ_AUTO_PUBLISH', 'false'),
            FILTER_VALIDATE_BOOLEAN
        );

        $created = 0;
        $alreadyPresent = 0;
        $status = $autoPublish ? CenterFaq::STATUS_PUBLISHED : CenterFaq::STATUS_DRAFT;

        foreach ($this->entries() as $entry) {
            $faq = CenterFaq::query()->firstOrCreate(
                [
                    'center_id' => $center->id,
                    'locale' => $entry['locale'],
                    'question' => $entry['question'],
                ],
                [
                    'category' => $entry['category'],
                    'answer' => $entry['answer'],
                    'keywords' => array_values(array_unique($entry['keywords'])),
                    'status' => $status,
                    'published_at' => $autoPublish ? now() : null,
                    'created_by_user_id' => null,
                    'updated_by_user_id' => null,
                ]
            );

            if ($faq->wasRecentlyCreated) {
                $created++;
            } else {
                $alreadyPresent++;
            }
        }

        $this->command?->info("Public Assistant FAQ pack processed for [{$center->name}] ({$center->slug}).");
        $this->command?->info("Created: {$created} | Existing and left unchanged: {$alreadyPresent} | New status: {$status}");
        $this->command?->info('Review every new draft in Admin > Public Assistant before publishing it to visitors.');
    }

    /**
     * These entries are deliberately restricted to facts visible in the current
     * public website template and its documented registration flow. Dynamic
     * catalogue facts (current courses, prices, schedules, duration and level)
     * should come from published Ecole course records, not duplicated FAQ text.
     *
     * @return array<int, array{locale:string, category:string, question:string, answer:string, keywords:array<int,string>}>
     */
    private function entries(): array
    {
        return [
            // ABOUT THE CENTRE
            [
                'locale' => 'en', 'category' => 'about-centre',
                'question' => 'What is Language Center?',
                'answer' => 'Language Center is presented on this website as a language-learning centre in Casablanca. Its programmes are designed for personal, academic and professional goals. For the courses currently open for registration, please check the published course catalogue.',
                'keywords' => ['Language Center', 'Casablanca', 'about the centre', 'language school', 'who are you'],
            ],
            [
                'locale' => 'fr', 'category' => 'about-centre',
                'question' => 'Qu’est-ce que Language Center ?',
                'answer' => 'Language Center est présenté sur ce site comme un centre de langues à Casablanca. Ses programmes s’adressent aux personnes ayant des objectifs personnels, académiques ou professionnels. Pour connaître les cours actuellement ouverts aux inscriptions, consultez le catalogue publié.',
                'keywords' => ['Language Center', 'Casablanca', 'présentation', 'centre de langues', 'école de langues'],
            ],
            [
                'locale' => 'ar', 'category' => 'about-centre',
                'question' => 'ما هو مركز Language Center؟',
                'answer' => 'يُقدَّم Language Center في هذا الموقع باعتباره مركزاً لتعليم اللغات في الدار البيضاء. تستهدف برامجه الأهداف الشخصية والدراسية والمهنية. لمعرفة الدورات المفتوحة حالياً للتسجيل، يرجى الاطلاع على قائمة الدورات المنشورة.',
                'keywords' => ['Language Center', 'الدار البيضاء', 'المركز', 'مدرسة اللغات', 'تعريف المركز'],
            ],

            // LANGUAGES AND CURRENT PROGRAMME PREVIEWS
            [
                'locale' => 'en', 'category' => 'languages-and-programmes',
                'question' => 'Which languages can I study?',
                'answer' => 'The current homepage displays English, French and German programme previews. The courses actually available for enrolment are the ones published in the Courses catalogue for this centre. Please check that catalogue or ask the team to confirm a specific language and intake.',
                'keywords' => ['languages', 'English', 'French', 'German', 'available language', 'programmes'],
            ],
            [
                'locale' => 'fr', 'category' => 'languages-and-programmes',
                'question' => 'Quelles langues puis-je apprendre ?',
                'answer' => 'La page d’accueil affiche actuellement des aperçus de programmes en anglais, en français et en allemand. Les cours réellement ouverts à l’inscription sont ceux qui sont publiés dans le catalogue du centre. Consultez ce catalogue ou demandez à l’équipe de confirmer une langue et une rentrée précises.',
                'keywords' => ['langues', 'anglais', 'français', 'allemand', 'programmes disponibles', 'cours'],
            ],
            [
                'locale' => 'ar', 'category' => 'languages-and-programmes',
                'question' => 'ما اللغات التي يمكنني تعلمها؟',
                'answer' => 'تعرض الصفحة الرئيسية حالياً نماذج لبرامج الإنجليزية والفرنسية والألمانية. أما الدورات المتاحة فعلياً للتسجيل فهي الدورات المنشورة في قائمة الدورات الخاصة بالمركز. راجع القائمة أو اطلب من الفريق تأكيد توفر لغة ودورة محددتين.',
                'keywords' => ['اللغات', 'الإنجليزية', 'الفرنسية', 'الألمانية', 'البرامج', 'الدورات المتاحة'],
            ],

            // ENGLISH PROGRAMME AREAS
            [
                'locale' => 'en', 'category' => 'programme-areas',
                'question' => 'Do you offer General English, Business English or exam preparation?',
                'answer' => 'The website presents General English, Business English and exam preparation as English programme areas. Availability, levels and start dates can change. Please use the published Courses catalogue to check which specific course is currently open.',
                'keywords' => ['General English', 'Business English', 'exam preparation', 'IELTS', 'TOEFL', 'English course'],
            ],
            [
                'locale' => 'fr', 'category' => 'programme-areas',
                'question' => 'Proposez-vous l’anglais général, l’anglais professionnel ou une préparation aux examens ?',
                'answer' => 'Le site présente l’anglais général, l’anglais professionnel et la préparation aux examens parmi les domaines de programmes en anglais. Les disponibilités, les niveaux et les dates de début peuvent varier. Consultez le catalogue publié pour vérifier les cours actuellement ouverts.',
                'keywords' => ['anglais général', 'anglais professionnel', 'préparation examens', 'IELTS', 'TOEFL', 'cours anglais'],
            ],
            [
                'locale' => 'ar', 'category' => 'programme-areas',
                'question' => 'هل تقدمون الإنجليزية العامة والإنجليزية للأعمال والتحضير للامتحانات؟',
                'answer' => 'يعرض الموقع الإنجليزية العامة والإنجليزية للأعمال والتحضير للامتحانات ضمن مجالات برامج اللغة الإنجليزية. قد يختلف توفر الدورات والمستويات وتواريخ البداية. يرجى مراجعة قائمة الدورات المنشورة لمعرفة البرامج المفتوحة حالياً.',
                'keywords' => ['الإنجليزية العامة', 'إنجليزية الأعمال', 'التحضير للامتحانات', 'IELTS', 'TOEFL', 'دورات الإنجليزية'],
            ],

            // FRENCH PROGRAMME AREAS
            [
                'locale' => 'en', 'category' => 'programme-areas',
                'question' => 'What French courses do you provide?',
                'answer' => 'The website describes French programmes for communication, academic and professional purposes. The exact levels and currently available classes are shown in the published Courses catalogue. Please check the catalogue for current enrolment options.',
                'keywords' => ['French', 'French communication', 'academic French', 'professional French', 'French classes'],
            ],
            [
                'locale' => 'fr', 'category' => 'programme-areas',
                'question' => 'Quels cours de français proposez-vous ?',
                'answer' => 'Le site présente des programmes de français axés sur la communication ainsi que les objectifs académiques et professionnels. Les niveaux et les classes actuellement disponibles figurent dans le catalogue publié. Consultez-le pour connaître les possibilités d’inscription.',
                'keywords' => ['français', 'communication', 'français académique', 'français professionnel', 'cours de français'],
            ],
            [
                'locale' => 'ar', 'category' => 'programme-areas',
                'question' => 'ما هي دورات اللغة الفرنسية لديكم؟',
                'answer' => 'يعرض الموقع برامج للفرنسية تركز على التواصل والأهداف الدراسية والمهنية. المستويات والفصول المتاحة حالياً تظهر في قائمة الدورات المنشورة. يرجى مراجعتها لمعرفة خيارات التسجيل الحالية.',
                'keywords' => ['الفرنسية', 'التواصل', 'الفرنسية الأكاديمية', 'الفرنسية المهنية', 'دروس الفرنسية'],
            ],

            // COURSE CATALOGUE
            [
                'locale' => 'en', 'category' => 'course-catalogue',
                'question' => 'Where can I see all available courses?',
                'answer' => 'Open the Courses page from the website navigation. The published catalogue is the source to check current course titles, levels, descriptions and any details released by the centre. If a course is not listed, contact the team before assuming that it is available.',
                'keywords' => ['course catalogue', 'all courses', 'available courses', 'Courses page', 'course list'],
            ],
            [
                'locale' => 'fr', 'category' => 'course-catalogue',
                'question' => 'Où puis-je consulter tous les cours disponibles ?',
                'answer' => 'Ouvrez la page « Cours » depuis le menu du site. Le catalogue publié est la référence pour les intitulés, les niveaux, les descriptions et les informations communiquées par le centre. Si un cours n’y figure pas, contactez l’équipe avant de considérer qu’il est disponible.',
                'keywords' => ['catalogue', 'tous les cours', 'cours disponibles', 'page cours', 'liste des cours'],
            ],
            [
                'locale' => 'ar', 'category' => 'course-catalogue',
                'question' => 'أين أجد جميع الدورات المتاحة؟',
                'answer' => 'افتح صفحة «الدورات» من قائمة الموقع. القائمة المنشورة هي المرجع لمعرفة أسماء الدورات والمستويات والأوصاف والتفاصيل التي أعلن عنها المركز. إذا لم تجد دورة معينة، تواصل مع الفريق قبل افتراض أنها متاحة.',
                'keywords' => ['قائمة الدورات', 'جميع الدورات', 'الدورات المتاحة', 'صفحة الدورات', 'البرامج'],
            ],

            // CHOOSING A LEVEL
            [
                'locale' => 'en', 'category' => 'levels-and-guidance',
                'question' => 'How do I choose the right language level?',
                'answer' => 'Start by reviewing the level and description shown on the course page. The centre team can explain the published levels and help you identify a suitable programme. Do not assume a level or placement result until the centre confirms it.',
                'keywords' => ['choose level', 'language level', 'beginner', 'intermediate', 'advanced', 'placement'],
            ],
            [
                'locale' => 'fr', 'category' => 'levels-and-guidance',
                'question' => 'Comment choisir le bon niveau de langue ?',
                'answer' => 'Commencez par consulter le niveau et la description indiqués sur la page du cours. L’équipe du centre peut vous expliquer les niveaux publiés et vous orienter vers un programme adapté. Ne considérez pas un niveau ou un résultat de positionnement comme confirmé avant validation du centre.',
                'keywords' => ['choisir niveau', 'niveau de langue', 'débutant', 'intermédiaire', 'avancé', 'positionnement'],
            ],
            [
                'locale' => 'ar', 'category' => 'levels-and-guidance',
                'question' => 'كيف أختار المستوى اللغوي المناسب لي؟',
                'answer' => 'ابدأ بمراجعة المستوى والوصف الموجودين في صفحة الدورة. يمكن لفريق المركز شرح المستويات المنشورة ومساعدتك في اختيار البرنامج المناسب. لا تعتبر أي مستوى أو نتيجة تحديد مستوى نهائية قبل تأكيد المركز.',
                'keywords' => ['اختيار المستوى', 'المستوى اللغوي', 'مبتدئ', 'متوسط', 'متقدم', 'تحديد المستوى'],
            ],

            // STUDY FORMAT
            [
                'locale' => 'en', 'category' => 'study-format',
                'question' => 'Can I study online or in person?',
                'answer' => 'Study formats depend on the centre and the selected course. Check the format shown in the published course details. If the format is not stated, ask the centre team to confirm the current option before registering.',
                'keywords' => ['online', 'in person', 'onsite', 'face to face', 'hybrid', 'study format'],
            ],
            [
                'locale' => 'fr', 'category' => 'study-format',
                'question' => 'Puis-je étudier en ligne ou en présentiel ?',
                'answer' => 'Les formats d’apprentissage dépendent du centre et du cours choisi. Vérifiez le format indiqué dans les détails du cours publié. S’il n’est pas précisé, demandez à l’équipe de confirmer l’option actuellement proposée avant votre inscription.',
                'keywords' => ['en ligne', 'présentiel', 'à distance', 'hybride', 'format', 'mode d’étude'],
            ],
            [
                'locale' => 'ar', 'category' => 'study-format',
                'question' => 'هل يمكنني الدراسة حضورياً أو عبر الإنترنت؟',
                'answer' => 'يعتمد نمط الدراسة على المركز والدورة المختارة. راجع نمط الدراسة الموضح في تفاصيل الدورة المنشورة. إذا لم يكن النمط مذكوراً، اطلب من فريق المركز تأكيد الخيار المتاح قبل التسجيل.',
                'keywords' => ['عن بعد', 'عبر الإنترنت', 'حضوري', 'حضورية', 'هجين', 'نمط الدراسة'],
            ],

            // FEES AND PRICING
            [
                'locale' => 'en', 'category' => 'fees-and-pricing',
                'question' => 'How much do the courses cost?',
                'answer' => 'Course fees can differ by programme. Check the price displayed on the relevant published course page. If no price is shown, the website does not provide a confirmed amount for that course; please contact the centre team for an official quote. The assistant must not estimate or invent a fee.',
                'keywords' => ['price', 'prices', 'cost', 'fees', 'tuition', 'how much', 'MAD', 'payment amount'],
            ],
            [
                'locale' => 'fr', 'category' => 'fees-and-pricing',
                'question' => 'Combien coûtent les cours ?',
                'answer' => 'Les tarifs peuvent varier selon le programme. Consultez le prix affiché sur la page du cours concerné. Si aucun tarif n’est indiqué, le site ne fournit pas de montant confirmé pour ce cours ; contactez l’équipe pour obtenir un devis officiel. L’assistant ne doit jamais estimer ni inventer un prix.',
                'keywords' => ['prix', 'tarif', 'coût', 'frais', 'combien', 'paiement', 'MAD'],
            ],
            [
                'locale' => 'ar', 'category' => 'fees-and-pricing',
                'question' => 'كم ثمن الدورات؟',
                'answer' => 'قد تختلف الرسوم حسب البرنامج. راجع السعر المعروض في صفحة الدورة المعنية. إذا لم يظهر السعر، فهذا يعني أن الموقع لا يعرض مبلغاً مؤكداً لهذه الدورة؛ تواصل مع فريق المركز للحصول على عرض رسمي. لا ينبغي للمساعد تخمين الثمن أو اختراعه.',
                'keywords' => ['الثمن', 'السعر', 'الأسعار', 'الرسوم', 'التكلفة', 'شحال', 'بشحال', 'MAD'],
            ],

            // SCHEDULES
            [
                'locale' => 'en', 'category' => 'class-schedules',
                'question' => 'What are the class days and schedules?',
                'answer' => 'Class days and times depend on the selected course and the groups currently open. Check the published schedule or course details. If a time is not displayed, contact the centre team for confirmation; the assistant must not create a timetable.',
                'keywords' => ['schedule', 'timetable', 'class days', 'class times', 'when', 'hours', 'weekend'],
            ],
            [
                'locale' => 'fr', 'category' => 'class-schedules',
                'question' => 'Quels sont les jours et les horaires des cours ?',
                'answer' => 'Les jours et les heures dépendent du cours choisi et des groupes actuellement ouverts. Consultez les horaires ou les détails publiés du cours. Si un horaire n’est pas affiché, contactez l’équipe pour confirmation ; l’assistant ne doit pas inventer un emploi du temps.',
                'keywords' => ['horaires', 'emploi du temps', 'jours de cours', 'heures', 'week-end', 'planning'],
            ],
            [
                'locale' => 'ar', 'category' => 'class-schedules',
                'question' => 'ما هي أيام الدراسة ومواعيد الحصص؟',
                'answer' => 'تختلف أيام الدراسة والمواعيد حسب الدورة والمجموعات المفتوحة حالياً. راجع الجدول أو تفاصيل الدورة المنشورة. إذا لم يظهر موعد محدد، تواصل مع فريق المركز للتأكيد؛ لا ينبغي للمساعد إنشاء مواعيد من عنده.',
                'keywords' => ['مواعيد', 'أيام الدراسة', 'أوقات الحصص', 'الجدول', 'وقتاش', 'نهار', 'الصباح', 'المساء'],
            ],

            // COURSE DURATION
            [
                'locale' => 'en', 'category' => 'course-duration',
                'question' => 'How long does a course last?',
                'answer' => 'Course duration is specific to each programme. Check the duration or total learning hours in the published course details. If the course page does not state a duration, ask the centre team rather than relying on a general estimate.',
                'keywords' => ['duration', 'length', 'how long', 'hours', 'weeks', 'months'],
            ],
            [
                'locale' => 'fr', 'category' => 'course-duration',
                'question' => 'Quelle est la durée d’un cours ?',
                'answer' => 'La durée dépend de chaque programme. Consultez la durée ou le volume horaire indiqué dans les détails du cours publié. Si la page ne précise pas cette information, demandez-la à l’équipe au lieu de vous fier à une estimation générale.',
                'keywords' => ['durée', 'volume horaire', 'heures', 'semaines', 'mois', 'combien de temps'],
            ],
            [
                'locale' => 'ar', 'category' => 'course-duration',
                'question' => 'كم تستغرق مدة الدورة؟',
                'answer' => 'تختلف مدة الدراسة حسب كل برنامج. راجع المدة أو عدد الساعات الموضح في تفاصيل الدورة المنشورة. إذا لم تذكر الصفحة هذه المعلومة، اطلبها من فريق المركز بدلاً من الاعتماد على تقدير عام.',
                'keywords' => ['مدة الدورة', 'المدة', 'عدد الساعات', 'أسابيع', 'أشهر', 'شحال كتدوم'],
            ],

            // REGISTRATION PROCESS
            [
                'locale' => 'en', 'category' => 'registration',
                'question' => 'How do I register for a course?',
                'answer' => 'The website describes three steps: choose a course, submit the pre-registration request, and wait for the centre team to contact you about the next steps. Your registration is confirmed only after the centre completes its confirmation process.',
                'keywords' => ['register', 'registration', 'enrol', 'enrolment', 'sign up', 'pre-registration', 'apply'],
            ],
            [
                'locale' => 'fr', 'category' => 'registration',
                'question' => 'Comment m’inscrire à un cours ?',
                'answer' => 'Le site présente trois étapes : choisissez un cours, envoyez une demande de préinscription, puis attendez que l’équipe du centre vous contacte pour la suite. Votre inscription n’est confirmée qu’après la procédure de validation du centre.',
                'keywords' => ['inscription', 's’inscrire', 'préinscription', 'inscrire', 'demande', 'candidature'],
            ],
            [
                'locale' => 'ar', 'category' => 'registration',
                'question' => 'كيف أسجل في إحدى الدورات؟',
                'answer' => 'يوضح الموقع ثلاث خطوات: اختر الدورة، ثم أرسل طلب التسجيل المسبق، وبعد ذلك انتظر تواصل فريق المركز معك لإبلاغك بالخطوات التالية. لا يصبح التسجيل مؤكداً إلا بعد استكمال إجراءات التأكيد لدى المركز.',
                'keywords' => ['التسجيل', 'أسجل', 'التسجيل المسبق', 'طلب التسجيل', 'الانخراط', 'نسجل'],
            ],

            // PRE-REGISTRATION IS NOT A GUARANTEED PLACE
            [
                'locale' => 'en', 'category' => 'pre-registration',
                'question' => 'Does pre-registration guarantee my place?',
                'answer' => 'No. Pre-registration is an initial request, not a confirmed seat. The centre team will contact you to discuss availability, schedules, fees and the confirmation process.',
                'keywords' => ['pre-registration', 'guarantee', 'reserved place', 'seat', 'confirmed', 'availability'],
            ],
            [
                'locale' => 'fr', 'category' => 'pre-registration',
                'question' => 'La préinscription garantit-elle ma place ?',
                'answer' => 'Non. La préinscription est une première demande et ne confirme pas une place. L’équipe du centre vous contactera pour discuter des disponibilités, des horaires, des tarifs et de la procédure de confirmation.',
                'keywords' => ['préinscription', 'garantit', 'place', 'réservation', 'confirmation', 'disponibilité'],
            ],
            [
                'locale' => 'ar', 'category' => 'pre-registration',
                'question' => 'هل يضمن التسجيل المسبق حصولي على مقعد؟',
                'answer' => 'لا. التسجيل المسبق مجرد طلب أولي ولا يعني تأكيد المقعد. سيتواصل معك فريق المركز لمناقشة المقاعد المتاحة والمواعيد والرسوم وإجراءات التأكيد.',
                'keywords' => ['التسجيل المسبق', 'ضمان المقعد', 'مقعد', 'الحجز', 'تأكيد التسجيل', 'المقاعد المتاحة'],
            ],

            // DOCUMENTS AND PREREQUISITES
            [
                'locale' => 'en', 'category' => 'admission-requirements',
                'question' => 'Which documents do I need for registration?',
                'answer' => 'The current public website does not publish one universal document checklist for every course. Please contact the centre team and mention the course you want to join so they can confirm the exact documents required. Do not send identity documents in this chat.',
                'keywords' => ['documents', 'paperwork', 'requirements', 'ID', 'identity', 'registration documents'],
            ],
            [
                'locale' => 'fr', 'category' => 'admission-requirements',
                'question' => 'Quels documents faut-il fournir pour l’inscription ?',
                'answer' => 'Le site public actuel ne publie pas de liste unique de documents valable pour tous les cours. Contactez l’équipe en précisant le cours souhaité afin qu’elle vous confirme les pièces exactes à fournir. N’envoyez pas de pièce d’identité dans cette conversation.',
                'keywords' => ['documents', 'dossier', 'pièce d’identité', 'conditions', 'inscription', 'justificatifs'],
            ],
            [
                'locale' => 'ar', 'category' => 'admission-requirements',
                'question' => 'ما الوثائق المطلوبة للتسجيل؟',
                'answer' => 'الموقع الحالي لا يعرض قائمة موحدة بالوثائق المطلوبة لجميع الدورات. تواصل مع فريق المركز واذكر الدورة التي ترغب فيها ليؤكد لك الوثائق المطلوبة بدقة. لا ترسل وثائق الهوية داخل هذه المحادثة.',
                'keywords' => ['الوثائق', 'الأوراق', 'المستندات', 'المطلوبة', 'وثيقة الهوية', 'التسجيل'],
            ],

            // PREREQUISITES
            [
                'locale' => 'en', 'category' => 'admission-requirements',
                'question' => 'Do I need previous language experience to join?',
                'answer' => 'Entry requirements depend on the selected course and level. Review the prerequisites shown on the course page, or contact the centre team if they are not listed. The assistant cannot assess your personal level from this question alone.',
                'keywords' => ['prerequisite', 'previous experience', 'beginner', 'start from zero', 'entry requirement'],
            ],
            [
                'locale' => 'fr', 'category' => 'admission-requirements',
                'question' => 'Faut-il avoir déjà étudié la langue pour s’inscrire ?',
                'answer' => 'Les conditions d’accès dépendent du cours et du niveau choisi. Consultez les prérequis indiqués sur la page du cours ou contactez l’équipe s’ils ne sont pas précisés. L’assistant ne peut pas évaluer votre niveau personnel à partir de cette seule question.',
                'keywords' => ['prérequis', 'expérience', 'débutant', 'commencer', 'niveau requis'],
            ],
            [
                'locale' => 'ar', 'category' => 'admission-requirements',
                'question' => 'هل أحتاج إلى خبرة سابقة في اللغة للانضمام؟',
                'answer' => 'تختلف شروط الالتحاق حسب الدورة والمستوى المختار. راجع المتطلبات الموضحة في صفحة الدورة، أو تواصل مع فريق المركز إذا لم تكن مذكورة. لا يستطيع المساعد تحديد مستواك الشخصي اعتماداً على هذا السؤال وحده.',
                'keywords' => ['خبرة سابقة', 'مبتدئ', 'من الصفر', 'شروط الالتحاق', 'المتطلبات', 'المستوى'],
            ],

            // TEACHERS
            [
                'locale' => 'en', 'category' => 'teaching-team',
                'question' => 'Who teaches the language courses?',
                'answer' => 'The website describes the centre’s teachers as qualified and experienced. For the name, profile or availability of a specific teacher, please contact the centre team; the public homepage does not list individual teacher assignments.',
                'keywords' => ['teachers', 'instructors', 'staff', 'teacher experience', 'qualified teachers'],
            ],
            [
                'locale' => 'fr', 'category' => 'teaching-team',
                'question' => 'Qui enseigne les cours de langues ?',
                'answer' => 'Le site présente les enseignants du centre comme qualifiés et expérimentés. Pour connaître le nom, le profil ou la disponibilité d’un enseignant précis, contactez l’équipe ; la page d’accueil ne publie pas les affectations individuelles.',
                'keywords' => ['enseignants', 'professeurs', 'équipe pédagogique', 'enseignants qualifiés', 'expérience'],
            ],
            [
                'locale' => 'ar', 'category' => 'teaching-team',
                'question' => 'من يدرّس دورات اللغات؟',
                'answer' => 'يصف الموقع المدرسين بأنهم مؤهلون وذوو خبرة. لمعرفة اسم مدرس معين أو سيرته أو مدى توفره، يرجى التواصل مع فريق المركز؛ فالصفحة الرئيسية لا تعرض توزيع المدرسين على الدورات.',
                'keywords' => ['المدرسون', 'الأساتذة', 'فريق التدريس', 'مدرسون مؤهلون', 'خبرة'],
            ],

            // STUDENT PORTAL
            [
                'locale' => 'en', 'category' => 'student-portal',
                'question' => 'How do I access the Student Portal?',
                'answer' => 'You can access the Student Portal after the centre confirms your enrolment and activates your account. If your enrolment has been confirmed but you cannot sign in, contact the centre team for account assistance. The public assistant cannot view or change your private account.',
                'keywords' => ['student portal', 'login', 'sign in', 'student account', 'access courses', 'account activated'],
            ],
            [
                'locale' => 'fr', 'category' => 'student-portal',
                'question' => 'Comment accéder à l’espace étudiant ?',
                'answer' => 'Vous pourrez accéder à l’espace étudiant après la confirmation de votre inscription et l’activation de votre compte par le centre. Si votre inscription est confirmée mais que vous ne pouvez pas vous connecter, contactez l’équipe pour obtenir de l’aide. L’assistant public ne peut pas consulter ni modifier votre compte privé.',
                'keywords' => ['espace étudiant', 'connexion', 'se connecter', 'compte étudiant', 'accès aux cours', 'activation'],
            ],
            [
                'locale' => 'ar', 'category' => 'student-portal',
                'question' => 'كيف أدخل إلى بوابة الطالب؟',
                'answer' => 'يمكنك الدخول إلى بوابة الطالب بعد أن يؤكد المركز تسجيلك ويفعّل حسابك. إذا تم تأكيد التسجيل ولم تستطع الدخول، تواصل مع فريق المركز للمساعدة في الحساب. لا يستطيع المساعد العام الاطلاع على حسابك الخاص أو تعديله.',
                'keywords' => ['بوابة الطالب', 'حساب الطالب', 'تسجيل الدخول', 'الدخول إلى الدروس', 'تفعيل الحساب'],
            ],

            // LOCATION
            [
                'locale' => 'en', 'category' => 'location-and-contact',
                'question' => 'Where is the language centre located?',
                'answer' => 'The current homepage identifies the centre with Casablanca. It does not show a verified street address in the content used for this FAQ pack. Please use the official Contact section or ask the centre team for the exact location before visiting.',
                'keywords' => ['location', 'address', 'where', 'Casablanca', 'map', 'directions'],
            ],
            [
                'locale' => 'fr', 'category' => 'location-and-contact',
                'question' => 'Où se trouve le centre de langues ?',
                'answer' => 'La page d’accueil actuelle situe le centre à Casablanca. Le contenu utilisé pour cette FAQ ne fournit pas d’adresse postale vérifiée. Consultez la rubrique Contact ou demandez à l’équipe l’adresse exacte avant de vous déplacer.',
                'keywords' => ['adresse', 'localisation', 'où', 'Casablanca', 'plan', 'itinéraire'],
            ],
            [
                'locale' => 'ar', 'category' => 'location-and-contact',
                'question' => 'أين يوجد مركز اللغات؟',
                'answer' => 'تحدد الصفحة الرئيسية الحالية موقع المركز في الدار البيضاء، لكنها لا تعرض عنواناً شارعياً مؤكداً ضمن المعلومات المتاحة لهذا الملف. يرجى مراجعة قسم التواصل أو طلب العنوان الدقيق من فريق المركز قبل الزيارة.',
                'keywords' => ['الموقع', 'العنوان', 'أين', 'الدار البيضاء', 'الخريطة', 'الاتجاهات'],
            ],

            // OPENING HOURS
            [
                'locale' => 'en', 'category' => 'location-and-contact',
                'question' => 'What are the centre opening hours?',
                'answer' => 'The current public homepage does not publish confirmed reception opening hours. Please contact the centre team before visiting. Class schedules and reception hours are not necessarily the same.',
                'keywords' => ['opening hours', 'working hours', 'office hours', 'open', 'close', 'reception'],
            ],
            [
                'locale' => 'fr', 'category' => 'location-and-contact',
                'question' => 'Quels sont les horaires d’ouverture du centre ?',
                'answer' => 'La page publique actuelle ne publie pas d’horaires d’accueil confirmés. Contactez l’équipe avant de vous déplacer. Les horaires des cours ne correspondent pas nécessairement aux horaires d’accueil.',
                'keywords' => ['horaires d’ouverture', 'heures de travail', 'accueil', 'ouvert', 'fermé'],
            ],
            [
                'locale' => 'ar', 'category' => 'location-and-contact',
                'question' => 'ما هي أوقات عمل المركز؟',
                'answer' => 'الصفحة العامة الحالية لا تنشر أوقات استقبال مؤكدة. يرجى التواصل مع فريق المركز قبل الحضور. أوقات الحصص الدراسية ليست بالضرورة هي نفسها أوقات استقبال الزوار.',
                'keywords' => ['أوقات العمل', 'ساعات العمل', 'متى يفتح', 'متى يغلق', 'الاستقبال'],
            ],

            // CERTIFICATES AND EXAMS
            [
                'locale' => 'en', 'category' => 'certificates-and-assessment',
                'question' => 'Will I receive a certificate after the course?',
                'answer' => 'The public homepage does not state a single certificate policy for every programme. Certificate availability and conditions must be confirmed from the specific course details or directly with the centre team. The assistant must not promise a certificate unless the course information confirms it.',
                'keywords' => ['certificate', 'certification', 'diploma', 'proof of completion', 'course completion'],
            ],
            [
                'locale' => 'fr', 'category' => 'certificates-and-assessment',
                'question' => 'Est-ce que je recevrai un certificat à la fin du cours ?',
                'answer' => 'La page publique ne définit pas une politique de certification unique pour tous les programmes. La disponibilité et les conditions d’un certificat doivent être vérifiées dans les détails du cours ou auprès de l’équipe. L’assistant ne doit pas promettre un certificat sans confirmation.',
                'keywords' => ['certificat', 'certification', 'diplôme', 'attestation', 'fin de formation'],
            ],
            [
                'locale' => 'ar', 'category' => 'certificates-and-assessment',
                'question' => 'هل أحصل على شهادة بعد انتهاء الدورة؟',
                'answer' => 'الصفحة العامة لا تحدد سياسة موحدة للشهادات في جميع البرامج. يجب التأكد من توفر الشهادة وشروطها من تفاصيل الدورة المعنية أو مباشرة من فريق المركز. لا ينبغي للمساعد أن يعدك بشهادة دون وجود تأكيد منشور.',
                'keywords' => ['شهادة', 'شهادات', 'دبلوم', 'إثبات إتمام', 'نهاية الدورة'],
            ],

            // CANCELLATIONS AND REFUNDS
            [
                'locale' => 'en', 'category' => 'policies-and-support',
                'question' => 'Can I cancel a course or get a refund?',
                'answer' => 'The current public website does not publish a verified cancellation or refund policy. Please contact the centre team and request the applicable written terms before making a payment or cancelling an enrolment. The assistant must not promise a refund or exception.',
                'keywords' => ['cancel', 'cancellation', 'refund', 'money back', 'withdraw', 'withdrawal'],
            ],
            [
                'locale' => 'fr', 'category' => 'policies-and-support',
                'question' => 'Puis-je annuler un cours ou obtenir un remboursement ?',
                'answer' => 'Le site public actuel ne publie pas de politique vérifiée d’annulation ou de remboursement. Contactez l’équipe et demandez les conditions écrites applicables avant tout paiement ou toute annulation. L’assistant ne doit pas promettre un remboursement ni une exception.',
                'keywords' => ['annuler', 'annulation', 'remboursement', 'être remboursé', 'se désister'],
            ],
            [
                'locale' => 'ar', 'category' => 'policies-and-support',
                'question' => 'هل يمكنني إلغاء الدورة أو استرجاع المبلغ؟',
                'answer' => 'الموقع العام الحالي لا ينشر سياسة مؤكدة للإلغاء أو استرجاع الأموال. تواصل مع فريق المركز واطلب الشروط المكتوبة المعمول بها قبل الدفع أو إلغاء التسجيل. لا ينبغي للمساعد أن يَعِد باسترجاع المبلغ أو باستثناء غير مؤكد.',
                'keywords' => ['إلغاء', 'إلغاء الدورة', 'استرجاع', 'استرداد الأموال', 'استرجاع المبلغ', 'الانسحاب'],
            ],

            // CHANGING A COURSE
            [
                'locale' => 'en', 'category' => 'policies-and-support',
                'question' => 'Can I change my course after pre-registering?',
                'answer' => 'A pre-registration request is not a confirmed enrolment. Contact the centre team and explain which course you selected and which course you would prefer. The team must confirm whether a change is possible and whether a place is available.',
                'keywords' => ['change course', 'switch course', 'different course', 'modify application', 'pre-registration change'],
            ],
            [
                'locale' => 'fr', 'category' => 'policies-and-support',
                'question' => 'Puis-je changer de cours après ma préinscription ?',
                'answer' => 'Une demande de préinscription ne constitue pas encore une inscription confirmée. Contactez l’équipe en indiquant le cours choisi et celui que vous souhaitez suivre. Le centre doit confirmer si le changement est possible et si une place est disponible.',
                'keywords' => ['changer de cours', 'modifier le choix', 'autre cours', 'modifier la demande', 'préinscription'],
            ],
            [
                'locale' => 'ar', 'category' => 'policies-and-support',
                'question' => 'هل يمكنني تغيير الدورة بعد التسجيل المسبق؟',
                'answer' => 'طلب التسجيل المسبق لا يعني أن التسجيل أصبح مؤكداً. تواصل مع فريق المركز واشرح الدورة التي اخترتها والدورة التي ترغب في الانتقال إليها. يجب على المركز تأكيد إمكانية التغيير وتوفر مقعد.',
                'keywords' => ['تغيير الدورة', 'تبديل الدورة', 'تعديل الطلب', 'دورة أخرى', 'التسجيل المسبق'],
            ],

            // CONTACT
            [
                'locale' => 'en', 'category' => 'location-and-contact',
                'question' => 'How can I contact the centre team?',
                'answer' => 'Use the official Contact section on the website or the phone and email details displayed in the centre’s verified contact information. The current website source used for this FAQ pack does not provide a confirmed phone number or email address, so the assistant must not invent one.',
                'keywords' => ['contact', 'phone', 'telephone', 'email', 'e-mail', 'WhatsApp', 'talk to staff'],
            ],
            [
                'locale' => 'fr', 'category' => 'location-and-contact',
                'question' => 'Comment contacter l’équipe du centre ?',
                'answer' => 'Utilisez la rubrique Contact du site ou les coordonnées téléphoniques et l’adresse e-mail figurant dans les informations officielles vérifiées du centre. La source actuelle de ce pack ne fournit pas de numéro ni d’adresse e-mail confirmés ; l’assistant ne doit pas en inventer.',
                'keywords' => ['contact', 'téléphone', 'numéro', 'e-mail', 'courriel', 'WhatsApp', 'parler à un membre'],
            ],
            [
                'locale' => 'ar', 'category' => 'location-and-contact',
                'question' => 'كيف أتواصل مع فريق المركز؟',
                'answer' => 'استخدم قسم التواصل في الموقع أو رقم الهاتف والبريد الإلكتروني الموجودين ضمن بيانات الاتصال الرسمية والمؤكدة للمركز. المصدر الحالي لهذا الملف لا يتضمن رقماً أو بريداً إلكترونياً مؤكداً، لذلك لا ينبغي للمساعد اختراع أي بيانات اتصال.',
                'keywords' => ['التواصل', 'اتصل', 'الهاتف', 'رقم الهاتف', 'البريد الإلكتروني', 'واتساب', 'موظف'],
            ],

            // LEARNING EXPERIENCE AND CENTRE BENEFITS
            [
                'locale' => 'en', 'category' => 'learning-experience',
                'question' => 'Why should I choose this language centre?',
                'answer' => 'The website highlights qualified and experienced teachers, programmes adapted to personal, academic and professional goals, flexible study options depending on the course, and ongoing learner support. The exact teaching team and options depend on the programme you choose; contact the centre if you need details about a specific class.',
                'keywords' => ['why choose', 'benefits', 'teaching approach', 'learning experience', 'support', 'qualified teachers'],
            ],
            [
                'locale' => 'fr', 'category' => 'learning-experience',
                'question' => 'Pourquoi choisir ce centre de langues ?',
                'answer' => 'Le site met en avant des enseignants qualifiés et expérimentés, des programmes adaptés aux objectifs personnels, académiques et professionnels, des formats flexibles selon les cours et un accompagnement des apprenants. L’équipe et les options exactes dépendent du programme choisi ; contactez le centre pour obtenir des précisions sur une classe précise.',
                'keywords' => ['pourquoi choisir', 'avantages', 'approche pédagogique', 'expérience', 'accompagnement', 'enseignants qualifiés'],
            ],
            [
                'locale' => 'ar', 'category' => 'learning-experience',
                'question' => 'لماذا أختار هذا المركز لتعلم اللغات؟',
                'answer' => 'يبرز الموقع توفر مدرسين مؤهلين وذوي خبرة، وبرامج تناسب الأهداف الشخصية والدراسية والمهنية، وخيارات دراسة مرنة حسب الدورة، ومواكبة للمتعلمين. يختلف الفريق والخيارات الدقيقة حسب البرنامج المختار؛ تواصل مع المركز لمعرفة تفاصيل فصل معين.',
                'keywords' => ['لماذا أختار', 'مميزات المركز', 'طريقة التدريس', 'تجربة التعلم', 'المواكبة', 'مدرسون مؤهلون'],
            ],

            // THE ASSISTANT'S ROLE AND LIMITS
            [
                'locale' => 'en', 'category' => 'assistant-scope',
                'question' => 'What can the virtual assistant help me with?',
                'answer' => 'I am the virtual information assistant for this language centre. I can help you find published information about programmes, course levels, formats, registration steps and centre guidance. I cannot confirm an unpublished fee or schedule, access private student records, accept payments or guarantee a place; for those matters I will direct you to the centre team.',
                'keywords' => ['assistant', 'virtual assistant', 'chatbot', 'what can you do', 'help', 'capabilities', 'limitations'],
            ],
            [
                'locale' => 'fr', 'category' => 'assistant-scope',
                'question' => 'Que peut faire l’assistant virtuel ?',
                'answer' => 'Je suis l’assistant d’information virtuel de ce centre de langues. Je peux vous aider à trouver les informations publiées sur les programmes, les niveaux, les formats, les étapes de préinscription et l’accompagnement. Je ne peux pas confirmer un tarif ou un horaire non publié, consulter un dossier étudiant privé, accepter un paiement ni garantir une place ; je vous orienterai alors vers l’équipe.',
                'keywords' => ['assistant virtuel', 'chatbot', 'aide', 'fonctionnalités', 'limites', 'que pouvez-vous faire'],
            ],
            [
                'locale' => 'ar', 'category' => 'assistant-scope',
                'question' => 'ما الذي يستطيع المساعد الافتراضي مساعدتي فيه؟',
                'answer' => 'أنا المساعد الافتراضي للمعلومات الخاصة بمركز اللغات. أساعدك في العثور على المعلومات المنشورة حول البرامج والمستويات وأنماط الدراسة وخطوات التسجيل والإرشاد. لا أستطيع تأكيد سعر أو موعد غير منشور، أو الاطلاع على ملفات الطلاب الخاصة، أو قبول المدفوعات، أو ضمان مقعد؛ في هذه الحالات أوجهك إلى فريق المركز.',
                'keywords' => ['المساعد الافتراضي', 'الشات بوت', 'ماذا تستطيع', 'دور المساعد', 'المساعدة', 'حدود المساعد'],
            ],

            // PRIVACY AND STUDENT RECORDS
            [
                'locale' => 'en', 'category' => 'privacy-and-student-support',
                'question' => 'Can the assistant check my grades, attendance or student account?',
                'answer' => 'No. This public assistant only provides public centre information. It cannot access private student accounts, grades, attendance, payments or personal records. Please sign in to the Student Portal or contact the centre through its official channel for account-specific help.',
                'keywords' => ['grades', 'marks', 'attendance', 'student record', 'private account', 'payment record'],
            ],
            [
                'locale' => 'fr', 'category' => 'privacy-and-student-support',
                'question' => 'L’assistant peut-il consulter mes notes, mes absences ou mon compte étudiant ?',
                'answer' => 'Non. Cet assistant public fournit uniquement des informations générales sur le centre. Il ne peut pas consulter les comptes privés, les notes, les absences, les paiements ni les dossiers personnels. Connectez-vous à l’espace étudiant ou contactez le centre par un canal officiel pour une demande liée à votre compte.',
                'keywords' => ['notes', 'résultats', 'absences', 'compte étudiant', 'dossier personnel', 'paiement'],
            ],
            [
                'locale' => 'ar', 'category' => 'privacy-and-student-support',
                'question' => 'هل يستطيع المساعد الاطلاع على نقاطي أو غياباتي أو حسابي؟',
                'answer' => 'لا. هذا المساعد العام يقدم معلومات المركز المتاحة للجمهور فقط. لا يستطيع الاطلاع على الحسابات الخاصة أو النقط أو الغياب أو المدفوعات أو الملفات الشخصية. ادخل إلى بوابة الطالب أو تواصل مع المركز عبر قناة رسمية لأي طلب يتعلق بحسابك.',
                'keywords' => ['النقط', 'النتائج', 'الغياب', 'حساب الطالب', 'الملف الشخصي', 'المدفوعات'],
            ],
        ];
    }
}
