/**
 * Centralised, employee-friendly Arabic copy for backend status codes.
 *
 * Every place that surfaces a non-success result to a user (extension Hub,
 * code-fetch responses, future telegram-via-web flows) goes through this
 * map so the wording stays consistent and never leaks raw technical
 * messages.
 */

export type StatusCopy = {
    title: string;
    body: string;
    tone: 'info' | 'warn' | 'error';
};

const map: Record<string, StatusCopy> = {
    found: {
        title: 'تم بنجاح',
        body:  'الكود ظاهر وقد نُسخ إلى الحافظة.',
        tone:  'info',
    },
    not_found: {
        title: 'لم يصل الكود بعد',
        body:  'لم يصل الكود بعد، حاول مرة أخرى بعد قليل.',
        tone:  'warn',
    },
    empty: {
        title: 'الصندوق فارغ',
        body:  'صندوق الوارد فارغ تماماً. سيظهر الكود بعد لحظة.',
        tone:  'warn',
    },
    auth_error: {
        title: 'إعدادات الحساب',
        body:  'تأكد من كلمة مرور البريد أو إعدادات الحساب — تواصل مع المسؤول.',
        tone:  'error',
    },
    forbidden_account: {
        title: 'صلاحيات الحساب',
        body:  'هذا الحساب غير مضاف ضمن صلاحياتك. تواصل مع المسؤول.',
        tone:  'error',
    },
    timeout: {
        title: 'الخدمة بطيئة',
        body:  'الخدمة بطيئة حالياً. حاول مرة أخرى بعد لحظة.',
        tone:  'warn',
    },
    network_error: {
        title: 'تعذّر الاتصال',
        body:  'تعذّر الاتصال بالخادم. تحقق من الشبكة وحاول من جديد.',
        tone:  'warn',
    },
    rate_limited: {
        title: 'محاولات كثيرة',
        body:  'محاولات كثيرة جداً. انتظر دقيقة ثم حاول.',
        tone:  'warn',
    },
    service_error: {
        title: 'خطأ مؤقّت',
        body:  'حصل خطأ مؤقّت في الخدمة. حاول لاحقاً.',
        tone:  'error',
    },
    invalid_input: {
        title: 'صيغة غير صحيحة',
        body:  'البريد أو الاسم المختصر غير صالح.',
        tone:  'error',
    },
    token_expired: {
        title: 'انتهت صلاحية الإضافة',
        body:  'انتهت صلاحية المفتاح. أعد الاقتران من صفحة الإقران.',
        tone:  'error',
    },
    reconnect_required: {
        title: 'إعادة الاقتران مطلوبة',
        body:  'افتح إعدادات الإضافة، احذف الجلسة الحالية، ثم أعد الاقتران.',
        tone:  'error',
    },
};

export function statusCopy(status: string | null | undefined): StatusCopy {
    if (status && Object.prototype.hasOwnProperty.call(map, status)) return map[status];
    return {
        title: 'حدث خطأ',
        body:  'حدث خطأ غير متوقع. حاول مرة أخرى.',
        tone:  'error',
    };
}
