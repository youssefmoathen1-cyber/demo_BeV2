<?php
/**
 * سجل عناصر نموذج المعاينة والخصائص القابلة للتعديل في مختبر الثيمات.
 * يُستخدم من index.php (العرض) و ajax.php (التحقق من المدخلات).
 *
 * أنواع التحكم (kind):
 *   color    — منتقي لون + حقل نص
 *   gradient — محرر تدرّج لوني (لونان + زاوية + تبديل الاتجاه)
 *   range    — شريط تقدير + حقل رقمي
 *   select   — قائمة منسدلة بقيم ثابتة
 *   font     — قائمة خطوط + إمكانية كتابة أي قيمة ورفع خط جديد
 *   text     — حقل نص حر
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

return [
    'props' => [
        'color' => [
            'label' => 'لون النص', 'type' => 'color', 'kind' => 'color',
        ],
        'background-color' => [
            'label' => 'لون الخلفية', 'type' => 'color', 'kind' => 'color',
        ],
        'background-image' => [
            'label' => 'خلفية متدرجة', 'type' => 'gradient', 'kind' => 'gradient',
        ],
        'font-size' => [
            'label' => 'حجم الخط', 'type' => 'size', 'kind' => 'range',
            'min' => 8, 'max' => 72, 'step' => 1, 'unit' => 'px',
        ],
        'font-weight' => [
            'label' => 'وزن الخط', 'type' => 'text', 'kind' => 'select',
            'options' => ['400' => 'عادي (400)', '500' => 'متوسط (500)', '600' => 'شبه عريض (600)',
                '700' => 'عريض (700)', '800' => 'عريض جداً (800)', '900' => 'أسود (900)',
                'normal' => 'normal', 'bold' => 'bold'],
        ],
        'font-family' => [
            'label' => 'نوع الخط', 'type' => 'font', 'kind' => 'font',
            'options' => ['Tajawal', 'Almarai', 'Cairo', 'Amiri', 'Scheherazade New', 'MF SADU'],
        ],
        'border-color' => [
            'label' => 'لون الحدود', 'type' => 'color', 'kind' => 'color',
        ],
        'border-radius' => [
            'label' => 'انحناء الحواف', 'type' => 'size', 'kind' => 'range',
            'min' => 0, 'max' => 60, 'step' => 1, 'unit' => 'px',
        ],
        'padding' => [
            'label' => 'الحشو الداخلي', 'type' => 'text', 'kind' => 'range',
            'min' => 0, 'max' => 48, 'step' => 1, 'unit' => 'px',
        ],
        'line-height' => [
            'label' => 'ارتفاع السطر', 'type' => 'text', 'kind' => 'range',
            'min' => 0.8, 'max' => 3, 'step' => 0.1, 'unit' => '',
        ],
        'text-align' => [
            'label' => 'محاذاة النص', 'type' => 'text', 'kind' => 'select',
            'options' => ['right' => 'يمين', 'left' => 'يسار', 'center' => 'وسط', 'justify' => 'ضبط'],
        ],
        'box-shadow' => [
            'label' => 'الظل', 'type' => 'text', 'kind' => 'text',
        ],
        'opacity' => [
            'label' => 'الشفافية', 'type' => 'text', 'kind' => 'range',
            'min' => 0, 'max' => 1, 'step' => 0.05, 'unit' => '',
        ],
    ],

    'elements' => [
        'top_bar'        => 'الشريط العلوي للنموذج',
        'top_user'       => 'مجموعة المستخدم في الشريط',
        'top_user_name'  => 'اسم المستخدم (admin)',
        'top_user_role'  => 'الكلمة التعريفية (مدير النظام)',
        'top_user_badge' => 'شارة التنبيهات',
        'top_search'     => 'خانة البحث في الشريط',
        'top_brand'      => 'اسم المركز في الشريط',
        'page_title'     => 'عنوان الصفحة (المقبوضات)',
        'page_subtitle'  => 'سطر التاريخ أسفل العنوان',
        'btn_new'        => 'زر إيصال جديد',
        'btn_report'     => 'زر تقرير المقبوضات',
        'btn_export'     => 'زر التصدير',
        'stat_card_1'    => 'بطاقة إحصائية ١ (صافي المقبوضات)',
        'stat_value_1'   => 'رقم البطاقة ١',
        'stat_label_1'   => 'تسمية البطاقة ١',
        'stat_card_2'    => 'بطاقة إحصائية ٢ (صافي اليوم)',
        'stat_value_2'   => 'رقم البطاقة ٢',
        'stat_label_2'   => 'تسمية البطاقة ٢',
        'stat_card_3'    => 'بطاقة إحصائية ٣ (الإيرادات)',
        'stat_value_3'   => 'رقم البطاقة ٣',
        'stat_label_3'   => 'تسمية البطاقة ٣',
        'stat_card_4'    => 'بطاقة إحصائية ٤ (المرتجعات)',
        'stat_value_4'   => 'رقم البطاقة ٤',
        'stat_label_4'   => 'تسمية البطاقة ٤',
        'filter_card'    => 'بطاقة الفلاتر',
        'filter_input'   => 'خانة البحث في الفلاتر',
        'filter_select'  => 'قائمة الفلاتر',
        'filter_search'  => 'زر البحث',
        'quick_filter'   => 'أزرار التصفية السريعة',
        'empty_state'    => 'بطاقة الحالة الفارغة',
        'empty_icon'     => 'أيقونة الحالة الفارغة',
        'empty_title'    => 'عنوان الحالة الفارغة',
        'empty_text'     => 'نص الحالة الفارغة',
        'empty_button'   => 'زر إضافة إيصال في الحالة الفارغة',
        'side_header'    => 'رأس القائمة الجانبية',
        'side_group'     => 'مجموعة في القائمة الجانبية',
        'side_item'      => 'عنصر في القائمة الجانبية',
        'side_item_active' => 'عنصر مُفعّل في القائمة الجانبية',

        // الأيقونات: تُرث لونها من --icon-color في custom.css (قاعدة !important).
        'icon_top_user'      => 'أيقونة المستخدم في الشريط',
        'icon_top_search'    => 'أيقونة البحث في الشريط',
        'icon_top_brand'     => 'أيقونة الإعدادات في الشريط',
        'icon_page_title'    => 'أيقونة عنوان المقبوضات',
        'icon_page_subtitle' => 'أيقونة التاريخ',
        'icon_btn_new'       => 'أيقونة إيصال جديد',
        'icon_btn_report'    => 'أيقونة تقرير المقبوضات',
        'icon_btn_export'    => 'أيقونة التصدير',
        'icon_stat_1'        => 'أيقونة البطاقة ١',
        'icon_stat_2'        => 'أيقونة البطاقة ٢',
        'icon_stat_3'        => 'أيقونة البطاقة ٣',
        'icon_stat_4'        => 'أيقونة البطاقة ٤',
        'icon_filter_search' => 'أيقونة خانة البحث في الفلاتر',
        'icon_filter_person' => 'أيقونة منفذ الإجراء',
        'icon_filter_method' => 'أيقونة طريقة القبض',
        'icon_filter_currency' => 'أيقونة العملة',
        'icon_filter_submit' => 'أيقونة زر البحث',
        'icon_empty_button'  => 'أيقونة زر الإضافة في الحالة الفارغة',
        'icon_side_group'    => 'أيقونة مجموعة القائمة الجانبية',
        'icon_side_item'     => 'أيقونات عناصر القائمة الجانبية',
    ],
];
