/**
 * Turning a failed request into a sentence somebody can act on.
 *
 * ## The defect this replaces
 *
 * The API answers a refusal with `{"code": "import_not_found"}` and no
 * `message` field at all. `friendlyMessage()` looked for `message`, never found
 * one, and returned the caller's generic fallback — so the reason the server
 * gave was computed, serialised, sent, and thrown away on arrival.
 *
 * Every error in the application said some version of "something went wrong".
 * The server knew exactly what went wrong the whole time.
 *
 * ## Why not all 117 codes
 *
 * The application can emit 117 distinct codes, and translating all of them
 * would be worse than translating some. Most are internal — `reader_not_open`,
 * `storage_init_failed`, `preview_write_failed` — and an operator can do
 * nothing with them except read a sentence that sounds like an accusation. Those
 * belong in the log, and on screen they should say what is true: this failed on
 * our side, and whether the work was saved is not known until somebody looks.
 *
 * So the map below is the codes an operator can *act* on. Everything else falls
 * through to wording chosen by what kind of failure it was, which is the second
 * half of the rule.
 *
 * ## What kind of failure it was
 *
 * The distinction the reviewer asked for, and it is the one that decides what a
 * person should do next:
 *
 *   - no response at all — we cannot tell whether it arrived; check, then retry
 *   - 401 — the session ended; sign in
 *   - 403 — you are not allowed; asking again will not help
 *   - 404 — it is gone; someone may have deleted it
 *   - 409 — the state moved under you; reload and look before retrying
 *   - 422 — the input is wrong; the form can be corrected
 *   - 429 — too fast; wait
 *   - 5xx — our fault, outcome unknown; check the state before retrying
 *
 * The last two used to say «لم يُحفظ شيء» and «حاول مرة أخرى», and neither
 * is knowable from here. A connection can drop after the server committed,
 * and a 5xx can follow a write that landed or a provider call that went out —
 * the reason this platform's uncertain writes are verified, never blindly
 * repeated. Only an endpoint that KNOWS nothing changed (a refusal code, a
 * 4xx) may say so, in its own sentence above.
 *
 * Collapsing those into one message is what makes an interface feel like it is
 * hiding something, because it is.
 */

/**
 * Codes worth their own sentence, because the reader can do something about
 * them. Each says what happened and what to do — a message that only names the
 * problem leaves the person exactly as stuck as before.
 */
const ACTIONABLE: Record<string, string> = {
    // -- permission and session ------------------------------------------------
    permission_denied: 'لا تملك صلاحية هذا الإجراء. اطلب من المسؤول منحك الصلاحية.',
    plan_forbidden: 'لا تملك صلاحية إدارة الباقات. اطلب من المسؤول منحك الصلاحية.',
    plan_key_taken: 'رمز الباقة مستخدم من قبل. اختر رمزاً آخر.',
    plan_key_invalid: 'رمز الباقة غير صالح. استخدم أحرفاً إنجليزية صغيرة وأرقاماً وشرطة فقط.',
    plan_archived: 'هذه الباقة مؤرشفة ولا يمكن تعديلها.',
    price_overlap: 'تاريخ بدء السعر الجديد يجب أن يأتي بعد السعر الحالي.',
    price_open_conflict: 'تغيّر السعر أثناء الحفظ. حدّث القائمة ثم راجع الأسعار الحالية.',
    mapping_duplicate: 'هذا الربط موجود مسبقاً.',
    mapping_ambiguous: 'هذا المنتج مرتبط بباقة أخرى لنفس الطلب والمنطقة. راجع الربط الحالي أولاً.',
    plan_name_required: 'اسم الباقة بالعربية مطلوب.',
    price_cost_invalid: 'التكلفة غير صالحة. اكتب رقماً عشرياً.',
    price_cost_negative: 'التكلفة لا تكون سالبة.',
    price_tax_invalid: 'الضريبة غير صالحة. اكتب رقماً عشرياً.',
    price_tax_negative: 'الضريبة لا تكون سالبة.',
    price_tax_rate_invalid: 'نسبة الضريبة غير صالحة.',
    price_billing_cycle_invalid: 'دورة الفوترة غير صالحة.',
    mapping_region_required: 'منطقة الربط مطلوبة.',
    mapping_direction_invalid: 'اتجاه الربط غير صالح.',
    provider_product_classification_invalid: 'هذا التصنيف لا يناسب منتج المزوّد (النوع أو حجم البيانات).',
    mapping_region_mismatch: 'منطقة المنتج لا تطابق منطقة الربط.',
    mapping_product_not_subscription: 'يمكن ربط باقات الاشتراك فقط، وليس الرسوم أو وضع الاستعداد أو البيانات الإضافية.',
    // Data-block plans (2026-10-30).
    plan_configuration_kind_invalid: 'نوع الباقة غير صالح.',
    plan_configuration_kind_immutable: 'لا يمكن تغيير نوع الباقة بعد إنشائها.',
    plan_pricing_method_invalid: 'اختر طريقة التسعير: سعر نهائي ثابت لكل تهيئة، أو سعر أساسي مع سعر لكل حزمة.',
    plan_min_total_blocks_invalid: 'الحد الأدنى لعدد الحزم غير صالح.',
    plan_data_blocks_allowance_invalid: 'باقة الحزم لا تحمل سعة بيانات خاصة بها؛ سعتها مجموع حزمها.',
    plan_block_fields_not_applicable: 'هذه الإعدادات خاصة بباقات حزم البيانات.',
    configuration_plan_not_configurable: 'هذه الباقة لا تُباع بحزم بيانات.',
    configuration_rules_incomplete: 'حدّد الحد الأدنى لعدد الحزم وقواعد كل حجم قبل إنشاء التهيئات أو نشرها.',
    configuration_block_size_unknown: 'حجم الحزمة غير معرّف في قواعد هذه الباقة.',
    configuration_quantity_below_minimum: 'عدد الحزم أقل من الحد الأدنى المسموح لهذا الحجم.',
    configuration_quantity_above_maximum: 'عدد الحزم أكبر من الحد الأعلى المسموح لهذا الحجم.',
    configuration_total_below_minimum: 'مجموع الحزم أقل من الحد الأدنى المطلوب لهذه الباقة.',
    configuration_duplicate: 'هذه التهيئة موجودة مسبقاً.',
    configuration_publication_invalid: 'قيمة النشر غير صالحة.',
    configuration_sort_order_invalid: 'ترتيب العرض غير صالح.',
    block_quantities_invalid: 'كميات الحزم غير صالحة. استخدم أعداداً صحيحة ولا تكرر الحجم نفسه.',
    block_size_invalid: 'حجم الحزمة غير صالح.',
    block_quantity_limits_invalid: 'حدود الكمية غير صالحة: الحد الأدنى لا يتجاوز الحد الأعلى.',
    block_product_not_data_block: 'يمكن ربط حجم الحزمة بمنتج مصنّف «حزمة بيانات» فقط.',
    block_product_size_mismatch: 'حجم منتج الحزمة لا يطابق حجم هذه القاعدة.',
    block_product_region_mismatch: 'منتج الحزمة من منطقة غير منطقة الباقة الأساسية.',
    block_product_family_mismatch: 'منتج الحزمة من عائلة أولوية أخرى (محلية/عالمية) غير عائلة الباقة.',
    block_product_family_unknown: 'لم تُعرف عائلة منتج الحزمة من قراءة حقيقية بعد، فلا يُربط بالباقة.',
    block_product_base_unmapped: 'اربط الباقة بمنتجها الأساسي أولاً ثم أضف منتجات الحزم.',
    mapping_product_not_data_block_base: 'باقة الحزم تُربط فقط بمنتج مصنّف «أساس باقة حزم».',
    provider_product_classification_protected: 'هذا المنتج معروف للخادم من قراءة حساب حقيقي ولا يُعاد تصنيفه.',
    block_rule_in_use: 'هذا الحجم مستخدم في تهيئات قائمة؛ ضيّق حدوده بدلاً من حذفه.',
    block_price_size_unknown: 'أضف قاعدة هذا الحجم قبل تسعيره.',
    price_sell_invalid: 'السعر غير صالح. اكتب رقماً بالمنازل العشرية المسموحة للعملة.',
    price_sell_negative: 'السعر لا يمكن أن يكون سالباً.',
    price_currency_required: 'اكتب رمز العملة من ثلاثة أحرف.',
    // A role change on somebody who is an active Intake Sender or Supervisor.
    // The fix lives on a different page, so say which.
    intake_identity_linked:
        'هذا المستخدم مرتبط حالياً كمرسل أو مشرف تصنيف نشط في نظام الطلبات، وتغيير دوره سيجعل ذلك الارتباط غير متطابق. أوقف الهوية أولاً من صفحتها في «إدارة الاستقبال»، ثم أعد المحاولة.',
    // A Telegram link whose chat another person's Intake identity answers to.
    // The person's own rows move with their chat, so this is the only refusal.
    intake_chat_in_use:
        'معرّف Telegram هذا تستخدمه هوية استقبال أخرى (مرسل أو مشرف تصنيف أو مشغّل) لشخص آخر أو بلا حساب. لم يتغيّر شيء.',
    forbidden: 'هذا الإجراء غير متاح لحسابك.',
    '2fa_fresh_required': 'هذا إجراء حساس ويحتاج تحقّقاً حديثاً بخطوتين. أعد التحقّق ثم حاول مرة أخرى.',
    account_outside_scope: 'هذا الحساب خارج نطاقك. لا يظهر لك إلا ما يشمله تعيينك.',
    hierarchy_outside_scope: 'هذا الفرع خارج نطاقك.',
    // Entity ↔ Sub-Entity links, from either page.
    relationship_crosses_classification: 'لا يمكنك ربط جهة وجهة فرعية من تصنيفين مختلفين. الربط عبر التصنيفات متاح للمسؤول العام فقط.',
    relationship_already_exists: 'هذا الارتباط موجود وفعّال مسبقاً.',
    relationship_not_found: 'لا يوجد ارتباط بين هذه الجهة وهذه الجهة الفرعية.',
    assignment_invalid: 'تعيين المستخدم غير سليم — يجب أن يكون له تعيين واحد بالضبط وعلى المستوى الصحيح.',
    reconciliation_requires_global_scope:
        'المطابقة الكاملة تحتاج صلاحية رؤية كل الحسابات. بدونها ستكون النتيجة جزئية وتبدو كاملة.',
    capability_denied: 'ينقصك إحدى الصلاحيات التي يتطلبها هذا الملف. اطلب من المسؤول منحك إياها.',

    // -- استيراد / مزامنة حسابات Excel -------------------------------------------
    // Each one names the next step, because the reader is holding a workbook and
    // "الملف غير صالح" leaves them with nowhere to go.
    invalid_import_file: 'الملف غير مقبول. اختر مصنّف Excel بامتداد ‎.xlsx‎ أو ‎.xlsm‎ ضمن الحجم المسموح.',
    workbook_structure_invalid:
        'الملف ليس مصنّف الحسابات المتوقع. تأكد من ورقة «الصفحة الرئيسية» (أو «عام») ومن أعمدة العناوين التسعة عشر كما هي.',
    // `import_not_found`, `import_expired` and `import_state_conflict` are
    // already defined below for Smart Import and say the same thing for both;
    // repeating them here would be two sentences for one code.
    import_already_running: 'الاستيراد قيد التنفيذ بالفعل. تابع تقدّمه من الصفحة نفسها.',
    import_failed: 'توقف الاستيراد قبل اكتماله. راجع الحالة في الصفحة قبل إعادة المحاولة.',
    preview_stale:
        'تغيّرت بيانات أحد الحسابات بعد مراجعتك، لذلك لم يُطبَّق ما راجعته. ارفع الملف من جديد لمراجعة الوضع الحالي.',
    batch_blocked: 'لا يمكن تطبيق هذا الملف كما هو. صحّح النقاط المذكورة في المصنّف ثم ارفعه من جديد.',
    account_not_matched: 'رقم الحساب لا يطابق سجلاً واحداً محدداً في LEVANT.',
    account_busy: 'الحساب مرتبط بطلب تفعيل نشط حالياً.',

    // -- the allocation queue ---------------------------------------------------
    // Every refusal AllocationQueueService can return. A code missing from here
    // would reach the operator as the generic fallback, which is the one thing
    // this action must not do — "nothing happened" was the original complaint.
    allocation_blocked_classification_unresolved: 'التصنيف مطلوب قبل إضافة الحساب إلى طابور التخصيص.',
    allocation_blocked_device_type_missing: 'نوع الجهاز مطلوب قبل إضافة الحساب إلى طابور التخصيص.',
    allocation_blocked_pending_classification: 'توجد مشكلة في حالة التصنيف. عالج التصنيف المعلّق أولاً.',
    allocation_blocked_service_active: 'الحساب فعال، ولا يدخل طابور التخصيص.',
    allocation_blocked_active_job: 'الحساب عليه مهمة تفعيل نشطة.',
    allocation_blocked_reserved: 'الحساب محجوز لطلب تفعيل.',
    allocation_blocked_activated: 'الحساب مُفعّل.',
    allocation_blocked_already_queued: 'الحساب موجود في طابور التخصيص بالفعل.',
    allocation_blocked_not_queued: 'الحساب ليس في طابور التخصيص.',
    allocation_order_exhausted: 'انتهت المواضع المتاحة في طابور هذا التصنيف.',

    // -- imports ----------------------------------------------------------------
    import_not_found: 'لم نجد هذه العملية. ربما انتهت صلاحيتها أو حُذفت.',
    import_expired: 'انتهت صلاحية المعاينة. ارفع الملف من جديد.',
    import_file_missing: 'لم نعد نجد الملف المرفوع. ارفعه من جديد.',
    import_hash_mismatch: 'تغيّر الملف بعد المعاينة، فلم نطبّقه. ارفعه من جديد لتراجع المعاينة الصحيحة.',
    import_in_progress: 'هذه العملية قيد التنفيذ الآن. انتظر انتهاءها قبل إعادة المحاولة.',
    smart_import_in_progress: 'هذه العملية قيد التنفيذ الآن. انتظر انتهاءها قبل إعادة المحاولة.',
    import_state_conflict: 'تغيّرت حالة العملية. حدّث الصفحة لترى وضعها الحالي.',
    // A decision drawn for an earlier version of a request — an Operator
    // converted it since. Said plainly, because the generic 409 wording does
    // not tell a Supervisor that NOTHING was approved.
    stale_action: 'تغيّر هذا الطلب بعد أن عرضته الصفحة، ولم يتم تنفيذ أي إجراء. راجع الطلب كما هو الآن ثم قرّر.',
    // «إحالة للمورد» with no supplier group configured: refused rather than
    // leaving the request stuck with a supplier nobody could reach.
    supplier_destination_missing: 'لم تُضبط مجموعة المورد بعد، فلم يُرسل شيء إلى المورد ولم يتغير شيء. تواصل مع الإدارة.',
    // «📌 حجز الطلب»: another Operator claimed it first, or it is no longer an
    // Operator's to claim. Nothing was taken either way.
    request_already_claimed: 'تم حجز الطلب من مشغّل آخر.',
    request_not_claimable: 'لم يعد هذا الطلب متاحاً للحجز.',
    // «طلبات المورد»: the same request for this account is already waiting.
    supplier_task_exists: 'يوجد طلب مماثل لهذا الحساب بانتظار المورد بالفعل.',
    supplier_task_not_found: 'لم يُعثر على هذا الطلب ضمن تصنيفاتك.',
    // A dashboard file past its ceiling: nothing was built.
    row_limit_exceeded: 'عدد الصفوف أكبر من الحد المسموح به في ملف واحد. اختر فترة أقصر.',
    // A New Activation is approved by choosing its package; nothing was changed.
    package_required: 'طلب التفعيل يحتاج اختيار الباقة قبل الموافقة. لم يتغير شيء.',
    // Two cases, one code: a request type approved without a package, or a
    // package that contradicts the commercial plan the requester chose.
    package_not_accepted: 'هذه الباقة لا تناسب الطلب: إما أن نوعه لا يُوافَق عليه باختيار باقة، أو أن مقدّمه اختار باقة تجارية فيُعتمد بها وحدها.',
    import_rollback_unavailable: 'لا يمكن التراجع عن هذه العملية — إمّا جرى التراجع عنها أو انتهت مهلته.',
    smart_import_failed: 'تعذّر إكمال الاستيراد. راجع التفاصيل أدناه؛ ما طُبّق قبل التوقف محفوظ.',
    smart_import_claim_lost: 'بدأ تنفيذ هذه العملية في مكان آخر. حدّث الصفحة قبل المتابعة.',

    // -- the account estate --------------------------------------------------------
    account_number_taken: 'رقم الحساب هذا مستخدم بالفعل.',
    invalid_account_number: 'رقم الحساب غير صالح.',
    invalid_device_type: 'نوع الجهاز غير معروف.',
    hierarchy_incomplete: 'الهيكل غير مكتمل — يلزم تصنيف وجهة.',
    distribution_place_required: 'صلاحيتك على جهات فرعية محددة من هذه الجهة، فاختر الجهة الفرعية.',
    account_identifier_conflict: 'أحد المعرّفات (S/N أو KIT أو UT أو ACC) مسجّل على حساب آخر.',
    classification_not_found: 'لم نجد هذا التصنيف.',
    entity_not_found: 'لم نجد هذه الجهة.',
    distribution_place_not_found: 'لم نجد هذه الجهة الفرعية.',
    classification_inactive: 'هذا التصنيف غير مفعّل.',
    entity_inactive: 'هذه الجهة غير مفعّلة.',
    entity_outside_classification: 'هذه الجهة لا تتبع التصنيف المحدّد.',
    entities_must_share_classification: 'يجب أن تتبع جميع الجهات تصنيفاً واحداً. اختر التصنيف ثم اختر جهاته فقط.',
    duplicate_name: 'الاسم مستخدم بالفعل في هذا المستوى.',
    record_in_use: 'لا يمكن حذف هذا السجل لأن سجلات أخرى ترتبط به.',

    // -- activation data entry ----------------------------------------------------------
    activation_data_entry_task_not_found:
        'لم يعد هذا العنصر موجودًا في القائمة. حدّث الصفحة لعرض العناصر الحالية.',
    // Taken out of the queue by a newer Starlink reading before this click
    // landed: nothing was marked done.
    activation_data_entry_task_superseded: 'تم تجاوز هذا البند بسبب مزامنة أحدث من Starlink، فلم يُعلَّم كمكتمل. حدّث الصفحة.',

    // -- senders and supervisors -------------------------------------------------------
    sender_not_found: 'لم نجد هذا المُرسِل.',
    sender_already_linked: 'هذا المُرسِل مرتبط بالفعل.',
    sender_not_linked: 'هذا المُرسِل غير مرتبط.',
    // One address is one person. The wording names the two ways out, because
    // the admin who hits this is usually trying to do one of them.
    email_belongs_to_existing_account:
        'هذا البريد مرتبط بحساب موجود بالفعل. لتوسيع صلاحيات صاحبه أضف له جهة من صفحته، ولشخص آخر استخدم بريداً خاصاً به.',
    pending_invite_exists:
        'توجد دعوة معلّقة لهذا البريد ببيانات مختلفة. ألغِ الدعوة القديمة أو أكّد استبدالها صراحةً.',
    supervisor_not_found: 'لم نجد هذا المشرف.',
    supervisor_already_exists: 'يوجد مشرف لهذا التصنيف بالفعل.',
    supervisor_requires_user: 'اختر مستخدماً من المنصة ليكون مشرف التصنيف. لم تعد إضافة مشرف باسم ومعرّف Telegram مكتوبين متاحة.',
    supervisor_outside_classification: 'هذا المشرف خارج التصنيف المحدّد.',
    user_not_found: 'لم نجد هذا المستخدم.',
    user_already_linked: 'هذا المستخدم مرتبط بالفعل.',
    cannot_self: 'لا يمكنك تنفيذ هذا الإجراء على حسابك.',
    role_conflict: 'دور المستخدم لا يسمح بهذا الإجراء.',
    // FE-10: one sentence whatever the status. The Users page answers 422 and
    // the Sender, Supervisor and lookup pages 409; both used to read either as
    // the generic «تغيّرت الحالة» or not at all.
    telegram_id_taken: 'معرّف Telegram هذا مرتبط بمستخدم آخر. استخدم معرّفاً مختلفاً أو افصله عن صاحبه أولاً.',
    telegram_conflict: 'معرّف Telegram لهذا السجل ليس المعرّف المرتبط بالمستخدم الآن. أعد ربط تلغرام المستخدم من صفحة المستخدمين، فينتقل السجل معه، ثم أعد المحاولة.',
    // A bulk account edit refused whole: nothing changed on any row.
    bulk_rows_refused:
        'بعض الحسابات المحددة لا تقبل هذا التعديل، فلم يتغيّر أي حساب. أزلها من التحديد ثم أعد المحاولة.',
    // One answer for a missing account and one outside the reader's scope.
    account_not_found: 'الحساب غير موجود أو لم يعد ضمن نطاقك. حدّث الجدول ثم أعد المحاولة؛ لم يتغيّر شيء.',
    service_status_not_approved: 'حالة الخدمة هذه ليست من الحالات المعتمدة.',
    notes_text_required: 'اكتب نص الملاحظة، أو اختر «مسح الملاحظات».',
    bulk_preview_invalid: 'هذه المعاينة لا تخصّ هذا التحديد أو هذا التعديل، أو مضى عليها يوم. اعرض المعاينة من جديد.',
    invalid_due_date: 'هذا التاريخ غير موجود في التقويم. اختر يوماً صحيحاً.',
    invalid_billing_account: 'اكتب حساب الفوترة بصيغته: bg.15 أو bg.15.02 (اليوم من 1 إلى 31، والتسلسل من 01 إلى 99).',
    commercial_plan_unavailable: 'هذه الباقة لم تعد متاحة أو ليس لها سعر حالي بالدولار. اختر باقة أخرى.',
    account_plan_change_stale: 'تغيّرت الباقة أو سعرها منذ المعاينة. اعرض المعاينة من جديد قبل التأكيد.',
    account_plan_change_busy: 'طلب أو تفعيل أو حجز قائم يمسك باقة هذا الحساب الآن. انتظر انتهاءه.',
    account_plan_configuration_owned: 'باقة هذا الحساب تُسعَّر بحزم بيانات، فلا تتغيّر من هنا.',
    service_status_blocked_active_job:
        'هذا الحساب مرتبط بطلب تفعيل جارٍ، لذلك لا يمكن تغيير حالة خدمته الآن. انتظر حسم طلب التفعيل ثم حدّث الحساب.',
    service_status_blocked_serial_present:
        'لا يمكن اختيار «جاهز للتفعيل» لحساب يحمل سيريال. اختر الحالة المناسبة للجهاز؛ هذه الحالة مخصصة لحسابات المخزون غير المرتبطة بجهاز.',
    service_status_blocked_activated:
        'لهذا الحساب سجل تفعيل سابق، لذلك لا يمكن إعادته إلى «جاهز للتفعيل». اختر الحالة التشغيلية المناسبة له.',
    place_outside_entity: 'الجهة الفرعية المختارة لا تتبع الجهة المختارة.',
    // Creating an Operator copies the user's chat; there is none to copy.
    intake_operator_user_unlinked:
        'حساب هذا المستخدم غير مربوط بتلغرام، فلا يوجد معرّف يعمل به كمشغّل. اربط تلغرام المستخدم من صفحة المستخدمين أولاً، ثم أضفه مشغّلاً.',
    user_role_conflict: 'دور المستخدم لا يسمح بهذه الهوية. غيّر دوره أولاً أو اختر مستخدماً آخر.',

    // -- supplier billing (FE-05): what to do, not «البيانات غير صالحة» ---------------
    settlement_conflict:
        'هذا التصحيح ينقل دفعة من يوم أو إلى يوم سُجّل كمدفوع للمورد. ألغِ تسوية ذلك اليوم أولاً، ثم صحّح، ثم سجّل التسوية من جديد.',
    manual_correction_stands:
        'صحّح شخصٌ هذه الدورة يدوياً، فلا تُطبَّق قراءة Starlink فوقها. راجع الفرق المعروض وقرّر بنفسك.',
    cycle_unresolved: 'بيانات Starlink لا تثبت دورة فوترة حالية، فلا يوجد ما يُطبَّق. يبقى السجل للمراجعة.',
    provider_billing_entry_not_found: 'لم نجد هذا السجل. ربما حُذف أو لم يعد ضمن نطاقك. حدّث الصفحة.',
    invalid_target_or_permission: 'الهدف أو الصلاحية غير معروفة.',

    // -- roles, permissions and account scope --------------------------------------
    role_version_conflict: 'عدّل شخص آخر هذا الدور للتو. أعد تحميل الصفحة ثم كرّر تعديلك.',
    role_not_found: 'لم نجد هذا الدور. ربما حُذف للتو.',
    invalid_role_key: 'المعرّف يجب أن يبدأ بحرف إنجليزي صغير ويتكوّن من 3 إلى 32 حرفاً أو رقماً أو _.',
    role_key_taken: 'هذا المعرّف مستخدم لدور آخر. اختر معرّفاً مختلفاً.',
    invalid_role_name: 'اسم الدور مطلوب ولا يتجاوز 120 حرفاً.',
    duplicate_role_name: 'يوجد دور آخر بالاسم نفسه. اختر اسماً مختلفاً.',
    system_role_protected: 'أدوار النظام لا تُوقف ولا تُحذف.',
    role_in_use: 'الدور مسند لمستخدمين أو دعوات معلّقة. انقلهم إلى دور آخر ثم احذفه.',
    role_inactive: 'هذا الدور متوقف ولا يُسند لمستخدمين جدد.',
    explicit_only_not_role_assignable: 'هذه الصلاحية «فردي فقط» ولا تُسند لأي دور. امنحها للشخص من تبويب المستخدمين.',
    explicit_only_has_no_deny: 'الصلاحيات الفردية تُمنح أو تُسحب فقط، ولا يوجد لها منع.',
    billing_role_restricted: 'دور Billing مقيد بقائمة سماح ثابتة، وهذه الصلاحية ليست ضمنها.',
    scope_is_not_a_permission: 'نطاق الحسابات يُحدَّد من خانة النطاق، لا من قائمة الصلاحيات.',
    unknown_permission: 'صلاحية غير معروفة.',
    assignment_role_scope: 'نطاق المرسل ومشرف التصنيف يحدده تعيينهما في Intake، ولا يُغيَّر من هنا.',
    last_permission_manager:
        'هذا آخر شخص نشط يملك صلاحية إدارة الأدوار والصلاحيات. امنحها لشخص آخر أولاً ثم أعد المحاولة.',
    user_disabled: 'المستخدم موقوف. فعّله أولاً.',
    reference_not_found: 'لم نجد العنصر المطلوب. ربما حُذف أو أُوقف.',
};

/** How the request failed, when no specific code applies. */
function byKind(status: number | null): string {
    if (status === null) {
        return 'تعذّر الوصول إلى الخادم، ولا يمكن تأكيد إن كانت العملية قد اكتملت. تحقّق من الحالة قبل إعادة المحاولة.';
    }
    if (status === 401) return 'انتهت الجلسة. سجّل الدخول من جديد.';
    if (status === 403) return 'لا تملك صلاحية هذا الإجراء. إعادة المحاولة لن تغيّر ذلك.';
    if (status === 404) return 'لم نعد نجد هذا العنصر. ربما حذفه شخص آخر.';
    if (status === 409) return 'تغيّرت الحالة أثناء عملك. حدّث الصفحة وراجع الوضع قبل إعادة المحاولة.';
    if (status === 413) return 'الملف أكبر من الحدّ المسموح.';
    if (status === 419) return 'انتهت صلاحية هذه الصفحة. حدّث الصفحة ثم أعد المحاولة.';
    if (status === 422) return 'تعذّر قبول المُدخلات. راجع الحقول المحدّدة ثم أعد الإرسال.';
    if (status === 429) return 'محاولات كثيرة في وقت قصير. انتظر قليلاً ثم أعد المحاولة.';
    if (status >= 500) return 'حدث خطأ لدينا وتعذّر تأكيد نتيجة العملية. حدّث الحالة وتحقّق منها قبل إعادة المحاولة، وإن تكرر فأبلغ المسؤول.';

    return '';
}

function status(err: unknown): number | null {
    const value = (err as { response?: { status?: number } })?.response?.status;

    return typeof value === 'number' ? value : null;
}

function code(err: unknown): string | null {
    const data = (err as { response?: { data?: { code?: string; message?: string } } })?.response?.data;
    const value = data?.code;

    return typeof value === 'string' && value.length > 0 ? value : null;
}

/**
 * The sentence to show for a failed request.
 *
 * Order matters. A specific code beats a generic status, because "الملف تغيّر
 * بعد المعاينة" tells somebody what to do and "تغيّرت الحالة" only tells them
 * something happened.
 *
 * `fallback` is the caller's description of what it was attempting. It is used
 * only when nothing else is known — never as a prefix, because "تعذّر الحفظ:
 * انتهت الجلسة" reads worse than the second half alone.
 */
export function describeError(err: unknown, fallback: string): string {
    const known = code(err);
    if (known !== null && ACTIONABLE[known] !== undefined) {
        return ACTIONABLE[known];
    }

    // A `message` the server chose to write out. Rare in this API, and when it
    // exists it was written for a person — an unrecognised `code` was not.
    // Only one written in Arabic: Laravel's English defaults («Unauthenticated.»,
    // «Too Many Attempts.», «The selected type is invalid.») reached this
    // screen as they were (FE-04). An English sentence is worded by its status
    // instead; the code stays on the error for whoever investigates.
    const written = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
    if (typeof written === 'string' && written.length > 0 && !isCodeLike(written) && isArabic(written)) {
        return written;
    }

    const kind = byKind(status(err));

    return kind !== '' ? kind : fallback;
}

/**
 * Does this string look like an identifier rather than a sentence?
 *
 * The guard on the line above. A server that answers `{"message":
 * "import_not_found"}` — which parts of this API do — would otherwise put the
 * identifier on screen, which is the exact defect being removed.
 */
function isArabic(text: string): boolean {
    return /\p{Script=Arabic}/u.test(text);
}

function isCodeLike(text: string): boolean {
    return /^[a-z0-9]+(_[a-z0-9]+)+$/.test(text.trim());
}

/**
 * True when the failure is worth offering a retry for.
 *
 * A 403 is an answer, not a fault: a retry button next to it is a lie about
 * what will happen. A network drop or a 5xx is worth another try — of a read
 * as it stands, and of a write only once the state has been read again,
 * because either may follow a write that landed.
 */
export function isRetryable(err: unknown): boolean {
    const value = status(err);

    return value === null || value === 429 || value >= 500;
}

/**
 * True when a write may have landed without our hearing: no response at all,
 * or a 5xx. Not a 429 — a throttled request was turned away before it ran.
 */
export function isOutcomeUnknown(err: unknown): boolean {
    const value = status(err);

    return value === null || value >= 500;
}
