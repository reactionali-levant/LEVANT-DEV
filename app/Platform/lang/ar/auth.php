<?php

declare(strict_types=1);

/*
 * Server-side messages used in API responses. The SPA shows these directly
 * (Arabic text comes back from the backend), so the localisation surface
 * for auth is here, not duplicated in the React i18n file.
 */
return [
    'failed' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
    'throttle' => 'تجاوزت عدد المحاولات. حاول بعد :seconds ثانية.',
    'invite_invalid' => 'الدعوة غير صالحة أو منتهية الصلاحية.',
    // Acceptance is all-or-nothing: when the account's assignment cannot be
    // completed nothing is created, and the same invitation link still works.
    'invite_email_taken' => 'هذا البريد مرتبط بحساب موجود بالفعل، ولم يُغيَّر شيء فيه. إذا كان الحساب لك فسجّل الدخول بكلمة مرورك، وإذا كان لشخص آخر فتواصل مع المسؤول لإصدار دعوة ببريدك أنت.',
    'invite_provisioning_failed' => 'تعذّر إكمال إعداد الحساب، ولم يُنشأ أي حساب. دعوتك ما تزال صالحة — تواصل مع المسؤول ثم افتح الرابط نفسه مجدداً.',
    'unauthenticated' => 'يجب تسجيل الدخول للمتابعة.',
    'account_disabled' => 'تم تعطيل الحساب. تواصل مع المسؤول.',

    '2fa' => [
        'invalid_code' => 'الرمز غير صحيح. حاول مرة أخرى.',
        'throttled' => 'محاولات كثيرة. حاول بعد :seconds ثانية.',
        'required' => 'يلزم التحقق بعاملين لمتابعة هذا الإجراء.',
        'fresh_required' => 'يلزم تأكيد التحقق بعاملين خلال آخر :minutes دقيقة.',
        'setup_required' => 'يجب إعداد التحقق بعاملين أولاً.',
        'already_enrolled' => 'التحقق بعاملين مفعّل لحسابك بالفعل.',
        'not_enrolled' => 'التحقق بعاملين غير مفعّل لحسابك.',
    ],
];
