# تدقيق عميق: المساعد العام وقناة واتساب — الأسباب الجذرية والإصلاحات

- التاريخ: 2026-12-30
- الفرع المدقَّق: `feat/public-assistant-whatsapp` عند `8de19c9` (قاعدة هذا الفرع `arena/5861bc78-ecole`)
- النطاق: فحص ملفًا ملفًا لجميع ملفات التطبيق (759 ملفًا، باستثناء نسختي مهارات الوكيل `backend/.agents` و`backend/.claude` وعددها 70 ملف توثيق)، مع تعمّق خاص في 40 ملفًا تقع على مسار المساعد العام وواتساب من الطرفين (Laravel + Next.js)، لأن المشاكل الخمس الأولى كلها في هذا المسار.

## منهجية التحقق

- قراءة الكود سطرًا سطرًا في المتحكمات والخدمات والمهام (Jobs) والمسارات والمكونات الأمامية والاختبارات والهجرات.
- إعادة إنتاج سلوكي بتشغيل PHP 8.4.25 فعليًا (WASM) على الكود الحقيقي، لا بمحاكاة ذهنية.
- فحص صياغي (parse) حقيقي بمكافئ `php -l` على كامل الفروع.
- تشغيل اختبارات الواجهة الأمامية (`node --test`) و`tsc` و`eslint` للملفات المعدّلة.
- اختبارات PHPUnit الباك إند لم تُشغَّل محليًا (لا توجد `vendor/` وشبكة البيئة لا تسمح بـPackagist)؛ هي مكتوبة لتُشغَّل في CI (PHP 8.4 / SQLite + MySQL كما في `.github/workflows/ci.yml`). كل ادعاءات السلوك أدناه تحقّق منها التشغيل الفعلي حيثما أمكن.

## خريطة المشروع (مختصرة)

| الطبقة | الموضع | الدور |
|---|---|---|
| مسارات API | `backend/routes/api.php` (1135 سطرًا) | كل نقاط الدخول؛ مسار المساعد العام عند الأسطر 73–75 قبل الإصلاح |
| متحكمات عامة | `backend/app/Http/Controllers/Api/PublicAssistantController.php`، `WhatsAppWebhookController.php` | محادثة الموقع (كوكي HttpOnly)، استقبال هوك واتساب |
| متحكمات إدارة | `CenterAdminAssistantController.php`، `CenterAdminWhatsAppController.php` | أسئلة شائعة، صندوق التحويل، إعداد قناة واتساب |
| محرك الإجابة | `backend/app/Services/Assistant/*` | استرجاع معرفات موثقة (FAQ/دورات)، وقرار التحويل لموظف، ولغة المحادثة، ونموذج Gemini الاختياري (معطّل افتراضيًا) |
| مهام الطابور | `backend/app/Jobs/ProcessInboundWhatsAppMessage.php`، `SendWhatsAppMessage.php`، `ProcessWhatsAppMessageStatus.php` | معالجة وارد واتساب وإرسال وإتاحة على طابور `whatsapp` |
| نماذج وبيانات | `AssistantConversation`، `AssistantMessage`، `CenterWhatsAppChannel`، `CenterFaq` | نصوص مشفرة، حالات: `bot/human_handoff/closed` |
| أوامر مجدولة | `RecoverStaleAssistantMessages`، `PruneAssistantConversations` في `backend/routes/console.php` | استرداد + احتفاظ 30 يومًا |
| واجهة الزائر | `frontend/components/assistant/chat-widget.tsx` + `frontend/lib/assistant-locale.mjs` | ودجت محادثة عبر إعادة كتابة Next.js |
| واجهة الإدارة | `frontend/components/admin/assistant/*` + `frontend/lib/admin-assistant.ts` | صندوق تحويل + أسئلة + إعداد واتساب |
| البروكسي | `frontend/next.config.ts` (`rewrites: /api/:path*`)، `frontend/proxy.ts` | تمرير `/api` إلى Laravel؛ الميدل وير لا يغطي `/api` |

---

## المشكلة 2 — حدّ الرسائل مشترك بين الزوار (429 بعد 10 طلبات لغيرك)

### الأعراض
زائر جديد يُحجب فورًا بخطأ 429 لأن زائرًا آخر استهلك الحصة كاملة.

### السبب الجذري (ثلاثة أجزاء متكاملة)
1. **المسار يحدّد 10 طلبات/دقيقة بالمحدّد الافتراضي** — قبل الإصلاح: `backend/routes/api.php:73-75` فيه `->middleware('throttle:10,1')`. محدّد Laravel الافتراضي يبني مفتاحه من (المسار + IP العميل).
2. **كل الزوار يظهرون من عنوان واحد**: الواجهة تصل Laravel عبر `rewrites` في `frontend/next.config.ts` (`/api/:path*` → أصل Laravel). عنوان TCP الذي يراه Laravel هو عنوان خادم Next.js نفسه، لا عنوان المتصفح.
3. **Laravel لا يثق بأي بروكسي**: `backend/bootstrap/app.php` (قبل الإصلاح) لا يستدعي `trustProxies` إطلاقًا، فلا يُقرأ `X-Forwarded-For` أصلًا، و`$request->ip()` يعيد عنوان البروكسي. النتيجة: سطل (bucket) واحد من 10 لكل الزوار خلف البروكسي — وهو حرفيًا ما حدث في التجربة. (تأثير جانبي إيجابي للإصلاح: مفتاح تخديد تسجيل الدخول في `LoginRequest.php:91` يستخدم `ip()` أيضًا، فيستفيد تلقائيًا.)

### الإصلاح المنفّذ في هذا الفرع
- `backend/bootstrap/app.php`: تفعيل `trustProxies` من البيئة `TRUSTED_PROXIES` (افتراضي `*` لأن نشر Laravel يكون خلف بروكسي Next.js؛ وثّقنا تقييده بعناوين البروكسي عند وصول مباشر محتمل).
- `backend/app/Providers/AppServiceProvider.php`: محدّدان مسمّيان:
  - `public-assistant` = 10/دقيقة (نفس الحصة المقصودة، لكن لكل زائر)،
  - `public-assistant-read` = 60/دقيقة لنقطة قراءة ردود الموظفين.
  المفتاح = المركز + IP العميل المحلول + بصمة مجزّأة (SHA-256 مختصرة) لكوكي المحادثة إن وُجد، فينفصل حتى الزوار خلف NAT واحد بعد قيام محادثتهم.
- `backend/routes/api.php`: استبدال `throttle:10,1` بالمحدّد المسمّى.
- `backend/.env.example`: توثيق `TRUSTED_PROXIES=*`.
- اختبار جديد: `test_assistant_throttle_limits_each_visitor_behind_the_proxy_not_the_shared_proxy_ip` في `PublicAssistantTest` — زائر يستهلك 10 ثم 429، وزائر آخر خلف نفس البروكسي (`REMOTE_ADDR` واحد، `X-Forwarded-For` مختلف) ينجح.

### تحقق تشغيلي مطلوب عند النشر
تأكد أن بروكسي Next.js يمرّر `X-Forwarded-For` (السلوك الافتراضي لخادم Next عند إعادة الكتابة): أرسل طلبين من شبكتين مختلفتين وراقب أن سجلّي التخديد منفصلان. إن نُشر Laravel خلف CDN إضافي، أضف عناوينه إلى `TRUSTED_PROXIES`.

> ملاحظة واجهة: الودجت يعرض رسالة عامة عند 429 (`Service temporarily unavailable`) دون قراءة `Retry-After`. مقبولة تشغيليًا لكنها تجربة ضعيفة؛ لم تُغيَّر هنا لتقليل النطاق.

---

## المشكلة 3 — التحويل إلى موظف لا ردّ فيه

### الأعراض
عند طلب «أريد موظفًا» يتوقف البوت، لكن الموظف لا يصله إشعار ولا توجد وسيلة للرد من النظام.

### السبب الجذري (غياب كامل للطرف الآخر من الحلقة)
1. **الصندوق كان عرضًا فقط**: النص في `assistant-conversation-inbox.tsx` (قبل الإصلاح) يقول حرفيًا: *«Staff replies are sent using the center's human communication process, not from this screen»* — ووثيقة `backend/docs/public-assistant.md` نفسها تعترف: «the inbox does not yet send staff replies» و«does not send staff notifications».
2. **لا توجد نقطة نهاية ردّ**: `CenterAdminAssistantController` فيه قوائم وعرض وتغيير حالة فقط؛ لا `store message` إطلاقًا. و`lib/admin-assistant.ts` بلا أي دالة رد.
3. **لا إشعار**: البحث في `backend/app/Notifications` يعطي إشعارًا وحيدًا (دعوة طالب). لا بريد ولا قاعدة بيانات إشعارات لمركزٍ تحوّلت إليه محادثة.
4. **كتم صامت في واتساب**: `ProcessInboundWhatsAppMessage` عند حالة `human_handoff` يعلّم الرسالة «processed» ويعود بصمت (سلوك صحيح للبوت، لكن بلا تنبيه لأحد). وفي الموقع يعيد `PublicAssistantController` نص التحويل الجاهز لكل رسالة لاحقة.

### الإصلاح المنفّذ
- **كشف + إشعار**: عند أول انتقال `bot → human_handoff` (في `PublicAssistantController` للموقع، وفي `ProcessInboundWhatsAppMessage` لواتساب) يُستدعى `AssistantHandoffService::notifyCenterAdmins()` الذي يرسل إشعار بريد جديدًا `AssistantHandoffNotification` لكل مديري المركز النشطين (دور `center_admin`)، مع رابط مباشر لصندوق التحويل. فشل الإرسال يُسجَّل ولا يكسر ردّ الزائر.
- **ردّ الموظف من النظام**: نقطة جديدة `POST /api/centers/{center}/admin/assistant/conversations/{conversation}/messages` (`CenterAdminAssistantController::storeConversationMessage`):
  - واتساب: تُنشأ رسالة صادرة `queued` وتُرسل عبر مهمة `SendWhatsAppMessage` الحالية (تعيد فحص نافذة 24 ساعة وحالة المحادثة قبل أي استدعاء Meta).
  - موقع: تُخزَّن `sent` بوسم `metadata.source = staff_reply`، والودجت يستلمها باستطلاع جديد (أدناه).
  - الردّ أثناء تحكم البوت يأخذ المحادثة (takeover إلى `human_handoff`)؛ الردّ على مغلقة مرفوض 409 حتى إعادة الفتح.
- **تسليم موقع حقيقي**: `GET /api/public/centers/{center}/assistant/messages` (نفس إثبات ملكية الكوكي، يرجع ردود الموظفين فقط مع مؤشر `after`) + استطلاع كل 15 ثانية في `chat-widget.tsx` أثناء فتح الودجت.
- **واجهة الإدارة**: صندوق ردّ في الصندوق مع تمييز القناة، وإزالة عبارة «ليس من هذه الشاشة».
- اختبارات: إشعار عند التحويل (`test_handoff_notifies_active_center_admins`)، ردّ واتساب يُطابَر للإرسال، ردّ موقع يُخزَّن مرسلًا، ورفض الردّ على مغلقة، واسترداد الموقع لردّ الموظف لمالك المحادثة دون غيره.

---

## المشكلة 4 — إغلاق محادثة واتساب بلا رجعة من الواجهة

### الأعراض
بعد الإغلاق تختفي المحادثة من الصندوق، ويظل عميل واتساب يتلقى «هذه المحادثة مغلقة» عند كل رسالة جديدة، بلا أي طريق عودة من الواجهة.

### السبب الجذري
1. **الصندوق ثابت على التحويلات فقط**: `assistant-conversation-inbox.tsx` (قبل الإصلاح) يجلب دائمًا `?status=human_handoff` في التحميل والتحديث، بلا أي منتقي حالة في الواجهة. الإغلاق إذن = اختفاء فوري، وبعدها لا يمكن العثور عليها أصلًا من الشاشة.
2. **لا يوجد زر إعادة فتح ظاهر**: أزرار التفاصيل كانت «Resume bot / Close» فقط، ولا تظهر إلا إن فُتحت المحادثة — وهي غير قابلة للعثور عليها بعد الإغلاق.
3. **الباك إند كان جاهزًا أصلًا**: `updateConversation` يقبل `bot|closed` من أي حالة (منها `closed → bot`) — فالعجز كان واجهاتيًا بحتًا.
4. **وارد واتساب يعيد استخدام نفس المحادثة للأبد**: `WhatsAppWebhookController::storeInboundMessage` يبحث بالهاش الدائم لرقم العميل، و`ProcessInboundWhatsAppMessage` عند `closed` يولّد إشعار الإغلاق في كل مرة (تصميم مقصود ومُختبر: `test_closed_whatsapp_conversation_stays_closed_and_does_not_call_the_model`).

### الإصلاح المنفّذ
- منتقي حالة في الصندوق: «بانتظار إنسان / الكل / مغلقة / البوت»، مع بقاء الافتراضي على التحويلات.
- المحادثة المغلقة تظهر تحت مرشح «مغلقة/الكل» مع زر صريح **«Reopen (resume bot)»**، ورسالة تأكيد بعد الإغلاق تذكّر بموضعها.
- الردّ محظور على المغلقة (409) حتى إعادة فتحها — يمنع صمتًا مضللًا.
- **ما لم يُغيَّر عمدًا**: سلوك «المغلقة تبقى مغلقة» للباك إند (إعادة فتح تلقائي عند رسالة جديدة) — لأنه سلوك مقصود مُختبر، ولأن الموظف أغلق لسبب (كسبام مثلًا)؛ المشكلة المعلَنة كانت «بلا رجعة من الواجهة» وحلّها الظهور + إعادة الفتح من الواجهة.
- اختبارات: سرد المغلقات وإعادة فتحها من الصندوق، ومنع الردّ على المغلقة حتى إعادة فتحها.

---

## المشكلة 5 — تحويل خاطئ: `Do you offer a human resources course please?`

### السبب الجذري
في `AssistantHandoffService::isHandoffRequest` (قبل الإصلاح) توجد قاعدة واسعة:
```php
in_array('human', $tokens, true) && array_intersect($tokens, ['please', ...])
```
رموز الجملة: `[do, you, offer, a, human, resources, course, please]` — وجود `human` (معدِّلًا لـ`resources`) وكلمة `please` المهذبة في النهاية يشغّل القاعدة، فتتحول المحادثة إلى `human_handoff` ويصمت البوت عن سؤال دورة مشروع تمامًا. القاعدة أصلًا كانت ترمي للتمييز عن «human biology» (وهناك اختبار) لكنها لم تتحقق مما يلي `human`، فقواعد من مثال `human resources course please` تنكسر. وقاعدة `agent` الشقيقة فيها الثغرة نفسها (`travel agent course please`).

### إعادة الإنتاج (تشغيل حقيقي PHP 8.4.25)
| الجملة | قبل الإصلاح | بعد الإصلاح |
|---|---|---|
| `Do you offer a human resources course please?` | HANDOFF ❌ | BOT ✅ |
| `I am looking for a human rights course, please.` | HANDOFF ❌ | BOT ✅ |
| `Do you sell human biology courses please?` | HANDOFF ❌ | BOT ✅ |
| `Is there a travel agent course please?` | HANDOFF ❌ | BOT ✅ |
| `human please` / `I need a human please.` / `human help please` | HANDOFF ✅ | HANDOFF ✅ |
| `Can I get a human?` | BOT (فجوة) | HANDOFF ✅ |
| `I want to speak to a human agent.` / `Talk to someone please.` / `agent` / طلبات فرنسية | HANDOFF ✅ | HANDOFF ✅ |

### الإصلاح
قاعدة «الكلمة التالية» (`isStandaloneRoleToken`): لا يُعدّ `human`/`agent` طلبًا إلا إن أنهى الرسالة أو تلاه كلمة طلب (`please/help/support/agent/representative`)؛ إن تلاه اسم آخر (`resources`, `biology`, `course`...) فهو جزء من عبارة موضوع. وُسّعت قائمة أفعال الطلب لتشمل `can/could/get/need/want/call` المشروطة بالوقوف وحده، فأُصلحت فجوة `Can I get a human?` دون إدخال إيجابيات كاذبة جديدة (الاسم التالي يحرس دائمًا). نُقلت هذه الحالات إلى `AssistantHandoffServiceTest` واختبار HTTP تكاملي.

---

## المشكلة 6 — رسائل تضيع إن فُقدت مهمتها من الطابور

### السبب الجذري
أمر `assistant:recover-stale-messages` (المُجدول كل 5 دقائق في `routes/console.php`) كان يغطي حالتين فقط:
- واردة عالقة في `processing` (بدأها عامل ولم يكمل)،
- صادرة في `sending` (تُصنّف `unknown` — صائب، لأن إعادة إرسال مبهَمة قد تكرر الرسالة).

لكن مهمة ضائعة من الطابور لا تصل إلى أيٍّ من الحالتين:
- واردة لم يلتقطها عامل أبدًا تبقى `processing_status=pending` مع `processing_started_at=null` إلى الأبد — الشرط الأول يشترط بدءًا زمنيًا لا يوجد.
- صادرة لم تُرسَل مهمتها تبقى `status=queued` إلى الأبد والعميل لا يصله شيء.

(مسارات الفقد واقعية: إعادة نشر تمسح جدول `jobs`، عامل على طابور خاطئ، موت الحاوية بين `dispatch(afterCommit)` والالتقاط، إلخ. واتساب يتطلب عاملًا على `--queue=whatsapp` كما في التوثيق.)

### الإصلاح
توسيع الأمر نفسه (نفس الجدول، نفس العلم `--minutes`):
- واردة `processing` بمحاولة بدء منعدمة وعمر كافٍ تُسترد أيضًا.
- واردة `pending` أقدم من العتبة: إعادة جدولة (آمنة: المهمة تطالب بقفل وتُنشئ ردًا واحدًا لكل وارد عبر `firstOrCreate(reply_to_message_id)`).
- صادرة واتساب `queued` أقدم من العتبة: إعادة جدولة مهمة الإرسال (تعيد فحص الحالة والنافذة قبل Meta؛ `sending` لا تُعاد أبدًا).
- `failed` بعد المحاولات الثلاث تُترَك ظاهرة في الصندوق (رمز فشل) ولا تُعاد تلقائيًا منعًا لحلقات خطأ دائمة.
اختبار `AssistantRecoveryTest` محدّث بالحالات الجديدة (واردة ضائعة + صادرة ضائعة + عدم مساس بحديثة العهد) مع تحديث نص المخرجات المتوقع.

---

## المشكلة 7 — إدارة الفروع وطلبات الدمج وفرع الإصلاح

### الأدلة (GitHub API، 2026-12-30)
| المقارنة | النتيجة |
|---|---|
| `main...feat/public-assistant-whatsapp` | **ahead_by = 778**، behind_by = 0، merge-base = رأس `main` (`edd6b99`) — الرقم المذكور صحيح |
| `main...feat/fix-public-assistant-intents-retrieval` | ahead_by = 804 |
| `feat/public-assistant-whatsapp...feat/fix-public-assistant-intents-retrieval` | ahead_by = 26، behind_by = 0 (الفرع فرعٌ فوق قاعدة المساعد) |

طلبات الدمج المفتوحة (8): #1 `feature/homepage-v1`، #2 `feat/ecole-specialist-team` (غير مسودة)، #3 `feat/ops-integration-ci-stabilization` — الثلاثة إلى `main`؛ ثم سلسلة مكدّسة: #5 (إلى فرع #3) ← #6 (إلى فرع #5) ← #11 المساعد و#10 و#12 (إلى فرع #6). أي أن «الدمج إلى main» لا يحدث بطلب واحد: PR #11 المسودة (100 commit، +7936/-143، 63 ملفًا) قاعدته `feat/shared-placement-item-bank` لا `main`. رأسا `main` والمساعد متصلان تاريخيًا (merge-base موجود على الخادم) رغم ظهورهما منفصلين في أي نسخة سطحية محلية — انتبهوا لهذا عند قراءة `git log` في نسخ ضحلة.

### فحص «خطأي الصياغة» في فرع الإصلاح
- فرع `fix/public-assistant-intents-retrieval` (بلا `feat/`، توقف عند أول commit اختبار `b4e31a3`): توجد فعلًا **صياغة مكسورة** في `PublicAssistantTest.php` (خطأ محلل واحد على سطر 917) — هذا الفرع الشقيق ميت فعليًا ويجب إهماله/حذفه.
- فرع `feat/fix-public-assistant-intents-retrieval` عند طرفه الحالي (`075b133`): فحصنا كل ملفاته (422 ملف PHP) بمحلّل **PHP 8.4.25 حقيقي** (`TOKEN_PARSE`): **0 أخطاء صياغية**. رسالتا `c867a0a` (تصحيح صياغة اختبار) و`ee7c19d` (تصحيح صياغة تتبع) والكوميت الأخير `39a9606` (تبسيط بديل تقسيم الرموز لـPHP 8.4) وسلسلة `01314af` (إزالة إغلاق سهمي متداخل) توثّق أن أخطاء التطوير أُصلحت قبل الطرف. لا بقايا تشخيص في الشجرة، ولا إنشاء يدويًا بوسائط قديمة.
- مع ذلك **لا ننصح بدمجه كما هو** لأسباب يراها الدمج فعلًا: 14 commit تصحيح وتتبع مؤقت (`debug(assistant): ...`) في التاريخ، ولا PR له أصلًا، وهو مكدّس فوق مسودة مكدّسة.

### ما تم في هذا الفرع بدل الدمج
نقلنا **المحتوى الجوهري فقط** (فرق الطرف مقابل القاعدة، 10 ملفات، +402/-19) نقلًا نظيفًا بعيدًا عن تاريخ التصحيح: محلل أحاديث قصيرة جديد (`AssistantSmallTalkResolver`: تحية/هوية)، مُطبِّع (normalizer) عربي (`AssistantTextNormalizer`)، إصلاح كشف اللغة والاسترجاع العربي، واختباراته. أُعيد فحص الملفات المنقولة في هذا الفرع (19 ملف PHP معدّلًا): 0 أخطاء بمحلّل PHP 8.4.25 الحقيقي.

### توصيات إدارة عمل (لم تُنفّذ هنا)
1. دمج السلسلة بالترتيب من الأسفل (#3 ثم #5 ثم #6 ثم #11...) أو إغلاق المكدّس بـدمج تكاملي واحد مُختبَر — لا تبقوا 778 commit في فرع مسودة.
2. حذف الفرع الشقيق المكسور `fix/public-assistant-intents-retrieval` و`feat/fix-public-assistant-intents-retrieval` بعد نقل محتواهما (تم لهذا الفرع الأخير هنا).
3. إضافة قاعدة: لا كوميتات `debug(...)` على فروع تُدمج؛ وفصل «تصحيح» عن «تشخيص».

---

## ملاحظات إضافية من الفحص الملف-ملف (خارج المشاكل السبع)

- `SendWhatsAppMessage::$tries = 1` مقصود وموثّق (منع ازدواج) — سليم، لكن يعني فشلَات 4xx صريحة من Meta لا تُعاد؛ تظهر في الصندوق برمز فشل (مقبول تشغيليًا).
- `ProcessInboundWhatsAppMessage` عند handoff يعلّم الرسالة معالَجة بصمت — بعد إصلاح المشكلة 3 يصاحبه إشعار بريد.
- نصوص الرسائل مشفرة (`encrypted` cast) والاستعلام الجديد `metadata->source` يعمل على JSON غير المشفر — سليم.
- حذف الاحتفاظ (`PruneAssistantConversations`) وجدولة (`02:45` يوميًا) سليمان.
- `frontend/proxy.ts` لا يغطي `/api` (المصادقة الكاملة باك إندية — تصميم معلن في الملف نفسه؛ سليم).
- حارس CSRF للوحة الإدارة موجود على PATCH/POST الحالية؛ نقطة الردّ الجديدة أُضيفت بنفس الحارس `csrf.api`.

## قائمة تحقق تشغيلية للإنتاج

1. اضبط `TRUSTED_PROXIES` بحسب طوبولوجيا النشر وتحقق من انفصال سطلي التخديد بين زائرين.
2. شغّل عامل `--queue=whatsapp` باستمرار + مجدول Laravel (`schedule:run` كل دقيقة) ليعمل أمر الاسترداد كل 5 دقائق.
3. تحقق من بريد مديري المراكز (SMTP) بتحويل تجريبي، وراقب سجل «Assistant handoff notification failed» عند الفشل.
4. جرّب: سؤال `human resources course please` (يجب أن يجيب البوت)، تحويل صريح (يجب أن يصل بريد)، ردّ موظف على واتساب وموقع، إغلاق ثم إعادة فتح من مرشح «مغلقة».
5. شغّل `php artisan test` في CI قبل أي دمج (انظر قسم التحقق أدناه).

## التحقق المنجز في هذه الجلسة

| الفحص | النتيجة |
|---|---|
| محلل PHP 8.4.25 حقيقي — فرع الإصلاح كاملًا (422 ملفًا) | 0 أخطاء صياغية |
| محلل PHP 8.4.25 — 19 ملف PHP معدّلًا في هذا الفرع | 0 أخطاء |
| تشغيل `AssistantHandoffService` الحقيقي (قبل/بعد) — 14 جملة | قبل: 4 إيجابيات كاذبة + فجوة؛ بعد: 14/14 صحيحة |
| `node --test frontend/tests/*.test.mjs` | 139/142؛ الفاشلة 3 في اختبارات مناطق زمنية لملفات لم تُمسّ (بيئة/سابقة الوجود)؛ اختبارات اللغة 8/8 |
| `tsc --noEmit` (بعد `next typegen` كما في CI) + `eslint` للملفات المعدّلة | نظيف |
| PHPUnit (باك إند) | لم يُشغَّل محليًا (غياب vendor) — أضيفت اختبارات تغطي كل إصلاح؛ على CI تشغيلها قبل الدمج |

## الملفات المعدّلة في هذه الجلسة (هذا الفرع فقط)

باك إند: `bootstrap/app.php`، `Providers/AppServiceProvider.php`، `routes/api.php`، `.env.example`، `AssistantHandoffService` (قاعدة الكلمة التالية + إشعار)، `Notifications/AssistantHandoffNotification.php` (جديد)، `PublicAssistantController` (إشعار + `history`)، `CenterAdminAssistantController` (`storeConversationMessage`)، `ProcessInboundWhatsAppMessage` (إشعار)، `RecoverStaleAssistantMessages` (توسيع)، منقول فرع الإصلاح: `AssistantEngine`، `AssistantKnowledgeResolver`، `AssistantLocaleResolver`، `AssistantSmallTalkResolver`، `AssistantTextNormalizer`، واختبارات (`AssistantHandoffServiceTest`، `PublicAssistantTest`، `CenterAdminAssistantInboxTest`، `AssistantRecoveryTest`، `WhatsAppInboundProcessingTest`).

واجهة: `chat-widget.tsx` (استطلاع ردود الموظفين)، `assistant-conversation-inbox.tsx` (مرشح حالة + إعادة فتح + صندوق ردّ)، `lib/admin-assistant.ts`، `lib/assistant-locale.mjs` (+اختباره) منقولة من فرع الإصلاح.

توثيق: `backend/docs/public-assistant.md` (أقسام التخديد والردود والاسترداد)، وهذا الملف.

---

## ملحق: جرد ملف-ملف لكل ملفات التطبيق

القائمة التالية مولّدة من `git ls-files` عند القاعدة (759 ملف تطبيق؛ نُقل ملفان جديدان وثلاثة ملفات جديدة هي: `AssistantSmallTalkResolver.php`، `AssistantTextNormalizer.php`، `AssistantHandoffNotification.php` — موجودة في جسم التقرير أعلاه). المجموعات: `backend/app` ‏193، `frontend/components` ‏121، `backend/database` ‏113، `backend/tests` ‏94، `frontend/app` ‏74، `frontend/lib` ‏34، `frontend/tests` ‏30، الباقي إعدادات ووثائق وموارد.

### `./` (2)

```
LICENSE
README.md
```

### `.github/workflows/` (2)

```
browser-acceptance.yml
ci.yml
```

### `.vscode/` (2)

```
settings.json
tailwind-css.json
```

### `backend/` (17)

```
.editorconfig
.env.example
.gitattributes
.gitignore
.mcp.json
.npmrc
AGENTS.md
CLAUDE.md
README.md
artisan
boost.json
composer.json
composer.lock
package-lock.json
package.json
phpunit.xml
vite.config.js
```

### `backend/app/Console/Commands/` (6)

```
BackfillCohortScheduleVersionsCommand.php
ImportPlacementContentPackCommand.php
MigrateLegacyLessonContent.php
PruneAssistantConversations.php
ReconcileLegacyTeachingAssignmentsCommand.php
RecoverStaleAssistantMessages.php
```

### `backend/app/Contracts/` (1)

```
AssistantModel.php
```

### `backend/app/Exceptions/` (1)

```
ScheduleVersionConflictException.php
```

### `backend/app/Http/Controllers/` (1)

```
Controller.php
```

### `backend/app/Http/Controllers/Api/` (27)

```
CenterAdminAssistantController.php
CenterAdminCertificateController.php
CenterAdminCourseController.php
CenterAdminDashboardController.php
CenterAdminEnrollmentBillingController.php
CenterAdminEnrollmentController.php
CenterAdminLeadController.php
CenterAdminPlacementItemBankController.php
CenterAdminPlacementTestController.php
CenterAdminStudentController.php
CenterAdminTeacherController.php
CenterAdminTimetableSettingsController.php
CenterAdminWhatsAppController.php
LeadStudentInvitationController.php
PlacementPilotController.php
PlacementStimulusController.php
PlatformCenterController.php
PlatformCourseController.php
PlatformUserController.php
PublicAssistantController.php
PublicCenterFaqController.php
PublicCourseController.php
PublicCourseDetailsController.php
PublicLeadController.php
TenantLearningAssignmentController.php
TenantUserController.php
WhatsAppWebhookController.php
```

### `backend/app/Http/Controllers/Api/Auth/` (4)

```
AuthController.php
EmailVerificationController.php
GoogleAuthController.php
PasswordResetController.php
```

### `backend/app/Http/Controllers/Api/Learning/` (14)

```
AdminCurriculumController.php
AdminExerciseController.php
CloudflareStreamWebhookController.php
CourseFinalExamController.php
ExerciseAttemptController.php
LearningLessonController.php
LearningOverviewController.php
LessonAssetAccessController.php
LessonAssetManagementController.php
LessonContentController.php
ModuleAssessmentAttemptController.php
ModuleAssessmentManagementController.php
StudentMyLearningController.php
TeacherLearningController.php
```

### `backend/app/Http/Middleware/` (7)

```
AuthenticateJwt.php
EnsureCenterRole.php
EnsureCourseEnrollment.php
EnsureEmailIsVerified.php
EnsurePlatformAdmin.php
ValidateApiCsrf.php
ValidateTenantAccess.php
```

### `backend/app/Http/Requests/Auth/` (4)

```
ForgotPasswordRequest.php
LoginRequest.php
RegisterRequest.php
ResetPasswordRequest.php
```

### `backend/app/Http/Requests/Learning/` (1)

```
StoreExternalVideoRequest.php
```

### `backend/app/Http/Resources/Api/Learning/` (2)

```
LearningLessonResource.php
LearningOverviewResource.php
```

### `backend/app/Jobs/` (3)

```
ProcessInboundWhatsAppMessage.php
ProcessWhatsAppMessageStatus.php
SendWhatsAppMessage.php
```

### `backend/app/Models/` (59)

```
AssistantConversation.php
AssistantMessage.php
Center.php
CenterFaq.php
CenterUser.php
CenterWhatsAppChannel.php
Certificate.php
Cohort.php
CohortSchedule.php
CohortScheduleVersion.php
Course.php
CourseFinalExamRevision.php
CourseModule.php
CourseOutcome.php
CourseTranslation.php
Enrollment.php
EnrollmentFinancialAuthorization.php
EnrollmentPayment.php
Exercise.php
ExerciseAttempt.php
ExerciseAttemptAnswer.php
Language.php
Lead.php
LeadActivity.php
LeadStudentInvitation.php
Lesson.php
LessonAsset.php
LessonBlock.php
LessonProgress.php
LessonRevision.php
LessonRevisionStep.php
LessonStepProgress.php
Level.php
LevelTemplate.php
ModuleAssessment.php
ModuleAssessmentAttempt.php
ModuleAssessmentAttemptAnswer.php
ModuleAssessmentQuestion.php
ModuleAssessmentQuestionOption.php
ModuleAssessmentRevision.php
PlacementItemBankEntry.php
PlacementItemBankReview.php
PlacementItemBankRevision.php
PlacementItemReview.php
PlacementMediaAsset.php
PlacementPilotRun.php
PlacementStimulus.php
PlacementTest.php
PlacementTestAssignment.php
PlacementTestResult.php
PlacementTestRevision.php
PlatformAdmin.php
Question.php
QuestionOption.php
Role.php
StudentProfile.php
TeachingAssignment.php
User.php
VideoPlaybackSession.php
```

### `backend/app/Notifications/` (1)

```
LeadStudentInvitationNotification.php
```

### `backend/app/Policies/` (2)

```
CoursePolicy.php
LessonPolicy.php
```

### `backend/app/Providers/` (1)

```
AppServiceProvider.php
```

### `backend/app/Services/` (4)

```
CenterAdminIntegrityService.php
CourseCoverImageService.php
CourseDescriptionDocumentValidator.php
WhatsAppMessageStatusUpdater.php
```

### `backend/app/Services/Admissions/` (2)

```
LeadStudentConversionService.php
StudentEnrollmentHandoffService.php
```

### `backend/app/Services/Assistant/` (10)

```
AssistantEngine.php
AssistantHandoffService.php
AssistantKnowledgeResolver.php
AssistantLocaleResolver.php
DisabledAssistantModel.php
GeminiAssistantModel.php
PublicCourseAvailabilityService.php
PublicCoursePricingResolver.php
WhatsAppCloudApiClient.php
WhatsAppSendOutcomeUnknown.php
```

### `backend/app/Services/Auth/` (1)

```
AuthCookieService.php
```

### `backend/app/Services/Billing/` (4)

```
CourseMonthlyBillingSettingsService.php
EnrollmentBillingSummaryService.php
EnrollmentMonthlyBillingService.php
EnrollmentPaymentService.php
```

### `backend/app/Services/Learning/` (35)

```
AdminCurriculumService.php
AdminExerciseService.php
CenterActiveEnrollmentQuery.php
CenterReportingPeriodResolver.php
CenterTimetableAvailabilityService.php
CloudflareStreamService.php
CohortLocationConflictService.php
CohortScheduleCompatibilityService.php
CohortScheduleVersionService.php
CourseCertificatePdfService.php
CourseCertificateService.php
DiscardCohortScheduleVersionService.php
EffectiveCohortScheduleResolver.php
ExerciseAnswerGrader.php
ExerciseAttemptService.php
ExternalVideoService.php
ExternalVideoUrlParser.php
LearningAccessService.php
LearningProgressionService.php
LessonAssetAccessService.php
LessonRevisionService.php
LocalOccurrenceResolver.php
PlacementAssessmentTaxonomy.php
PlacementItemBankService.php
PlacementPilotAnalyticsService.php
PlacementStimulusService.php
PlacementTestService.php
PrivateStoredMediaAccessService.php
PublishCohortScheduleVersionService.php
StudentLearningActivityService.php
TeacherMembershipLockService.php
TeacherScheduleConflictService.php
TeachingAssignmentService.php
WeeklyTimetableService.php
WithdrawCohortScheduleVersionService.php
```

### `backend/app/Support/` (3)

```
BillingAmount.php
CenterTimezoneResolver.php
CertificateLocale.php
```

### `backend/bootstrap/` (2)

```
app.php
providers.php
```

### `backend/bootstrap/cache/` (1)

```
.gitignore
```

### `backend/config/` (15)

```
app.php
auth.php
cache.php
certificates.php
cors.php
database.php
filesystems.php
jwt.php
learning.php
logging.php
mail.php
queue.php
sanctum.php
services.php
session.php
```

### `backend/database/` (1)

```
.gitignore
```

### `backend/database/content/placement/` (2)

```
english-core-skills-a1-a2-pilot-draft-v0.1.json
english-core-skills-a1-a2-pilot-draft-v0.2.json
```

### `backend/database/factories/` (20)

```
CenterFactory.php
CenterUserFactory.php
CohortFactory.php
CohortScheduleFactory.php
CourseFactory.php
CourseModuleFactory.php
CourseOutcomeFactory.php
CourseTranslationFactory.php
EnrollmentFactory.php
EnrollmentPaymentFactory.php
ExerciseFactory.php
LanguageFactory.php
LeadFactory.php
LessonAssetFactory.php
LessonFactory.php
LevelFactory.php
QuestionFactory.php
QuestionOptionFactory.php
StudentProfileFactory.php
UserFactory.php
```

### `backend/database/migrations/` (82)

```
0001_01_01_000000_create_users_table.php
0001_01_01_000001_create_cache_table.php
0001_01_01_000002_create_jobs_table.php
2026_11_06_000001_create_centers_table.php
2026_11_06_000002_create_roles_table.php
2026_11_06_000003_create_center_user_table.php
2026_11_06_000004_create_center_user_role_table.php
2026_11_06_000005_create_platform_admins_table.php
2026_11_06_000006_create_languages_table.php
2026_11_06_000007_create_level_templates_table.php
2026_11_06_000008_create_levels_table.php
2026_11_06_000009_create_courses_table.php
2026_11_07_000001_add_course_details_fields_to_centers_and_courses.php
2026_11_07_000002_create_course_translations_table.php
2026_11_07_000003_create_course_outcomes_table.php
2026_11_11_000001_create_course_modules_table.php
2026_11_11_044101_create_lessons_table.php
2026_11_11_045609_create_lesson_assets_table.php
2026_11_11_052702_create_exercises_table.php
2026_11_11_060753_create_questions_table.php
2026_11_11_060759_create_question_options_table.php
2026_11_11_070501_create_student_profiles_table.php
2026_11_12_034927_create_cohorts_table.php
2026_11_12_042359_create_cohort_schedules_table.php
2026_11_12_052954_create_leads_table.php
2026_11_13_203223_create_enrollments_table.php
2026_11_13_210403_create_personal_access_tokens_table.php
2026_11_13_220000_add_status_and_token_version_to_users_table.php
2026_11_14_053700_add_google_id_to_users_table.php
2026_11_14_070000_create_lesson_progresses_table.php
2026_11_15_080000_create_exercise_attempts_table.php
2026_11_15_080100_add_exercise_identity_unique_to_questions_table.php
2026_11_15_080200_create_exercise_attempt_answers_table.php
2026_11_18_150048_create_lesson_revisions_table.php
2026_11_18_150049_add_lesson_identity_unique_indexes_to_assets_and_exercises.php
2026_11_18_150050_create_lesson_blocks_table.php
2026_11_24_100000_extend_exercise_answers_for_new_question_types.php
2026_11_27_060000_add_result_settings_to_exercises_and_attempts.php
2026_11_28_095944_add_first_published_at_to_courses_table.php
2026_11_28_100000_add_archive_origin_to_lessons_table.php
2026_11_28_110000_add_total_points_to_exercises_table.php
2026_11_28_144314_add_description_content_json_to_courses_table.php
2026_11_30_090000_add_progression_mode_to_courses.php
2026_11_30_090100_create_lesson_revision_steps_and_progress.php
2026_11_30_090200_create_module_assessments.php
2026_12_01_000001_add_course_enrollment_modes_and_direct_enrollments.php
2026_12_01_000002_create_course_teachers_table.php
2026_12_02_204930_add_course_final_exams_and_certificates.php
2026_12_03_000001_create_course_final_exam_revisions.php
2026_12_03_000002_add_certificate_template_snapshots.php
2026_12_04_000001_create_lead_activities_table.php
2026_12_04_000002_create_lead_student_invitations_table.php
2026_12_04_000003_add_delivery_tracking_to_lead_student_invitations_table.php
2026_12_04_000004_add_financial_authorization_to_enrollments_table.php
2026_12_04_000005_create_enrollment_financial_authorizations_table.php
2026_12_05_000001_add_final_exam_policy_to_courses.php
2026_12_08_000001_add_period_dates_to_courses_table.php
2026_12_08_000002_create_teaching_assignments_table.php
2026_12_08_000003_backfill_teaching_assignments.php
2026_12_09_131218_align_teaching_assignment_dates_constraints_and_membership.php
2026_12_10_000001_create_cohort_schedule_versions_table.php
2026_12_10_000002_expand_cohort_schedules_and_teaching_assignments_for_versioning.php
2026_12_10_000003_finalize_cohort_schedule_versioning_constraints.php
2026_12_18_115408_add_monthly_billing_and_enrollment_payments.php
2026_12_18_120000_create_placement_testing_tables.php
2026_12_19_110312_allow_platform_admin_actors_on_enrollment_billing.php
2026_12_19_120000_harden_placement_test_blueprints_and_snapshots.php
2026_12_21_000001_add_placement_revision_and_cefr_core.php
2026_12_22_000001_add_delivery_mode_to_cohort_schedules.php
2026_12_22_000001_create_placement_stimuli_and_media_assets.php
2026_12_22_000002_create_placement_pilot_runs_and_item_reviews.php
2026_12_22_000003_add_placement_overall_percentage.php
2026_12_22_000004_create_placement_item_bank.php
2026_12_22_000005_add_placement_task_type_to_questions.php
2026_12_23_000001_add_timetable_availability_to_centers.php
2026_12_23_000002_add_timetable_availability_revision_to_centers.php
2026_12_24_000001_add_revision_authorship_to_placement_test_revisions.php
2026_12_24_210000_create_video_playback_sessions_table.php
2026_12_24_220000_add_placement_item_bank_listing_index.php
2026_12_28_000001_add_exam_timing_and_availability_to_placement_tests.php
2026_12_28_000002_create_public_assistant_tables.php
2026_12_29_000001_add_public_token_hash_to_assistant_conversations.php
```

### `backend/database/seeders/` (8)

```
DatabaseSeeder.php
DemoCourseSeeder.php
EnglishPlacementPilotSeeder.php
LearningDemoSeeder.php
LevelTemplateSeeder.php
RoleSeeder.php
UserRoleSeeder.php
WeeklyTimetableDemoSeeder.php
```

### `backend/docs/` (14)

```
admissions-audit-retention.md
cloudflare-stream-webhooks.md
exercise-assessments.md
placement-assessment-foundations.md
placement-assessment-validation-plan.md
placement-cognitive-tryout-protocol.md
placement-english-a1-a2-internal-content-pre-review.md
placement-english-a1-a2-pilot-review-brief.md
placement-item-review-rubric.md
placement-listening-accessibility.md
placement-release-readiness-runbook.md
placement-student-api-security-review.md
placement-student-result-contract.md
public-assistant.md
```

### `backend/public/` (4)

```
.htaccess
favicon.ico
index.php
robots.txt
```

### `backend/resources/css/` (1)

```
app.css
```

### `backend/resources/js/` (1)

```
app.js
```

### `backend/resources/views/` (1)

```
welcome.blade.php
```

### `backend/resources/views/certificates/` (2)

```
course-completion-v1.blade.php
course-completion.blade.php
```

### `backend/routes/` (4)

```
api.before-sanctum.php
api.php
console.php
web.php
```

### `backend/storage/app/` (1)

```
.gitignore
```

### `backend/storage/app/private/` (1)

```
.gitignore
```

### `backend/storage/app/public/` (1)

```
.gitignore
```

### `backend/storage/framework/` (1)

```
.gitignore
```

### `backend/storage/framework/cache/` (1)

```
.gitignore
```

### `backend/storage/framework/cache/data/` (1)

```
.gitignore
```

### `backend/storage/framework/cache/locks/` (1)

```
.gitignore
```

### `backend/storage/framework/sessions/` (1)

```
.gitignore
```

### `backend/storage/framework/testing/` (1)

```
.gitignore
```

### `backend/storage/framework/views/` (1)

```
.gitignore
```

### `backend/storage/logs/` (1)

```
.gitignore
```

### `backend/tests/` (1)

```
TestCase.php
```

### `backend/tests/Feature/` (1)

```
ExampleTest.php
```

### `backend/tests/Feature/Admin/` (11)

```
CenterAdminAssistantInboxTest.php
CenterAdminCourseManagementTest.php
CenterAdminDashboardTest.php
CenterAdminDirectoriesTest.php
CenterAdminLeadManagementTest.php
CenterAdminTeacherDirectoryTest.php
CenterAdminWhatsAppSetupTest.php
EnrollmentMonthlyBillingTest.php
LeadStudentInvitationTest.php
StudentEnrollmentHandoffTest.php
UserRoleManagementTest.php
```

### `backend/tests/Feature/Api/` (9)

```
AssistantRecoveryTest.php
AssistantRetentionTest.php
PublicAssistantTest.php
PublicCourseDetailsTest.php
PublicCourseListingLocalesTest.php
PublicLeadSubmissionTest.php
WhatsAppInboundProcessingTest.php
WhatsAppOutboundTest.php
WhatsAppWebhookTest.php
```

### `backend/tests/Feature/Auth/` (7)

```
EmailVerificationTest.php
GoogleAuthTest.php
JwtLifecycleTest.php
LoginTest.php
MultiTenantAuthTest.php
PasswordRecoveryTest.php
RegistrationTest.php
```

### `backend/tests/Feature/Database/` (23)

```
CohortDatabaseTest.php
CohortScheduleDatabaseTest.php
CohortScheduleVersioningDatabaseTest.php
CohortScheduleVersioningMySqlAcceptanceTest.php
CourseDetailsDatabaseTest.php
CourseModuleDatabaseTest.php
DatabaseFoundationTest.php
EnrollmentBillingMySqlAcceptanceTest.php
EnrollmentDatabaseTest.php
ExerciseDatabaseTest.php
LeadDatabaseTest.php
LeadStudentInvitationMySqlConcurrencyTest.php
LessonAssetDatabaseTest.php
LessonDatabaseTest.php
LessonMySqlAcceptanceTest.php
LessonProgressDatabaseTest.php
PlacementPilotMySqlAcceptanceTest.php
QuestionDatabaseTest.php
QuestionOptionDatabaseTest.php
StudentEnrollmentMySqlConcurrencyTest.php
StudentProfileDatabaseTest.php
TeachingAssignmentDatabaseTest.php
TenantIsolationTest.php
```

### `backend/tests/Feature/Learning/` (21)

```
AssessmentEngineTest.php
CenterTimetableAvailabilityTest.php
CohortScheduleVersioningApiTest.php
CourseFinalExamPolicyTest.php
CourseFinalExamTest.php
CurriculumManagementTest.php
ExercisePreviewAndReleaseTest.php
LearningAccessTest.php
LearningAdminAccessTest.php
LearningApiTest.php
LearningExperienceApiTest.php
LearningProgressionTest.php
LessonAssetAccessTest.php
LessonAssetManagementTest.php
LessonContentApiTest.php
LessonRevisionServiceTest.php
PlacementItemBankTest.php
PlacementTestTest.php
ScheduleTeachingAssignmentTest.php
TeachingAssignmentServiceAndAuthorizationTest.php
TrainingAssignmentManagementTest.php
```

### `backend/tests/Feature/PlatformAdmin/` (1)

```
PlatformCenterAccessTest.php
```

### `backend/tests/Unit/` (7)

```
AssistantHandoffServiceTest.php
AssistantLocaleResolverTest.php
E2EFixtureManagerTest.php
ExampleTest.php
ExerciseAnswerGraderTest.php
ExerciseResultVisibilityCharacterizationTest.php
ExternalVideoUrlParserTest.php
```

### `backend/tests/fixtures/` (13)

```
E2EFixtureManager.php
concurrent_attempt_worker.php
concurrent_enrollment_payment_worker.php
concurrent_enrollment_worker.php
concurrent_invitation_worker.php
concurrent_membership_schedule_worker.php
concurrent_publish_worker.php
concurrent_submission_worker.php
course-cover.png
deadlock_worker.php
exercise-normalization.json
exercise_migration_upgrade_acceptance.php
inspect_acceptance_mysql.php
```

### `docs/` (2)

```
pr-4c4-temporal-conflict-operational-policy.md
video-playback-sessions-proposal.md
```

### `frontend/` (10)

```
.gitignore
.nvmrc
AGENTS.md
README.md
eslint.config.mjs
next.config.ts
package-lock.json
package.json
proxy.ts
tsconfig.json
```

### `frontend/app/` (6)

```
favicon.ico
globals.css
layout.tsx
page.tsx
robots.t
sitemap.ts
```

### `frontend/app/about/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/admissions/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/admissions/[leadId]/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/assistant/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/certificates/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/[courseSlug]/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/[courseSlug]/final-exam/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/preview/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/[courseSlug]/modules/[moduleId]/assessment/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/courses/new/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/dashboard/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/enrollments/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/placement-item-bank/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/placement-tests/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/students/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/students/[studentId]/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/students/[studentId]/placement-tests/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/teachers/` (1)

```
page.tsx
```

### `frontend/app/admin/centers/[centerSlug]/teachers/[teacherId]/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/[courseSlug]/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/[courseSlug]/final-exam/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/` (2)

```
loading.tsx
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/preview/` (1)

```
page.tsx
```

### `frontend/app/admin/learning/centers/[centerSlug]/courses/[courseSlug]/modules/[moduleId]/assessment/` (1)

```
page.tsx
```

### `frontend/app/admin/payments/` (1)

```
page.tsx
```

### `frontend/app/admin/timetable/` (1)

```
page.tsx
```

### `frontend/app/admin/timetable/manage/` (1)

```
page.tsx
```

### `frontend/app/admin/training-assignments/` (1)

```
page.tsx
```

### `frontend/app/admin/training-assignments/[courseSlug]/` (1)

```
page.tsx
```

### `frontend/app/admin/users/` (1)

```
page.tsx
```

### `frontend/app/api/revalidate/courses/` (1)

```
route.ts
```

### `frontend/app/certificates/verify/[token]/` (1)

```
page.tsx
```

### `frontend/app/courses/` (2)

```
loading.tsx
page.tsx
```

### `frontend/app/courses/[slug]/` (4)

```
error.tsx
loading.tsx
not-found.tsx
page.tsx
```

### `frontend/app/courses/[slug]/learn/lessons/[lessonId]/` (3)

```
error.tsx
loading.tsx
page.tsx
```

### `frontend/app/courses/[slug]/learn/modules/[moduleId]/assessment/` (1)

```
page.tsx
```

### `frontend/app/forgot-password/` (1)

```
page.tsx
```

### `frontend/app/learn/centers/[centerSlug]/courses/[courseSlug]/` (1)

```
page.tsx
```

### `frontend/app/learn/centers/[centerSlug]/courses/[courseSlug]/final-exam/` (1)

```
page.tsx
```

### `frontend/app/learn/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/` (1)

```
page.tsx
```

### `frontend/app/learn/centers/[centerSlug]/courses/[courseSlug]/modules/[moduleId]/assessment/` (1)

```
page.tsx
```

### `frontend/app/learning-portal/` (1)

```
page.tsx
```

### `frontend/app/login/` (1)

```
page.tsx
```

### `frontend/app/my-learning/` (1)

```
page.tsx
```

### `frontend/app/my-learning/placement-tests/[assignmentId]/` (1)

```
page.tsx
```

### `frontend/app/my-learning/schedule/` (1)

```
page.tsx
```

### `frontend/app/register/` (1)

```
page.tsx
```

### `frontend/app/reset-password/` (1)

```
page.tsx
```

### `frontend/app/student-invitations/[token]/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/courses/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/courses/[courseSlug]/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/courses/[courseSlug]/final-exam/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/courses/[courseSlug]/lessons/[lessonId]/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/courses/[courseSlug]/modules/[moduleId]/assessment/` (1)

```
page.tsx
```

### `frontend/app/teacher/centers/[centerSlug]/schedule/` (1)

```
page.tsx
```

### `frontend/app/teacher/courses/` (1)

```
page.tsx
```

### `frontend/app/verify-email/` (1)

```
page.tsx
```

### `frontend/components/` (2)

```
about-page.tsx
home-page.tsx
```

### `frontend/components/admin/` (3)

```
training-assignment-form.tsx
training-course-assignments-page.tsx
training-course-manager.tsx
```

### `frontend/components/admin/admissions/` (4)

```
admissions-helpers.mjs
admissions-inbox-client.tsx
lead-detail-client.tsx
lead-status-badge.tsx
```

### `frontend/components/admin/assistant/` (2)

```
assistant-conversation-inbox.tsx
assistant-management-client.tsx
```

### `frontend/components/admin/certificates/` (2)

```
center-certificates-client.tsx
certificate-directory-client.tsx
```

### `frontend/components/admin/course-details/` (6)

```
course-description-editor.module.css
course-description-editor.tsx
course-details-client.tsx
course-workspace-sections.d.mts
course-workspace-sections.mjs
curriculum-builder.tsx
```

### `frontend/components/admin/course-final-exam/` (3)

```
course-final-exam-workspace.tsx
publish-flow.d.mts
publish-flow.mjs
```

### `frontend/components/admin/course-management/` (2)

```
course-create-client.tsx
course-list-client.tsx
```

### `frontend/components/admin/dashboard/` (3)

```
center-dashboard-client.tsx
center-dashboard-helpers.d.mts
center-dashboard-helpers.mjs
```

### `frontend/components/admin/enrollments/` (1)

```
center-enrollments-client.tsx
```

### `frontend/components/admin/lesson-editor/` (12)

```
admin-lesson-page-client.tsx
block-style-selector.tsx
exercise-builder-types.ts
exercise-draft-builder.tsx
exercise-preview.tsx
exercise-question-editors.tsx
rich-text-editor.module.css
rich-text-editor.tsx
rich-text-extensions.tsx
sortable-block-card.tsx
text-color-picker.tsx
unified-lesson-editor.tsx
```

### `frontend/components/admin/module-assessment/` (2)

```
exercise-question-authoring.tsx
module-assessment-workspace.tsx
```

### `frontend/components/admin/payments/` (1)

```
admin-payments-client.tsx
```

### `frontend/components/admin/placement-tests/` (5)

```
placement-item-bank-workspace.tsx
placement-pilot-workspace.tsx
placement-stimulus-authoring.tsx
placement-test-directory.tsx
placement-test-preview.tsx
```

### `frontend/components/admin/shared/` (1)

```
center-member-picker.tsx
```

### `frontend/components/admin/students/` (8)

```
student-billing-helpers.d.mts
student-billing-helpers.mjs
student-enrollment-billing-panel.tsx
student-enrollment-modal.tsx
student-profile-client.tsx
students-helpers.d.mts
students-helpers.mjs
students-management-client.tsx
```

### `frontend/components/admin/teachers/` (4)

```
teacher-profile-client.tsx
teachers-directory-client.tsx
teachers-helpers.d.mts
teachers-helpers.mjs
```

### `frontend/components/admin/timetable/` (4)

```
admin-weekly-timetable.tsx
center-timetable-availability-editor.tsx
cohort-weekly-schedule-editor.tsx
schedule-management-page.tsx
```

### `frontend/components/assistant/` (1)

```
chat-widget.tsx
```

### `frontend/components/auth/` (6)

```
auth-card.tsx
google-button.tsx
password-strength.tsx
student-invitation-accept-client.tsx
student-invitation-helpers.d.mts
student-invitation-helpers.mjs
```

### `frontend/components/certificates/` (3)

```
certificate-verification-client.tsx
certificate-verification-state.d.mts
certificate-verification-state.mjs
```

### `frontend/components/courses/` (3)

```
course-card.tsx
course-filters.tsx
pagination.tsx
```

### `frontend/components/courses/details/` (4)

```
course-curriculum.tsx
course-details-skeleton.tsx
course-details-view.tsx
course-registration-form.tsx
```

### `frontend/components/dashboard/` (3)

```
dashboard-layout.tsx
dashboard-navigation.d.mts
dashboard-navigation.mjs
```

### `frontend/components/learning/` (36)

```
course-final-exam-autosave.d.mts
course-final-exam-autosave.mjs
course-final-exam-client.tsx
course-final-exam-submission-recovery.mjs
course-final-exam-view-state.d.mts
course-final-exam-view-state.mjs
exercise-attempt-history.tsx
exercise-attempt-runner.tsx
exercise-attempt-utils.ts
exercise-question-review.tsx
exercise-result-summary.tsx
exercise-result-visibility.ts
exercise-start-card.tsx
fill-blank-renderer.tsx
index.ts
learning-course-overview-client.tsx
learning-final-exam-ui-state.d.mts
learning-final-exam-ui-state.mjs
learning-page-client.tsx
learning-page-skeleton.tsx
learning-portal-choice-client.tsx
learning-sidebar.tsx
lesson-asset-viewer.tsx
lesson-exercise-block.tsx
lesson-media-block.tsx
lesson-text-block.tsx
lesson-video-player.tsx
module-assessment-page-client.tsx
my-learning-client.tsx
placement-test-player.tsx
placement-tests-client.tsx
question-response-renderer.tsx
teacher-center-selection-client.tsx
teacher-courses-client.tsx
teacher-exercise-preview.tsx
weekly-timetable-client.tsx
```

### `frontend/lib/` (34)

```
admin-assistant.ts
admin-block-ordering.d.mts
admin-block-ordering.mjs
admin-certificates.ts
admin-course-routes.d.mts
admin-course-routes.mjs
admin-dashboard.ts
admin-enrollments.ts
admin-leads.ts
admin-learning.ts
admin-students.ts
admin-teachers.ts
admin-timetable-availability.ts
admin-timetable-layout.mjs
admin-timetable.ts
admin.ts
assistant-locale.d.mts
assistant-locale.mjs
auth.ts
certificate-locale.d.mts
certificate-locale.mjs
course-final-exam.ts
courses.ts
exercise-authoring.mjs
learning.ts
placement-assessment-taxonomy.ts
placement-item-bank-answer-authoring.mjs
placement-item-bank-reading-authoring.mjs
placement-item-bank.ts
placement-tests.ts
rich-text-block-styles.mjs
rich-text-block-styles.ts
rich-text-style-options.ts
student-invitations.ts
```

### `frontend/public/` (5)

```
file.svg
globe.svg
next.svg
vercel.svg
window.svg
```

### `frontend/public/images/` (4)

```
learning-books.svg
learning-city.svg
learning-classroom.svg
learning-together.svg
```

### `frontend/tests/` (30)

```
admin-block-ordering.test.mjs
admin-course-routes.test.mjs
admin-timetable-layout.test.mjs
admissions-helpers.test.mjs
assistant-locale.test.mjs
browser-acceptance.mjs
center-dashboard.test.mjs
certificate-verification-state.test.mjs
course-final-exam-autosave.test.mjs
course-final-exam-publish-flow.test.mjs
course-final-exam-view-state.test.mjs
dashboard-navigation.test.mjs
exercise-authoring.test.mjs
learning-final-exam-ui-state.test.mjs
placement-content-pack.test.mjs
placement-item-bank-authoring.test.mjs
placement-item-bank-lifecycle.mjs
placement-item-bank-reading-authoring.test.mjs
placement-lifecycle.mjs
placement-stimulus-question-groups.test.mjs
placement-taxonomy-matrix.mjs
placement-taxonomy-parity.test.mjs
placement-test-builder-ux.test.mjs
rich-text-editor.test.mjs
student-billing-helpers.test.mjs
student-invitation.test.mjs
students-handoff.test.mjs
teachers-directory.test.mjs
timetable-browser-acceptance.mjs
video-tracking-token-propagation.test.mjs
```
