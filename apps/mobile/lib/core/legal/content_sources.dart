/// Who the app's content comes from. Shown on the «Sources» page and added
/// to the licences; the terms of several ask for these words to be shown.
const contentSources = [
  (
    name: 'Tanzil Project',
    en:
        'Quran text: Tanzil Project (tanzil.net), used under its terms: the '
        'text is reproduced verbatim with no changes.',
    ar:
        'نص القرآن: مشروع تنزيل (tanzil.net) وفق شروطه: يُنقل النص كما هو '
        'دون أي تغيير.',
  ),
  (
    name: 'Quran Foundation',
    en:
        'Mushaf pages, tafsir, translations and some recitations: Quran '
        'Foundation (quran.foundation) Content API, under its terms of use.',
    ar:
        'صفحات المصحف والتفسير والترجمات وبعض التلاوات: Quran Foundation '
        '(quran.foundation) وفق شروط استخدامها.',
  ),
  (
    name: 'MP3Quran',
    en:
        'Recitations and verse timings: MP3Quran (mp3quran.net), and '
        'recordings published by Yousef Heiba.',
    ar:
        'التلاوات وتوقيت الآيات: MP3Quran (mp3quran.net)، وتسجيلات نشرها '
        'يوسف هيبة.',
  ),
  (
    name: 'HadeethEnc',
    en:
        'Hadiths, grades and explanations: the Encyclopedia of Translated '
        'Prophetic Hadiths (hadeethenc.com).',
    ar:
        'الأحاديث ودرجاتها وشروحها: موسوعة الأحاديث النبوية المترجمة '
        '(hadeethenc.com).',
  ),
  (
    name: 'Hisn al-Muslim',
    en:
        "Adhkar and supplications: Hisn al-Muslim by Sa'id ibn Ali ibn Wahf "
        'Al-Qahtani, with narrations from HadeethEnc and Sunnah.com.',
    ar:
        'الأذكار والأدعية: «حصن المسلم» لسعيد بن علي بن وهف القحطاني، مع '
        'روايات من HadeethEnc وSunnah.com.',
  ),
  (
    name: 'Quran.com',
    en: 'Quranic supplication topics: Quran.com.',
    ar: 'موضوعات الأدعية القرآنية: Quran.com.',
  ),
  (
    name: 'Egyptian Radio',
    en:
        'Holy Quran Radio from Cairo: the National Media Authority of Egypt '
        '(misrquran.gov.eg).',
    ar:
        'إذاعة القرآن الكريم من القاهرة: الهيئة الوطنية للإعلام المصرية '
        '(misrquran.gov.eg).',
  ),
];

/// The adhan recordings, all from Wikimedia Commons.
const adhanRecordings = [
  (author: 'Andrewler', file: 'Azan.ogg', license: 'CC BY-SA 4.0'),
  (
    author: 'Seyfula Islam',
    file: 'Adhan,_Great_Mosque_of_Mecca_-_Jan_21,_2013.webm',
    license: 'CC BY 3.0',
  ),
  (
    author: 'Islamic Center Malmö',
    file: 'Eid_al-Fitr_Fajr_azan_at_Malmö_Mosque_-_19_August_2012.webm',
    license: 'CC BY 3.0',
  ),
];
