<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

/**
 * كروت جاهزة للبداية، تُعدَّل بعد ذلك من شاشة التخصصات. يراجعها طبيب التخصص قبل التشغيل.
 * الخيار: [الاسم، كلمات البحث، هل له جهة يمين/يسار].
 */
final class SpecialtyCardTemplates
{
    public static function all(): array
    {
        return [
            'orthopedics' => [
                'name'      => 'العظام',
                'fields'    => [
                    ['label' => 'تاريخ الإصابة', 'english_label' => 'DOT', 'type' => 'date', 'filled_by' => 'reception'],
                    ['label' => 'طريقة الإصابة', 'english_label' => 'MOT', 'type' => 'choice', 'filled_by' => 'reception', 'terms' => [
                        ['حادث سيارة', 'RTA road traffic accident حادث حركة عربية', false],
                        ['حادث دراجة نارية', 'motorcycle موتر', false],
                        ['حادث ركشة', 'rickshaw', false],
                        ['دهس', 'pedestrian صدمته عربية', false],
                        ['سقوط من ارتفاع', 'fall from height وقع', false],
                        ['سقوط على الأرض', 'simple fall وقع انزلق', false],
                        ['إصابة رياضية', 'sport كورة ملعب', false],
                        ['إصابة عمل', 'work injury آلة ماكينة', false],
                        ['طلق ناري', 'gunshot GSI رصاص', false],
                        ['شظية', 'shrapnel انفجار دانة', false],
                        ['ضرب', 'assault اعتداء', false],
                        ['بدون إصابة', 'no trauma', false],
                    ]],
                    ['label' => 'العملية', 'english_label' => 'Surgery', 'type' => 'choice', 'filled_by' => 'doctor', 'terms' => [
                        ['تثبيت بشريحة ومسامير', 'ORIF plate screws عظم كسر', true],
                        ['مسمار نخاعي', 'IMN nail عظم كسر', true],
                        ['مثبت خارجي', 'external fixator عظم كسر', true],
                        ['تثبيت بأسلاك', 'K-wire عظم كسر', true],
                        ['رد مغلق وجبس', 'closed reduction cast POP عظم كسر', true],
                        ['تنظيف جرح', 'debridement', true],
                        ['إزالة شرائح ومسامير', 'implant removal', true],
                        ['تغيير مفصل الركبة', 'TKR knee replacement', true],
                        ['تغيير مفصل الورك', 'THR hip replacement حوض', true],
                        ['منظار الركبة', 'arthroscopy knee', true],
                        ['ترقيع عظم', 'bone graft', true],
                        ['بتر', 'amputation', true],
                    ]],
                ],
                'complaint' => [
                    ['ألم في الركبة', 'knee pain', true],
                    ['ألم في الظهر', 'back pain', false],
                    ['ألم في الساق', 'leg pain عظم', true],
                    ['ألم في الفخذ', 'thigh pain عظم', true],
                    ['ألم في الكتف', 'shoulder pain', true],
                    ['ألم في الرقبة', 'neck pain', false],
                    ['ألم في الورك', 'hip pain حوض', true],
                    ['ألم في الذراع', 'arm pain يد عظم', true],
                    ['ألم في الرسغ', 'wrist pain يد', true],
                    ['ألم في الكاحل', 'ankle pain قدم', true],
                    ['ألم في الكعب', 'heel pain قدم', true],
                    ['ألم في العظام', 'bone pain عظم', false],
                    ['تورم', 'swelling ورم', true],
                    ['صعوبة في المشي', 'limping difficulty walking عرج', false],
                    ['تنميل', 'numbness خدر', true],
                    ['تيبس المفصل', 'stiffness', true],
                    ['جرح', 'wound', true],
                    ['حمى', 'fever سخانة', false],
                    ['متابعة كسر', 'fracture follow up عظم', true],
                    ['متابعة بعد عملية', 'post op follow up', true],
                ],
                'diagnosis' => [
                    ['كسر في الساق', 'fracture tibia fibula عظم عظام', true],
                    ['كسر في الفخذ', 'fracture femur عظم عظام', true],
                    ['كسر عنق الفخذ', 'fracture neck of femur NOF حوض عظم عظام', true],
                    ['كسر في الساعد', 'fracture radius ulna forearm يد عظم عظام', true],
                    ['كسر في الرسغ', 'fracture distal radius colles wrist يد عظم عظام', true],
                    ['كسر في العضد', 'fracture humerus ذراع عظم عظام', true],
                    ['كسر في الترقوة', 'fracture clavicle كتف عظم عظام', true],
                    ['كسر في الكاحل', 'fracture ankle قدم عظم عظام', true],
                    ['كسر في القدم', 'fracture foot metatarsal عظم عظام', true],
                    ['كسر في اليد', 'fracture hand metacarpal أصبع عظم عظام', true],
                    ['كسر في الحوض', 'fracture pelvis عظم عظام', false],
                    ['كسر في فقرات الظهر', 'fracture spine vertebra عظم عظام', false],
                    ['كسر مركب', 'open compound fracture مفتوح عظم عظام', true],
                    ['كسر لم يلتئم', 'nonunion عظم عظام', true],
                    ['خلع الكتف', 'shoulder dislocation', true],
                    ['خلع الورك', 'hip dislocation حوض', true],
                    ['خشونة الركبة', 'knee osteoarthritis OA', true],
                    ['خشونة الورك', 'hip osteoarthritis OA حوض', true],
                    ['قطع الرباط الصليبي', 'ACL tear ركبة', true],
                    ['تمزق الغضروف الهلالي', 'meniscus tear ركبة', true],
                    ['التواء الكاحل', 'ankle sprain قدم', true],
                    ['انزلاق غضروفي', 'disc prolapse ظهر غضروف', false],
                    ['عرق النسا', 'sciatica ظهر', true],
                    ['التهاب العظم', 'osteomyelitis عظام', true],
                    ['هشاشة العظام', 'osteoporosis عظم', false],
                    ['متلازمة النفق الرسغي', 'carpal tunnel يد', true],
                    ['التهاب اللفافة الأخمصية', 'plantar fasciitis كعب قدم', true],
                ],
            ],

            'obgyn' => [
                'name'      => 'النساء والتوليد',
                'fields'    => [
                    ['label' => 'الحمل وآخر دورة', 'english_label' => 'LMP', 'type' => 'pregnancy', 'filled_by' => 'reception'],
                    ['label' => 'العملية', 'english_label' => 'Surgery', 'type' => 'choice', 'filled_by' => 'doctor', 'terms' => [
                        ['ولادة قيصرية', 'cesarean section CS', false],
                        ['كحت الرحم', 'D&C evacuation تنظيف', false],
                        ['ربط عنق الرحم', 'cerclage', false],
                        ['استئصال ورم ليفي', 'myomectomy', false],
                        ['استئصال الرحم', 'hysterectomy', false],
                        ['استئصال كيس مبيض', 'ovarian cystectomy', true],
                        ['منظار', 'laparoscopy hysteroscopy', false],
                    ]],
                ],
                'complaint' => [
                    ['متابعة حمل', 'antenatal ANC', false],
                    ['تأخر الدورة', 'missed period amenorrhea', false],
                    ['نزيف', 'bleeding', false],
                    ['ألم أسفل البطن', 'lower abdominal pain مغص', false],
                    ['دورة غير منتظمة', 'irregular period', false],
                    ['دورة غزيرة', 'menorrhagia heavy', false],
                    ['ألم مع الدورة', 'dysmenorrhea', false],
                    ['تأخر الحمل', 'infertility عقم', false],
                    ['إفرازات', 'discharge التهاب', false],
                    ['غثيان وقيء', 'vomiting nausea ترجيع', false],
                    ['قلة حركة الجنين', 'reduced fetal movement', false],
                    ['ألم الولادة', 'labour pain طلق', false],
                    ['صداع', 'headache', false],
                    ['متابعة بعد الولادة', 'postnatal', false],
                    ['تنظيم الأسرة', 'contraception family planning موانع', false],
                ],
                'diagnosis' => [
                    ['حمل طبيعي', 'normal pregnancy', false],
                    ['فقر دم مع الحمل', 'anemia انيميا', false],
                    ['ضغط الحمل', 'PIH gestational hypertension', false],
                    ['تسمم الحمل', 'preeclampsia ضغط', false],
                    ['سكري الحمل', 'gestational diabetes GDM', false],
                    ['قيء الحمل الشديد', 'hyperemesis', false],
                    ['تهديد بالإجهاض', 'threatened abortion نزيف', false],
                    ['إجهاض غير مكتمل', 'incomplete abortion نزيف', false],
                    ['حمل خارج الرحم', 'ectopic pregnancy', false],
                    ['مشيمة منزاحة', 'placenta previa نزيف', false],
                    ['حمل توأم', 'twins', false],
                    ['التهاب مهبلي', 'vaginitis', false],
                    ['التهاب البول', 'UTI urinary', false],
                    ['التهاب الحوض', 'PID pelvic', false],
                    ['تكيس المبايض', 'PCOS', false],
                    ['كيس على المبيض', 'ovarian cyst', true],
                    ['أورام ليفية', 'fibroid رحم', false],
                    ['بطانة الرحم المهاجرة', 'endometriosis', false],
                    ['تأخر الحمل', 'infertility عقم', false],
                    ['هبوط الرحم', 'prolapse', false],
                ],
            ],

            'chest' => [
                'name'      => 'الصدرية',
                'fields'    => [
                    ['label' => 'آخر أزمة', 'english_label' => 'Last attack', 'type' => 'date', 'filled_by' => 'reception'],
                    ['label' => 'المهيجات', 'english_label' => 'Triggers', 'type' => 'choice', 'filled_by' => 'reception', 'terms' => [
                        ['تراب', 'dust غبار', false],
                        ['قطط في البيت', 'cats كدايس حيوانات', false],
                        ['دخان', 'smoke تدخين سجاير', false],
                        ['بخور وعطور', 'perfume', false],
                        ['برد', 'cold', false],
                        ['مجهود', 'exercise', false],
                    ]],
                ],
                'complaint' => [
                    ['ضيق في التنفس', 'dyspnea SOB نفس', false],
                    ['كحة', 'cough قحة سعال', false],
                    ['صفير في الصدر', 'wheeze', false],
                    ['ألم في الصدر', 'chest pain', false],
                    ['بلغم', 'sputum', false],
                    ['حمى', 'fever سخانة', false],
                ],
                'diagnosis' => [
                    ['أزمة', 'asthma ربو', false],
                    ['التهاب رئوي', 'pneumonia', false],
                    ['التهاب الشعب الهوائية', 'bronchitis', false],
                    ['انسداد رئوي مزمن', 'COPD', false],
                    ['درن', 'TB tuberculosis سل', false],
                    ['انصباب بلوري', 'pleural effusion', false],
                ],
            ],
        ];
    }

    /** قوائم كل التخصصات: أمراض مزمنة وحساسية يختارها الاستقبال بضغطة. */
    public static function general(): array
    {
        return [
            'chronic' => [
                ['ضغط', 'hypertension HTN', false],
                ['سكري', 'diabetes DM سكر', false],
                ['أزمة', 'asthma ربو', false],
                ['قلب', 'cardiac heart', false],
                ['كلى', 'renal kidney', false],
                ['كبد', 'liver hepatitis', false],
                ['غدة درقية', 'thyroid', false],
                ['صرع', 'epilepsy تشنج', false],
                ['أنيميا منجلية', 'sickle cell SCD', false],
                ['روماتيزم', 'rheumatoid arthritis', false],
            ],
            'alert' => [
                ['حساسية بنسلين', 'penicillin allergy', false],
                ['حساسية سلفا', 'sulfa allergy', false],
                ['حساسية مسكنات', 'NSAID aspirin اسبرين بروفين', false],
                ['حساسية تخدير', 'anesthesia بنج', false],
                ['يتناول مميع دم', 'anticoagulant warfarin سيولة', false],
            ],
        ];
    }
}
