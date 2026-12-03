<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The client-supplied university subject list (2026-12-03): 10 categories. Seeding is idempotent (keyed by slug), so it can run
 * from the migration on every environment and never duplicates or overwrites admin edits to existing rows.
 * Category names carry EN/AR/HE; subject names carry EN/AR/HE (admin-editable; the API falls back to English when a translation is empty).
 */
final class SubjectCatalog
{
    public const CATEGORIES = [
        'humanities' => ['Humanities', 'العلوم الإنسانية', 'מדעי הרוח', ['History', 'Philosophy', 'Linguistics', 'English Literature', 'Comparative Literature', 'Hebrew Literature', 'Jewish History', 'Jewish Philosophy', 'Bible Studies', 'Talmud', 'Archaeology', 'Art History', 'Classics', 'Middle Eastern & Islamic Studies', 'Arabic', 'East Asian Studies', 'Musicology', 'Theatre Studies', 'Film Studies']],
        'social-sciences' => ['Social Sciences', 'العلوم الاجتماعية', 'מדעי החברה', ['Psychology', 'Economics', 'Sociology', 'Anthropology', 'Political Science', 'International Relations', 'Communication & Journalism', 'Criminology', 'Geography', 'Social Work', 'Public Policy', 'Cognitive Science', 'Gender Studies']],
        'exact-sciences' => ['Exact Sciences', 'العلوم الدقيقة', 'מדעים מדויקים', ['Mathematics', 'Applied Mathematics', 'Physics', 'Chemistry', 'Computer Science', 'Statistics', 'Data Science', 'Earth Sciences', 'Atmospheric Sciences']],
        'life-sciences' => ['Life Sciences', 'علوم الحياة', 'מדעי החיים', ['Biology', 'Biochemistry', 'Biotechnology', 'Microbiology', 'Neuroscience', 'Genetics', 'Ecology', 'Environmental Sciences', 'Marine Sciences']],
        'engineering' => ['Engineering', 'الهندسة', 'הנדסה', ['Electrical Engineering', 'Mechanical Engineering', 'Software Engineering', 'Computer Engineering', 'Industrial Engineering & Management', 'Civil Engineering', 'Chemical Engineering', 'Biomedical Engineering', 'Aerospace Engineering', 'Materials Engineering', 'Environmental Engineering', 'Data & Information Engineering']],
        'medicine-health' => ['Medicine & Health Professions', 'الطب والمهن الصحية', 'רפואה ומקצועות הבריאות', ['Medicine', 'Dental Medicine', 'Nursing', 'Pharmacy', 'Physiotherapy', 'Occupational Therapy', 'Communication Disorders', 'Nutrition', 'Public Health', 'Emergency Medicine (Paramedics)', 'Medical Laboratory Sciences', 'Optometry']],
        'law-business' => ['Law & Business', 'القانون والأعمال', 'משפטים ועסקים', ['Law', 'Business Administration', 'Accounting', 'Finance', 'Information Systems', 'Marketing', 'Logistics']],
        'agriculture-veterinary' => ['Agriculture & Veterinary', 'الزراعة والطب البيطري', 'חקלאות ווטרינריה', ['Agricultural Sciences', 'Plant Sciences', 'Animal Sciences', 'Food Science & Nutrition', 'Veterinary Medicine']],
        'education' => ['Education', 'التربية والتعليم', 'חינוך', ['Education', 'Teaching (by subject)', 'Special Education', 'Early Childhood Education', 'Learning Disabilities']],
        'arts-design' => ['Arts & Design', 'الفنون والتصميم', 'אמנות ועיצוב', ['Architecture', 'Landscape Architecture', 'Industrial Design', 'Visual Communication', 'Fine Arts', 'Fashion Design', 'Music', 'Dance', 'Film & Television', 'Photography', 'Interior Design']],
    ];

    /** English name => [Arabic, Hebrew]. Applied only where the stored translation is still empty, so admin edits are never overwritten. */
    public const TRANSLATIONS = [
        'History' => ['التاريخ', 'היסטוריה'],
        'Philosophy' => ['الفلسفة', 'פילוסופיה'],
        'Linguistics' => ['اللسانيات', 'בלשנות'],
        'English Literature' => ['الأدب الإنجليزي', 'ספרות אנגלית'],
        'Comparative Literature' => ['الأدب المقارن', 'ספרות משווה'],
        'Hebrew Literature' => ['الأدب العبري', 'ספרות עברית'],
        'Jewish History' => ['التاريخ اليهودي', 'היסטוריה יהודית'],
        'Jewish Philosophy' => ['الفلسفة اليهودية', 'מחשבת ישראל'],
        'Bible Studies' => ['دراسات الكتاب المقدس', 'מקרא'],
        'Talmud' => ['التلمود', 'תלמוד'],
        'Archaeology' => ['علم الآثار', 'ארכאולוגיה'],
        'Art History' => ['تاريخ الفن', 'תולדות האמנות'],
        'Classics' => ['الدراسات الكلاسيكية', 'לימודי קלסיקה'],
        'Middle Eastern & Islamic Studies' => ['دراسات الشرق الأوسط والدراسات الإسلامية', 'לימודי המזרח התיכון ואסלאם'],
        'Arabic' => ['اللغة العربية', 'ערבית'],
        'East Asian Studies' => ['دراسات شرق آسيا', 'לימודי מזרח אסיה'],
        'Musicology' => ['علم الموسيقى', 'מוזיקולוגיה'],
        'Theatre Studies' => ['دراسات المسرح', 'לימודי תיאטרון'],
        'Film Studies' => ['دراسات السينما', 'לימודי קולנוע'],
        'Psychology' => ['علم النفس', 'פסיכולוגיה'],
        'Economics' => ['الاقتصاد', 'כלכלה'],
        'Sociology' => ['علم الاجتماع', 'סוציולוגיה'],
        'Anthropology' => ['الأنثروبولوجيا', 'אנתרופולוגיה'],
        'Political Science' => ['العلوم السياسية', 'מדע המדינה'],
        'International Relations' => ['العلاقات الدولية', 'יחסים בינלאומיים'],
        'Communication & Journalism' => ['الإعلام والصحافة', 'תקשורת ועיתונאות'],
        'Criminology' => ['علم الجريمة', 'קרימינולוגיה'],
        'Geography' => ['الجغرافيا', 'גאוגרפיה'],
        'Social Work' => ['الخدمة الاجتماعية', 'עבודה סוציאלית'],
        'Public Policy' => ['السياسات العامة', 'מדיניות ציבורית'],
        'Cognitive Science' => ['العلوم المعرفية', 'מדעי הקוגניציה'],
        'Gender Studies' => ['دراسات النوع الاجتماعي', 'לימודי מגדר'],
        'Mathematics' => ['الرياضيات', 'מתמטיקה'],
        'Applied Mathematics' => ['الرياضيات التطبيقية', 'מתמטיקה שימושית'],
        'Physics' => ['الفيزياء', 'פיזיקה'],
        'Chemistry' => ['الكيمياء', 'כימיה'],
        'Computer Science' => ['علوم الحاسوب', 'מדעי המחשב'],
        'Statistics' => ['الإحصاء', 'סטטיסטיקה'],
        'Data Science' => ['علم البيانات', 'מדעי הנתונים'],
        'Earth Sciences' => ['علوم الأرض', 'מדעי כדור הארץ'],
        'Atmospheric Sciences' => ['علوم الغلاف الجوي', 'מדעי האטמוספרה'],
        'Biology' => ['الأحياء', 'ביולוגיה'],
        'Biochemistry' => ['الكيمياء الحيوية', 'ביוכימיה'],
        'Biotechnology' => ['التقنية الحيوية', 'ביוטכנולוגיה'],
        'Microbiology' => ['علم الأحياء الدقيقة', 'מיקרוביולוגיה'],
        'Neuroscience' => ['علم الأعصاب', 'מדעי המוח'],
        'Genetics' => ['علم الوراثة', 'גנטיקה'],
        'Ecology' => ['علم البيئة', 'אקולוגיה'],
        'Environmental Sciences' => ['العلوم البيئية', 'מדעי הסביבה'],
        'Marine Sciences' => ['علوم البحار', 'מדעי הים'],
        'Electrical Engineering' => ['الهندسة الكهربائية', 'הנדסת חשמל'],
        'Mechanical Engineering' => ['الهندسة الميكانيكية', 'הנדסת מכונות'],
        'Software Engineering' => ['هندسة البرمجيات', 'הנדסת תוכנה'],
        'Computer Engineering' => ['هندسة الحاسوب', 'הנדסת מחשבים'],
        'Industrial Engineering & Management' => ['الهندسة الصناعية والإدارة', 'הנדסת תעשייה וניהול'],
        'Civil Engineering' => ['الهندسة المدنية', 'הנדסה אזרחית'],
        'Chemical Engineering' => ['الهندسة الكيميائية', 'הנדסה כימית'],
        'Biomedical Engineering' => ['الهندسة الطبية الحيوية', 'הנדסה ביו-רפואית'],
        'Aerospace Engineering' => ['هندسة الطيران والفضاء', 'הנדסת אוירונוטיקה וחלל'],
        'Materials Engineering' => ['هندسة المواد', 'הנדסת חומרים'],
        'Environmental Engineering' => ['الهندسة البيئية', 'הנדסת סביבה'],
        'Data & Information Engineering' => ['هندسة البيانات والمعلومات', 'הנדסת נתונים ומידע'],
        'Medicine' => ['الطب', 'רפואה'],
        'Dental Medicine' => ['طب الأسنان', 'רפואת שיניים'],
        'Nursing' => ['التمريض', 'סיעוד'],
        'Pharmacy' => ['الصيدلة', 'רוקחות'],
        'Physiotherapy' => ['العلاج الطبيعي', 'פיזיותרפיה'],
        'Occupational Therapy' => ['العلاج الوظيفي', 'ריפוי בעיסוק'],
        'Communication Disorders' => ['اضطرابات التواصل', 'הפרעות בתקשורת'],
        'Nutrition' => ['التغذية', 'תזונה'],
        'Public Health' => ['الصحة العامة', 'בריאות הציבור'],
        'Emergency Medicine (Paramedics)' => ['طب الطوارئ (المسعفون)', 'רפואת חירום (פרמדיקים)'],
        'Medical Laboratory Sciences' => ['علوم المختبرات الطبية', 'מדעי המעבדה הרפואית'],
        'Optometry' => ['قياس البصر', 'אופטומטריה'],
        'Law' => ['القانون', 'משפטים'],
        'Business Administration' => ['إدارة الأعمال', 'מינהל עסקים'],
        'Accounting' => ['المحاسبة', 'חשבונאות'],
        'Finance' => ['التمويل', 'מימון'],
        'Information Systems' => ['نظم المعلومات', 'מערכות מידע'],
        'Marketing' => ['التسويق', 'שיווק'],
        'Logistics' => ['اللوجستيات', 'לוגיסטיקה'],
        'Agricultural Sciences' => ['العلوم الزراعية', 'מדעי החקלאות'],
        'Plant Sciences' => ['علوم النبات', 'מדעי הצמח'],
        'Animal Sciences' => ['علوم الحيوان', 'מדעי בעלי החיים'],
        'Food Science & Nutrition' => ['علوم الأغذية والتغذية', 'מדעי המזון והתזונה'],
        'Veterinary Medicine' => ['الطب البيطري', 'רפואה וטרינרית'],
        'Education' => ['التربية', 'חינוך'],
        'Teaching (by subject)' => ['التدريس (حسب المادة)', 'הוראה (לפי מקצוע)'],
        'Special Education' => ['التربية الخاصة', 'חינוך מיוחד'],
        'Early Childhood Education' => ['تربية الطفولة المبكرة', 'חינוך לגיל הרך'],
        'Learning Disabilities' => ['صعوبات التعلم', 'לקויות למידה'],
        'Architecture' => ['العمارة', 'אדריכלות'],
        'Landscape Architecture' => ['هندسة المناظر الطبيعية', 'אדריכלות נוף'],
        'Industrial Design' => ['التصميم الصناعي', 'עיצוב תעשייתי'],
        'Visual Communication' => ['التواصل البصري', 'תקשורת חזותית'],
        'Fine Arts' => ['الفنون الجميلة', 'אמנות'],
        'Fashion Design' => ['تصميم الأزياء', 'עיצוב אופנה'],
        'Music' => ['الموسيقى', 'מוזיקה'],
        'Dance' => ['الرقص', 'ריקוד'],
        'Film & Television' => ['السينما والتلفزيون', 'קולנוע וטלוויזיה'],
        'Photography' => ['التصوير الفوتوغرافي', 'צילום'],
        'Interior Design' => ['التصميم الداخلي', 'עיצוב פנים'],
    ];

    public static function seed(): void
    {
        $order = 0;
        foreach (self::CATEGORIES as $slug => [$en, $ar, $he, $subjects]) {
            $order += 10;
            $cat = DB::table('subject_categories')->where('slug', $slug)->first();
            $catId = $cat?->id ?? DB::table('subject_categories')->insertGetId([
                'slug' => $slug, 'name_en' => $en, 'name_ar' => $ar, 'name_he' => $he, 'sort_order' => $order, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($subjects as $i => $name) {
                $subSlug = $slug.'--'.Str::slug($name);
                [$ar, $he] = self::TRANSLATIONS[$name] ?? [null, null];
                if ($existing = DB::table('subjects')->where('slug', $subSlug)->first()) {
                    DB::table('subjects')->where('id', $existing->id)->whereNull('name_ar')->update(['name_ar' => $ar]);
                    DB::table('subjects')->where('id', $existing->id)->whereNull('name_he')->update(['name_he' => $he]);

                    continue;
                }
                DB::table('subjects')->insert([
                    'subject_category_id' => $catId, 'slug' => $subSlug, 'name_en' => $name, 'name_ar' => $ar, 'name_he' => $he, 'sort_order' => ($i + 1) * 10,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}
