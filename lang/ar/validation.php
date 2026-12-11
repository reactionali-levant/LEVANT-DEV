<?php

declare(strict_types=1);

/*
 * Arabic wording for the validation rules this application uses.
 *
 * The app's locale is `ar` and there was no Arabic file, so every field error
 * fell back to Laravel's English — «The name field is required.» — beside an
 * Arabic form (FE-04). These sentences are shown next to the field they are
 * about, so they do not repeat its name: a field's English key inside an
 * Arabic sentence would be the same leak in a smaller box.
 *
 * A rule missing here still falls back to English (`fallback_locale`); add it
 * here rather than in a controller.
 */
return [
    'accepted' => 'يجب الموافقة على هذا الحقل.',
    'after' => 'يجب أن يكون التاريخ بعد :date.',
    'after_or_equal' => 'يجب أن يكون التاريخ في :date أو بعده.',
    'array' => 'يجب أن تكون القيمة قائمة.',
    'before' => 'يجب أن يكون التاريخ قبل :date.',
    'before_or_equal' => 'يجب أن يكون التاريخ في :date أو قبله.',
    'between' => [
        'array' => 'يجب أن تحتوي القائمة على :min إلى :max عناصر.',
        'file' => 'يجب أن يكون حجم الملف بين :min و:max كيلوبايت.',
        'numeric' => 'يجب أن تكون القيمة بين :min و:max.',
        'string' => 'يجب أن يكون الطول بين :min و:max حرفاً.',
    ],
    'boolean' => 'يجب أن تكون القيمة نعم أو لا.',
    'confirmed' => 'التأكيد لا يطابق القيمة.',
    'current_password' => 'كلمة المرور غير صحيحة.',
    'date' => 'التاريخ غير صالح.',
    'date_format' => 'يجب أن يكون التاريخ بالشكل :format.',
    'different' => 'يجب أن تختلف هذه القيمة عن الحقل المرتبط بها.',
    'digits' => 'يجب أن تتكون القيمة من :digits أرقام.',
    'digits_between' => 'يجب أن تتكون القيمة من :min إلى :max أرقام.',
    'distinct' => 'هذه القيمة مكررة.',
    'email' => 'البريد الإلكتروني غير صالح.',
    'exists' => 'القيمة المختارة غير موجودة.',
    'file' => 'يجب اختيار ملف.',
    'filled' => 'هذا الحقل لا يقبل قيمة فارغة.',
    'image' => 'يجب أن يكون الملف صورة.',
    'in' => 'القيمة المختارة غير صالحة.',
    'integer' => 'يجب أن تكون القيمة عدداً صحيحاً.',
    'ip' => 'عنوان IP غير صالح.',
    'json' => 'القيمة ليست JSON صالحاً.',
    'max' => [
        'array' => 'يجب ألا تتجاوز القائمة :max عناصر.',
        'file' => 'يجب ألا يتجاوز حجم الملف :max كيلوبايت.',
        'numeric' => 'يجب ألا تتجاوز القيمة :max.',
        'string' => 'يجب ألا يتجاوز الطول :max حرفاً.',
    ],
    'mimes' => 'نوع الملف غير مقبول. المقبول: :values.',
    'mimetypes' => 'نوع الملف غير مقبول. المقبول: :values.',
    'min' => [
        'array' => 'يجب أن تحتوي القائمة على :min عناصر على الأقل.',
        'file' => 'يجب ألا يقل حجم الملف عن :min كيلوبايت.',
        'numeric' => 'يجب ألا تقل القيمة عن :min.',
        'string' => 'يجب ألا يقل الطول عن :min أحرف.',
    ],
    'not_in' => 'القيمة المختارة غير صالحة.',
    'numeric' => 'يجب أن تكون القيمة رقماً.',
    'present' => 'هذا الحقل مطلوب ولو كان فارغاً.',
    'prohibited' => 'هذا الحقل غير مسموح.',
    'regex' => 'الصيغة غير صالحة.',
    'required' => 'هذا الحقل مطلوب.',
    'required_if' => 'هذا الحقل مطلوب في هذه الحالة.',
    'required_unless' => 'هذا الحقل مطلوب في هذه الحالة.',
    'required_with' => 'هذا الحقل مطلوب مع الحقول المرتبطة به.',
    'required_without' => 'هذا الحقل مطلوب عند ترك الحقول المرتبطة به فارغة.',
    'same' => 'يجب أن تطابق هذه القيمة الحقل المرتبط بها.',
    'size' => [
        'array' => 'يجب أن تحتوي القائمة على :size عناصر.',
        'file' => 'يجب أن يكون حجم الملف :size كيلوبايت.',
        'numeric' => 'يجب أن تكون القيمة :size.',
        'string' => 'يجب أن يكون الطول :size أحرف.',
    ],
    'string' => 'يجب أن تكون القيمة نصاً.',
    'ulid' => 'المعرّف غير صالح.',
    'unique' => 'هذه القيمة مستخدمة من قبل.',
    'url' => 'الرابط غير صالح.',
    'uuid' => 'المعرّف غير صالح.',
];
