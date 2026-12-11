<?php

declare(strict_types=1);

namespace App\Platform\Auth\Support;

use App\Platform\Auth\Services\PlatformPermissionService as P;

/**
 * The closed permission catalog as an administrator reads it.
 *
 * Every key the platform knows appears here exactly once, grouped by domain
 * with an Arabic name and one sentence saying what holding it lets somebody
 * do. The raw key is still returned — under «تفاصيل تقنية» on the page — but
 * nobody should have to recognise `starlink-accounts.service-status.update`
 * to decide whether a role needs it.
 *
 * Closed means closed: the page offers these and only these, the services
 * refuse anything else, and `PermissionCatalogTest` fails the moment a key is
 * added to `PlatformPermissionService::KNOWN` without an entry here — an
 * unlabelled permission is one an administrator grants blind.
 *
 * The scope-default key is deliberately absent: it is a role's default ACCOUNT
 * SCOPE, edited as its own field, not a permission.
 */
final class PermissionCatalog
{
    /** @var array<string,string> group key => Arabic title, in display order */
    public const GROUPS = [
        'accounts' => 'الحسابات',
        'import_export' => 'الاستيراد والتصدير',
        'activation' => 'التفعيل',
        'master_data' => 'البيانات الرئيسية',
        'plans' => 'الباقات',
        'provider_billing' => 'المالية / فواتير المورد',
        'telegram_lookup' => 'بوت الاستعلام (Telegram)',
        'intake' => 'عمليات Intake',
        'extensions' => 'الإضافات',
        'users_permissions' => 'المستخدمون والصلاحيات',
    ];

    /** @var array<string,array{0:string,1:string,2:string}> key => [group, label, description] */
    public const ENTRIES = [
        // -- الحسابات ---------------------------------------------------------
        P::ACCOUNTS_VIEW => ['accounts', 'عرض الحسابات', 'فتح جدول حسابات Starlink ضمن نطاق الحسابات المسموح.'],
        P::ACCOUNTS_CREATE => ['accounts', 'إضافة حساب', 'إنشاء حساب جديد يدوياً.'],
        P::ACCOUNTS_UPDATE => ['accounts', 'تعديل بيانات الحساب', 'تعديل الحقول العادية للحساب.'],
        P::ACCOUNTS_UPDATE_LOCATION => ['accounts', 'نقل الحساب في الهيكل', 'تغيير التصنيف والجهة والجهة الفرعية للحساب.'],
        P::ACCOUNTS_AVAILABILITY_UPDATE => ['accounts', 'تغيير الإتاحة', 'تحديد الحساب متاحاً أو غير متاح.'],
        P::ACCOUNTS_SERVICE_STATUS_UPDATE => ['accounts', 'تغيير حالة الخدمة', 'تغيير حالة الخدمة وفق قواعد مخزون التفعيل.'],
        P::ACCOUNTS_NOTES_UPDATE => ['accounts', 'تعديل الملاحظات', 'كتابة ملاحظات الحساب وتعديلها.'],
        P::ACCOUNTS_ROW_COLOR_UPDATE => ['accounts', 'تلوين الصف (متوقفة)', 'لا تمنح أي تعديل: أُلغي تغيير لون الصف يدوياً، وتبقى الألوان المحفوظة ظاهرة كما هي.'],
        P::ACCOUNTS_SENSITIVE_VIEW => ['accounts', 'عرض البيانات المالية الحساسة', 'رؤية حساب الفوترة والحالة المالية والقيمة المالية ورمز الأمين.'],
        P::ACCOUNTS_DELETE => ['accounts', 'حذف حساب', 'حذف حساب من الجدول.'],

        // -- الاستيراد والتصدير ------------------------------------------------
        P::ACCOUNTS_IMPORT => ['import_export', 'الاستيراد (كل الأنماط)', 'استيراد ملف حسابات بنمط الإضافة أو التحديث.'],
        P::ACCOUNTS_IMPORT_INSERT => ['import_export', 'استيراد بالإضافة فقط', 'استيراد صفوف جديدة دون تعديل الحسابات الموجودة.'],
        P::ACCOUNTS_IMPORT_UPSERT => ['import_export', 'استيراد بالإضافة والتحديث', 'استيراد يضيف ويحدّث الحسابات الموجودة.'],
        P::ACCOUNTS_EXPORT => ['import_export', 'تصدير كامل', 'تصدير ملف الحسابات دون حدود النطاق.'],
        P::ACCOUNTS_EXPORT_SCOPED => ['import_export', 'تصدير ضمن النطاق', 'تصدير الحسابات التي يراها الشخص أصلاً.'],

        // -- التفعيل -----------------------------------------------------------
        P::ACTIVATIONS_VIEW => ['activation', 'عرض طلبات التفعيل', 'رؤية مهام التفعيل وحالتها.'],
        P::ACTIVATIONS_PROCESS => ['activation', 'معالجة التفعيل', 'تأكيد نجاح التفعيل أو فشله.'],
        P::ACTIVATIONS_RECOVER => ['activation', 'استرداد تفعيل عالق', 'إصلاح مهمة تفعيل توقفت في منتصفها.'],
        P::ACTIVATIONS_FAILURE_REASON_VIEW => ['activation', 'عرض سبب فشل التفعيل', 'رؤية السبب التفصيلي لفشل التفعيل.'],
        P::ACTIVATION_DATA_ENTRY_MANAGE => ['activation', 'استكمال بيانات التفعيل', 'إدخال بيانات المزوّد للحسابات المفعّلة حديثاً.'],

        // -- البيانات الرئيسية -------------------------------------------------
        P::MASTER_DATA_CLASSIFICATIONS_MANAGE => ['master_data', 'إدارة التصنيفات', 'إنشاء التصنيفات وتعديلها وإيقافها.'],
        P::MASTER_DATA_ENTITIES_MANAGE => ['master_data', 'إدارة الجهات', 'إنشاء الجهات وتعديلها في كل التصنيفات.'],
        P::MASTER_DATA_PLACES_MANAGE => ['master_data', 'إدارة الجهات الفرعية', 'إنشاء الجهات الفرعية وتعديلها في كل التصنيفات.'],
        P::MASTER_DATA_REFERENCE_CREATE => ['master_data', 'إنشاء البيانات المرجعية الناقصة', 'إنشاء تصنيف أو جهة أو جهة فرعية فقط، دون تعديل أو إيقاف.'],
        P::MASTER_DATA_ENTITIES_MANAGE_OWN => ['master_data', 'إدارة جهات التصنيف الخاص', 'إدارة الجهات داخل التصنيف المسند للشخص فقط.'],
        P::MASTER_DATA_PLACES_MANAGE_OWN => ['master_data', 'إدارة الجهات الفرعية للتصنيف الخاص', 'إدارة الجهات الفرعية داخل التصنيف المسند للشخص فقط.'],

        // -- المالية / فواتير المورد ------------------------------------------
        P::PROVIDER_BILLING_VIEW => ['provider_billing', 'عرض فواتير المورد', 'فتح سجل مدفوعات المورد ضمن النطاق المسموح.'],
        P::PROVIDER_BILLING_CAPTURE => ['provider_billing', 'تسجيل دفعة (المورد)', 'تسجيل ما دفعه المورد عبر إضافة المورد.'],
        P::PROVIDER_BILLING_DIRECT_CAPTURE => ['provider_billing', 'تسجيل دفعة لحساب مستقل', 'تسجيل دفعات لحسابات Starlink غير مسجلة بعد.'],
        P::PROVIDER_BILLING_CORRECT => ['provider_billing', 'تصحيح مبلغ دفعة', 'تعديل مبلغ دفعة مسجلة ضمن النطاق.'],
        P::PROVIDER_BILLING_CORRECT_FULL => ['provider_billing', 'تصحيح كامل لدفعة', 'تغيير هوية الدفعة: ACC أو حساب الفوترة أو التواريخ.'],
        P::PROVIDER_BILLING_DELETE => ['provider_billing', 'حذف دفعة', 'إزالة دفعة من السجل ضمن النطاق.'],
        P::PROVIDER_BILLING_EVIDENCE_MANAGE => ['provider_billing', 'إدارة صور الفواتير', 'رفع صور فواتير اليوم وسحبها.'],
        P::PROVIDER_BILLING_INVOICE_SETTINGS => ['provider_billing', 'إعدادات فواتير التصنيفات', 'تغيير يوم فصل فترات الفوترة.'],
        P::PROVIDER_BILLING_SETTLE_DAY => ['provider_billing', 'تسجيل دفع يوم للمورد', 'تأكيد أن LEVANT دفعت للمورد عن يوم كامل.'],

        // -- بوت الاستعلام -----------------------------------------------------
        P::TELEGRAM_LOOKUP_USE => ['telegram_lookup', 'استخدام بوت الاستعلام', 'البحث عن الحسابات عبر Telegram ضمن النطاق.'],
        P::TELEGRAM_LOOKUP_AUDIT_VIEW => ['telegram_lookup', 'عرض سجل بوت الاستعلام', 'رؤية من بحث عن ماذا عبر البوت.'],
        P::TELEGRAM_LOOKUP_NOTES_VIEW => ['telegram_lookup', 'عرض الملاحظات في بوت الاستعلام', 'إرسال ملاحظات الحساب مع بطاقته في Telegram، للحسابات ضمن النطاق فقط.'],

        // -- Intake ------------------------------------------------------------
        P::SENDERS_MANAGE => ['intake', 'إدارة المرسلين', 'دعوة المرسلين وربطهم بحساباتهم وإيقافهم وحذفهم ضمن النطاق، دون تحديد جهاتهم أو ربط Telegram.'],
        P::SENDERS_ENTITIES_MANAGE => ['intake', 'إدارة جهات المرسلين', 'تحديد الجهات التي يرسل المرسل طلباته باسمها وتعديلها ضمن النطاق.'],
        P::SENDERS_TELEGRAM_MANAGE => ['intake', 'ربط Telegram للمرسلين', 'ربط محادثة Telegram بالمرسل وفكّها ضمن النطاق. لا تعمل إلا مع «إدارة المرسلين».'],
        // The six below are GLOBAL. The label says so as well as the
        // description, so nobody reading the role editor can take one for an
        // "own Classification" key like the Sender ones above.
        P::INTAKE_OPERATORS_MANAGE => ['intake', 'إدارة المشغّلين — كل التصنيفات', 'صلاحية عامة على كل التصنيفات، وليست مقصورة على تصنيف صاحبها: إضافة المشغّلين وإيقافهم وتفعيلهم وحذفهم، دون تحديد تصنيفاتهم أو ربط Telegram.'],
        P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE => ['intake', 'تحديد تصنيفات المشغّلين — كل التصنيفات', 'صلاحية عامة على كل التصنيفات، وليست مقصورة على تصنيف صاحبها: تحديد التصنيفات التي يخدمها أي مشغّل، ويمكن أن تكون أكثر من تصنيف. لا يغيّر صاحبها تصنيفات المشغّل الخاص به إلا المسؤول.'],
        P::INTAKE_OPERATORS_TELEGRAM_MANAGE => ['intake', 'ربط Telegram للمشغّلين — كل التصنيفات', 'صلاحية عامة على كل التصنيفات: إضافة مشغّل تجعل حساب Telegram المرتبط بالمستخدم يعمل كمشغّل في البوت. لا تحدد معرّفاً بنفسها، فالمعرّف يُربط من صفحة المستخدمين، ولا تملك أي مجموعة محادثات. لا تعمل إلا مع «إدارة المشغّلين».'],
        P::INTAKE_SUPERVISORS_MANAGE => ['intake', 'إدارة مشرفي التصنيفات — كل التصنيفات', 'صلاحية عامة على كل التصنيفات، وليست مقصورة على تصنيف صاحبها: دعوة المشرفين وربطهم بحساباتهم وإيقافهم وحذفهم، دون تحديد تصنيفهم أو ربط Telegram.'],
        P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE => ['intake', 'تحديد تصنيف المشرف — كل التصنيفات', 'صلاحية عامة على كل التصنيفات، وليست مقصورة على تصنيف صاحبها: اختيار التصنيف الواحد الذي يوافق أي مشرف على طلباته، عند الدعوة أو لاحقاً. لا يغيّر أحد تصنيفه بنفسه.'],
        P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE => ['intake', 'ربط Telegram للمشرفين — كل التصنيفات', 'صلاحية عامة على كل التصنيفات: ربط محادثة Telegram بالمشرف وفكّها، ومنها المحادثة المذكورة في دعوته. لا تعمل إلا مع «إدارة مشرفي التصنيفات».'],
        P::INTAKE_REQUESTS_SUBMIT_ANYWHERE => ['intake', 'إرسال الطلبات إلى جميع التصنيفات', 'يسمح لمن يحق له تقديم الطلبات أصلاً (مرسل أو مشرف تصنيف أو مشغّل) بتقديمها لأي تصنيف وجهة وجهة فرعية نشطة. لا يمنحه عرض الحسابات أو إدارتها، ولا الموافقة على الطلبات أو معالجتها، ولا يجعل غيرهم مقدّماً للطلبات.'],

        // -- الإضافات ----------------------------------------------------------
        P::PAIRED_DEVICES_MANAGE => ['extensions', 'ربط إضافة المتصفح', 'ربط الإضافة بحساب الشخص وإدارة أجهزته.'],
        P::STARLINK_OPERATIONS_USE => ['extensions', 'تشغيل عمليات Starlink', 'استخدام عمليات Starlink من الإضافة الموحدة على جميع الحسابات، مستقلاً عن نطاق الحسابات في الموقع والبوت.'],
        P::STARLINK_OPERATIONS_AUDIT_VIEW => ['extensions', 'عرض سجل عمليات Starlink', 'رؤية من نفّذ أي عملية على أي حساب Starlink، والتغييرات التي رصدتها المزامنة دون عملية مسجلة.'],

        // -- الباقات ----------------------------------------------------------
        P::PLANS_MANAGE => ['plans', 'إدارة كتالوج الباقات', 'إنشاء الباقات التجارية وتسعيرها وربطها بمنتجات Starlink وتفعيلها وتعطيلها وأرشفتها.'],

        // -- المستخدمون والصلاحيات --------------------------------------------
        P::PERMISSIONS_MANAGE => ['users_permissions', 'إدارة الأدوار والصلاحيات', 'تعديل الأدوار ومنح الصلاحيات الفردية وسحبها.'],
        P::ACCOUNTS_SCOPE_GRANTS_MANAGE => ['users_permissions', 'إدارة نطاق الحسابات', 'تحديد الحسابات التي يراها كل شخص.'],
    ];

    public function __construct(private readonly P $permissions) {}

    /**
     * The catalog as the page consumes it: groups in order, each entry with
     * its tier flags.
     *
     * @return list<array{key:string,title:string,permissions:list<array<string,mixed>>}>
     */
    public function grouped(): array
    {
        $groups = [];
        foreach (self::GROUPS as $group => $title) {
            $groups[$group] = ['key' => $group, 'title' => $title, 'permissions' => []];
        }

        foreach (self::ENTRIES as $key => [$group, $label, $description]) {
            $groups[$group]['permissions'][] = [
                'key' => $key,
                'label' => $label,
                'description' => $description,
                'explicit_only' => $this->permissions->isExplicitOnly($key),
                'billing_allowed' => $this->permissions->isBillingAllowed($key),
            ];
        }

        return array_values($groups);
    }

    public function label(string $key): string
    {
        return self::ENTRIES[$key][1] ?? $key;
    }
}
