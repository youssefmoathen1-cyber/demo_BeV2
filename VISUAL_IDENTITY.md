# البصمة البصرية (Visual Identity) — Be Center

## 1. لوحة الألوان (Color Palette)
| الاسم | Hex | الاستخدام |
|---|---|---|
| بيج رملي فاتح | `#E3CAA5` | خلفية أساسية |
| بني داكن | `#6E4B2A` | شريط علوي، نصوص أساسية، primary |
| أبيض نقي | `#FFFFFF` | "دعوة خاصة"، الشعار |
| برونز/بني محروق | `#B8864B` | أيقونات، شعار "Be" |
| بني فاتح (نص مuted) | `#7A5A3A` | نصوص ثانوية |
| بني غامق (dark) | `#3E2A1A` | نصوص داكنة |

## 2. الخطوط (Typography)
- **العنوان الرئيسي**: خط عربي حر (Calligraphy) عريض.
- **اسم الجهة**: خط عربي كلاسيكي (نسخ/ثلث) باللون الأبيض داخل شريط بني.
- **النصوص التفصيلية**: خط حديث مقروء (Cairo/Tajawal).
- **الشعار**: "Be" (Serif) + "Aesthetic & Dentistry" (Sans-serif).
- **خط MF SADU** (مرفق في `Fonts.zip`): Thin (300), Regular (400), Medium (500). مُثبّت في `assets/fonts/MF_SADU/` mit `@font-face` في `assets/css/custom.css` و `assets/css/landing_identity.css`.

## 3. العناصر البصرية (Visual Elements)
- خلفية مموجة (خطوط منحنية رفيعة بني فاتح).
- شريط أفقي بني (Banner) في الأعلى.
- خط فاصل مموج.
- تسلسل هرمي: عنوان -> اسم الجهة -> نص دعوة -> تفاصيل (مكان/زمان) -> شعار.

## 4. الأيقونات (Iconography)
- أيقونات مسطحة (Flat) باللون البني.
- تقويم (Calendar) بجانب التاريخ: 25/9/2026.
- ساعة (Clock) بجانب الوقت: الساعة 7.

## 5. الشعار (Logo)
- حروف "Be" بتداخل أنيق، نهاية "e" تصنع إطارًا بيضاويًا.
- "Aesthetic & Dentistry" بجانب الشعار.
- يظهر في Footer.

## 6. الأسلوب (Vibe & Tone)
- فخامة ورقي (Luxury) — ألوان ترابية/ذهبية.
- دفء واحترافية.
- بساطة (Minimalism) — 의존 على الخطوط والألوان والمساحات.

## 7. التطبيق في النظام (Implementation)
- جدول `styles`: ثيم `be_themes` (style_key) mit CSS variables (primary #6E4B2A، bg #E3CAA5، font MF SADU).
- `assets/css/custom.css`: @font-face لـ MF SADU.
- `assets/css/landing_identity.css`: تطبيق البصمة على صفحة الهبوط (becenter.co).
- `pages/dashboard/dashboard.php`: استخدام متغيرات الثيم.
- `pages/users/profile.php`: جلب الثيمات من جدول `styles` فقط (DB-driven).

## 8. ملفات الخطوط
- `assets/fonts/MF_SADU/MF_SADU_Thin.ttf`
- `assets/fonts/MF_SADU/MF_SADU_Regular.ttf`
- `assets/fonts/MF_SADU/MF_SADU_Medium.ttf`
