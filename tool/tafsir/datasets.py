"""The three tafsir datasets of Madar Al-Huda release 1.0.0.

Every value here is either read from the source files or taken from the QUL
resource page that published them. Fields that could not be verified are
explicitly marked as unverified instead of being guessed.
"""

from __future__ import annotations

from dataclasses import dataclass, field

# Manifest format and published dataset version.
SCHEMA_VERSION = 1
DATASET_VERSION = "1.0.0"

# The numbering the app uses: Kufi, 6236 ayahs in 114 surahs.
VERSE_NUMBERING = "kufi-6236"
SURAH_COUNT = 114
AYAH_COUNT = 6236

QUL_LICENSE_UNCONFIRMED = (
    "QUL resource licence not yet confirmed (page states: treat as all rights "
    "reserved until confirmed). Project owner has approved use and "
    "redistribution for Madar Al-Huda; the QUL page remains the reference."
)


@dataclass(frozen=True)
class Dataset:
    """One tafsir, its files and what is known about it."""

    id: str
    db_file: str
    json_file: str
    name_ar: str
    name_en: str
    author_ar: str
    author_en: str
    language: str
    language_name_ar: str
    language_name_en: str
    direction: str
    source: str
    source_url: str
    resource_page: str
    qul_version: str
    qul_updated: str
    qul_json_md5: str
    work_ar: str
    work_en: str
    edition_verified: bool
    edition_note: str
    translator_en: str = ""
    notes: tuple[str, ...] = field(default_factory=tuple)

    @property
    def slug(self) -> str:
        return self.id

    def metadata(self) -> dict:
        """The public metadata.json body (also stored in the manifest)."""
        return {
            "id": self.id,
            "name_ar": self.name_ar,
            "name_en": self.name_en,
            "work_ar": self.work_ar,
            "work_en": self.work_en,
            "author_ar": self.author_ar,
            "author_en": self.author_en,
            "language": self.language,
            "language_name_ar": self.language_name_ar,
            "language_name_en": self.language_name_en,
            "direction": self.direction,
            "source": self.source,
            "source_url": self.source_url,
            "resource_page": self.resource_page,
            "source_resource_version": self.qul_version,
            "source_resource_updated": self.qul_updated,
            "source_json_md5": self.qul_json_md5,
            "edition_verified": self.edition_verified,
            "edition_note": self.edition_note,
            "translator_en": self.translator_en,
            "licence": QUL_LICENSE_UNCONFIRMED,
            "verse_numbering": VERSE_NUMBERING,
            "surah_count": SURAH_COUNT,
            "ayah_count": AYAH_COUNT,
            "notes": list(self.notes),
        }


DATASETS: tuple[Dataset, ...] = (
    Dataset(
        id="ar-ibn-kathir",
        db_file="ar-tafsir-ibn-kathir.db",
        json_file="ar-tafsir-ibn-kathir.json",
        name_ar="تفسير ابن كثير",
        name_en="Tafsir Ibn Kathir (Arabic)",
        work_ar="تفسير القرآن العظيم",
        work_en="Tafsir al-Qur'an al-'Azim",
        author_ar="إسماعيل بن عمر بن كثير (ت 774هـ)",
        author_en="Isma'il ibn 'Umar ibn Kathir (d. 774 AH)",
        language="ar",
        language_name_ar="العربية",
        language_name_en="Arabic",
        direction="rtl",
        source="Quranic Universal Library (QUL)",
        source_url="https://qul.tarteel.ai/resources/tafsir",
        resource_page="https://qul.tarteel.ai/resources/tafsir/22",
        qul_version="1742144730",
        qul_updated="2025-03-16",
        qul_json_md5="5b0025817be94fac4f3090a5eb6c1d2e",
        edition_verified=False,
        edition_note=(
            "The text carries a critical apparatus with manuscript sigla "
            "(أ، جـ، و، ط، م) and editor notes in double brackets, so it follows a "
            "multi-manuscript critical edition. The exact printed edition and its "
            "editor were not stated in the files and were not verified."
        ),
        notes=(
            "One passage often covers a group of consecutive ayahs; QUL stores "
            "the text once and points the other ayahs at it.",
            "Editor variant notes appear as [[ ... ]] and are part of the source.",
        ),
    ),
    Dataset(
        id="ar-al-tabari",
        db_file="ar-tafsir-al-tabari.db",
        json_file="ar-tafsir-al-tabari.json",
        name_ar="تفسير الطبري",
        name_en="Tafsir al-Tabari (Arabic)",
        work_ar="جامع البيان عن تأويل آي القرآن",
        work_en="Jami' al-Bayan 'an Ta'wil Ay al-Qur'an",
        author_ar="محمد بن جرير الطبري (ت 310هـ)",
        author_en="Muhammad ibn Jarir al-Tabari (d. 310 AH)",
        language="ar",
        language_name_ar="العربية",
        language_name_en="Arabic",
        direction="rtl",
        source="Quranic Universal Library (QUL)",
        source_url="https://qul.tarteel.ai/resources/tafsir",
        resource_page="https://qul.tarteel.ai/resources/tafsir/tafsir-al-tabari",
        qul_version="1750073873",
        qul_updated="2025-06-16",
        qul_json_md5="d47fb8e59541a361da8c533c494a2cd6",
        edition_verified=False,
        edition_note=(
            "The text carries manuscript sigla and editor notes in double "
            "brackets. The exact printed edition and its editor were not stated "
            "in the files and were not verified."
        ),
        notes=(
            "Isnad chains and footnotes are part of the source text and are kept.",
            "Quranic quotations are wrapped in the source's qpc-hafs spans.",
        ),
    ),
    Dataset(
        id="en-ibn-kathir",
        db_file="en-tafisr-ibn-kathir.db",
        json_file="en-tafisr-ibn-kathir.json",
        name_ar="تفسير ابن كثير (بالإنجليزية)",
        name_en="Tafsir Ibn Kathir (English)",
        work_ar="مختصر تفسير ابن كثير",
        work_en="Tafsir Ibn Kathir, abridged (English)",
        author_ar="إسماعيل بن عمر بن كثير (ت 774هـ)",
        author_en="Isma'il ibn 'Umar ibn Kathir (d. 774 AH)",
        language="en",
        language_name_ar="الإنجليزية",
        language_name_en="English",
        direction="ltr",
        source="Quranic Universal Library (QUL)",
        source_url="https://qul.tarteel.ai/resources/tafsir",
        resource_page=(
            "https://qul.tarteel.ai/resources/tafsir/tafsir-ibn-kathir-english"
        ),
        qul_version="1763643754",
        qul_updated="2025-11-20",
        qul_json_md5="c9ddeec1640a22ab8ce59df341f73b29",
        edition_verified=False,
        edition_note=(
            "This is an abridged English rendering, not a translation of the "
            "Arabic file: it is shorter and each entry usually opens with the "
            "English translation of the verse, then the commentary. The "
            "publisher and named translators of the printed edition were not "
            "stated in the files and were not verified."
        ),
        translator_en="not stated in the source file",
        notes=(
            "Each entry normally opens with the verse's English translation "
            "(class=\"en translation\") followed by the abridged commentary.",
            "Some nodes carry a lang attribute that does not match their English "
            "content (for example lang=\"jv\" or lang=\"su\"); the attributes are "
            "kept as-is and the reader uses the dataset language for direction.",
            "The source file name is spelled 'en-tafisr-...' as distributed; the "
            "published dataset id is 'en-ibn-kathir'.",
        ),
    ),
)

DATASETS_BY_ID = {dataset.id: dataset for dataset in DATASETS}
