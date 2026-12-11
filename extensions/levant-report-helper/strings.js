// strings.js — single source of UI copy for this extension. Arabic-first.
// No import/export: valid as a classic content script, an ES-module
// side-effect import, AND a page <script>. Content scripts in a
// content_scripts "js" array share the isolated world's globalThis,
// so content.js reads these as EXT_STRINGS.<key>.
globalThis.EXT_STRINGS = {
  // ---- Menu trigger / toggle glyphs ----
  menu_title: 'أدوات Starlink',
  menu_glyph_closed: '☰',
  menu_glyph_open: '✕',

  // ---- Menu action buttons (idle labels) ----
  btn_report: '📋 التقرير',
  btn_add_billing: '➕ حساب الفوترة',
  btn_data_sharing: '🔒 مشاركة البيانات',
  btn_run_all: '⚡ تنفيذ الكل + إرسال',

  // ---- Report button states ----
  report_loading: '⏳ جاري التحميل...',
  report_copied: '✅ تم النسخ',
  report_error: '❌ خطأ',
  toast_report_copied: 'تم نسخ التقرير',
  toast_report_failed: 'تعذّر إنشاء التقرير',

  // ---- Add-billing button states ----
  add_loading: '⏳ جاري الإضافة...',
  add_success: '✅ تمت الإضافة',
  add_exists: '✓ موجود',
  add_error: '❌ خطأ',
  toast_billing_created: (email) => `تم إنشاء حساب الفوترة: ${email}`,
  toast_billing_exists_bg: 'يوجد حساب فوترة مسبقاً — لا داعي للإضافة',
  toast_billing_exists: 'حساب الفوترة موجود مسبقاً',
  toast_billing_failed: 'تعذّر إنشاء حساب الفوترة',

  // ---- Data-sharing button states ----
  ds_loading: '⏳ جاري الفحص...',
  ds_success: '✅ تم',
  ds_error: '❌ خطأ',
  toast_ds_updated: 'تم إيقاف مشاركة البيانات بنجاح',
  toast_ds_already_off: 'مشاركة البيانات موقوفة بالفعل',
  toast_ds_failed: 'تعذّر تحديث حالة مشاركة البيانات',

  // ---- Run-all button states ----
  all_loading: '⏳ جاري التنفيذ...',
  all_success: '✅ تم الكل + إرسال',
  all_partial_no_send: '⚠️ تم بدون إرسال',
  all_failed: '❌ فشل جزئي',
  toast_all_done: 'تم تنفيذ جميع العمليات وإرسال التقرير',
  toast_all_billing_created: (email) => `✅ تم إنشاء حساب الفوترة: ${email}`,
  toast_all_billing_exists: '✓ يوجد حساب فوترة مسبقاً',
  toast_all_no_send: (reason) => `نُفّذت العمليات لكن لم يُرسل التلقرام: ${reason}`,
  toast_all_unknown_error: 'حدث خطأ غير معروف',

  // ---- Run-all progress toasts ----
  toast_fetching_billing_day: 'جاري جلب يوم الفوترة...',
  toast_checking_contacts: 'جاري التحقق من حسابات الفوترة الحالية...',
  toast_selected_billing: (email) => `تم اختيار حساب الفوترة: ${email}`,

  // ---- Run-all per-step error prefixes (joined into a toast) ----
  all_err_report: (detail) => `التقرير: ${detail}`,
  all_err_billing: (detail) => `حساب الفوترة: ${detail}`,
  all_err_data_sharing: (detail) => `مشاركة البيانات: ${detail}`,
  all_err_telegram: (detail) => `التلقرام: ${detail}`,

  // ---- Run-all skip reasons ----
  skip_billing_failed: 'فشل حساب الفوترة',
  skip_report_failed: 'فشل بناء التقرير',

  // ---- Extraction / flow errors (surfaced via toast) ----
  err_account_number_missing: 'تعذّر تحديد رقم الحساب — افتح صفحة الحساب أولاً',
  err_service_line_missing: 'تعذّر تحديد معرّف خط الخدمة — افتح صفحة الاشتراك / خط الخدمة أولاً',
  err_billing_day_fetch: 'فشل في جلب يوم الفوترة',
  err_billing_day_invalid: 'يوم الفوترة غير صالح',
  err_no_billing_for_day: (day) => `لا يوجد حساب فوترة متاح لليوم ${day}`,
  err_contacts_fetch: 'فشل في جلب حسابات الفوترة',
  err_contacts_shape: 'تعذّر قراءة بيانات حسابات الفوترة',
  err_billing_mfa: 'يتطلب تحقق إضافي (MFA) — نفّذ العملية يدويًا من موقع Starlink',
  err_billing_post: 'تعذّر إنشاء حساب الفوترة',
  err_ds_fetch: 'فشل في جلب حالة مشاركة البيانات',
  err_ds_value_invalid: 'قيمة مشاركة البيانات غير صالحة',
  err_ds_update: 'فشل في تحديث حالة مشاركة البيانات',
  err_telegram_not_configured: 'Telegram غير مهيّأ بعد (لا يوجد توكن/معرّف مجموعة)',
  err_telegram_send: 'فشل إرسال التقرير إلى تيليجرام',

  // ---- Report body: section headers & dividers ----
  report_rule_heavy: '═══════════════════════════════',
  report_rule_light: '──────────────',
  report_section_device: '🖥️ معلومات الجهاز',
  report_section_data_usage: '📊 استهلاك البيانات',
  report_section_invoices: '🧾 الفواتير',
  report_account_line: (acc, name) => `حساب: ${acc}${name ? ' - ' + name : ''}`,
  report_billing_line: (role) => `حساب الفوترة  : ${role}`,
  report_privacy_line: (privacy) => `مشاركة البيانات مع النماذج الصناعية: ${privacy}`,

  // ---- Report body: data-usage ----
  usage_no_cycles: '  (لا توجد دورات فوترة)',
  usage_current_tag: '  ← (جاري)',
  usage_month_label: (mm, yyyy) => `شهر ${mm} - ${yyyy}`,
  usage_line: (label, gb) => `${label} : ${gb} GB`,
  usage_error: '❌ تعذّر جلب استهلاك البيانات',

  // ---- Report body: invoices ----
  invoices_none: '  ❌ لا توجد فواتير',
  invoice_status_paid: '✅ مدفوع',
  invoice_status_cancelled: '🚫 تم الإلغاء',
  invoice_status_overdue: '⏳ متأخر',
  invoice_status_unknown: '❓',
  invoice_last_tag: '  ← آخر فاتورة',
  invoice_line: (date, amount, currency, status) => `${date} - ${amount} ${currency} - ${status}`,
  invoices_error: '  ❌ تعذّر جلب الفواتير',

  // ---- Report body: privacy / data sharing ----
  privacy_missing: '❌ غير موجود',
  privacy_must_disable: '❌ يجب الإيقاف',
  privacy_ok: '✅ وضعه سليم وموقف',
  privacy_error: '❌ تعذّر جلب حالة مشاركة البيانات',

  // ---- Report body: device info ----
  device_terminal_id: (v) => `معرّف الطرفية : ${v}`,
  device_serial: (v) => `الرقم التسلسلي : ${v}`,
  device_dish_serial: (v) => `رقم الطبق     : ${v}`,
  device_none: '❌ لا يوجد جهاز',
  device_subscription: (v) => `الاشتراك      : ${v}`,
  device_suspended: (v) => `موقوف         : ${v}`,
  device_paused: (v) => `إيقاف مؤقت   : ${v}`,
  device_value_dash: '—',
  device_sub_active: '✅ فعال',
  device_sub_inactive: '❌ غير فعال',
  device_suspended_yes: '❌ نعم',
  device_suspended_no: '✅ لا',
  device_paused_yes: '❌ نعم',
  device_paused_no: '✅ لا',
  device_error: '  ❌ تعذّر جلب معلومات الجهاز',

  // ---- Report body: role / billing-contact check ----
  role_found_email: (email) => `✅ ${email}`,
  role_found: '✅ موجود حساب فوترة',
  role_missing: '❌ لا يوجد حساب فوترة',
  role_error: '❌ تعذّر جلب حساب الفوترة',
};
