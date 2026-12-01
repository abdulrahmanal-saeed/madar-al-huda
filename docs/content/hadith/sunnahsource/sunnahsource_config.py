"""Configuration, key hygiene and the list of books for the SunnahSource import adapter.

A key is a credential, not a licence. This module makes sure keys
  * come only from the environment or from a private env file OUTSIDE the repository,
  * are never printed, logged, stored in a checkpoint or put in a file name,
  * are sent only to an allowed host over HTTPS.
"""
import os
import re
import subprocess
import sys
from pathlib import Path

# Book key -> what the vendor's control panel is reported to show (to be VERIFIED against the real data) and the
# public sample file's figure where it differs. Counts are never trusted: `verify` compares them with what arrives.
BOOKS = {
    "bukhari": {"name": "Sahih al-Bukhari", "ar": "صحيح البخاري", "reported": 7278},
    "muslim": {"name": "Sahih Muslim", "ar": "صحيح مسلم", "reported": 7459},
    "abudawud": {"name": "Sunan Abi Dawud", "ar": "سنن أبي داود", "reported": 5276},
    "tirmidhi": {"name": "Jami` at-Tirmidhi", "ar": "جامع الترمذي", "reported": 4053},
    "nasai": {"name": "Sunan an-Nasa'i", "ar": "سنن النسائي", "reported": 5768},
    "ibnmajah": {"name": "Sunan Ibn Majah", "ar": "سنن ابن ماجه", "reported": 4345},
    "malik": {"name": "Muwatta Malik", "ar": "موطأ مالك", "reported": 1985},
    "ahmad": {"name": "Musnad Ahmad", "ar": "مسند أحمد", "reported": 1374, "publicSampleFigure": 28000},
    "riyadussalihin": {"name": "Riyad as-Salihin", "ar": "رياض الصالحين", "reported": 1896},
    "adab": {"name": "Al-Adab Al-Mufrad", "ar": "الأدب المفرد", "reported": 1326},
    "bulugh": {"name": "Bulugh al-Maram", "ar": "بلوغ المرام", "reported": 1767},
    "mishkat": {"name": "Mishkat al-Masabih", "ar": "مشكاة المصابيح", "reported": 5319},
    "shamail": {"name": "Ash-Shama'il Al-Muhammadiyah", "ar": "الشمائل المحمدية", "reported": 402},
    "hisn": {"name": "Hisn al-Muslim", "ar": "حصن المسلم", "reported": 268},
    "nawawi40": {"name": "An-Nawawi's 40 Hadith", "ar": "الأربعون النووية", "reported": 42},
    "qudsi40": {"name": "Forty Hadith Qudsi", "ar": "الأربعون القدسية", "reported": 40},
    "shahwaliullah40": {"name": "Forty Hadith of Shah Waliullah Dehlawi", "ar": "أربعون الشاه ولي الله", "reported": 40},
    "virtues": {"name": "Special Virtues of the Qur'an's Chapters and Verses", "ar": "فضائل سور القرآن وآياته", "reported": 93},
}
# The order the owner asked for.
PRIORITY = ["nawawi40", "bulugh", "qudsi40", "bukhari", "muslim", "riyadussalihin", "abudawud", "tirmidhi", "nasai", "ibnmajah",
            "shamail", "adab", "malik", "mishkat", "ahmad", "shahwaliullah40", "virtues", "hisn"]
# Hisn al-Muslim is already in the app (the adhkar section): the source is for comparison only, never a replacement.
COMPARE_ONLY = {"hisn"}
DEFAULT_BASE_URL = "https://sunnahsource.org/hadithapis/api/"
MAX_PER_PAGE = 50
# Book ids in the app. Nawawi's Forty and Riyad as-Salihin ALREADY exist (with drafts): SunnahSource is compared with them
# and never creates a second copy under another id. Hisn al-Muslim is in the adhkar section: comparison only.
EXISTING_BOOK_IDS = {"nawawi40": "nawawi-40", "riyadussalihin": "riyad-as-salihin"}
NEW_BOOK_IDS = {"bukhari": "sahih-al-bukhari", "muslim": "sahih-muslim", "abudawud": "sunan-abi-dawud", "tirmidhi": "jami-at-tirmidhi",
                "nasai": "sunan-an-nasai", "ibnmajah": "sunan-ibn-majah", "malik": "muwatta-malik", "ahmad": "musnad-ahmad",
                "adab": "al-adab-al-mufrad", "bulugh": "bulugh-al-maram", "mishkat": "mishkat-al-masabih", "shamail": "ash-shamail-al-muhammadiyah",
                "qudsi40": "forty-hadith-qudsi", "shahwaliullah40": "forty-hadith-shah-waliullah", "virtues": "virtues-of-quran-chapters"}
# Editorial bibliographic metadata, NOT taken from the API (which does not state authors): only where the author of the work is
# beyond doubt; a collection or compilation title is never used as an author's name. A reviewer confirms these.
AUTHORS = {"bukhari": ("الإمام البخاري", "Imam al-Bukhari"), "muslim": ("الإمام مسلم", "Imam Muslim"),
           "abudawud": ("الإمام أبو داود", "Imam Abu Dawud"), "tirmidhi": ("الإمام الترمذي", "Imam al-Tirmidhi"),
           "nasai": ("الإمام النسائي", "Imam an-Nasa'i"), "ibnmajah": ("الإمام ابن ماجه", "Imam Ibn Majah"),
           "malik": ("الإمام مالك", "Imam Malik"), "ahmad": ("الإمام أحمد", "Imam Ahmad"),
           "adab": ("الإمام البخاري", "Imam al-Bukhari"), "bulugh": ("الحافظ ابن حجر العسقلاني", "Ibn Hajar al-Asqalani"),
           "shamail": ("الإمام الترمذي", "Imam al-Tirmidhi"), "mishkat": ("الخطيب التبريزي", "al-Khatib at-Tibrizi")}
KEY_SHAPE = re.compile(r"hapi_[0-9a-fA-F]{16,}")
ENV_PREFIX = "SUNNAHSOURCE_"


class ConfigError(Exception):
    pass


def key_name(book: str) -> str:
    return f"{ENV_PREFIX}KEY_{book.upper()}"


def redact(text: str, secrets=()) -> str:
    """Removes every key (known or key-shaped) from a text before it is shown or stored."""
    text = KEY_SHAPE.sub("***", text)
    for secret in secrets:
        if secret:
            text = text.replace(secret, "***")
    return text


def _inside_tracked_repo(path: Path) -> bool:
    probe = path if path.is_dir() else path.parent
    while not probe.exists():
        probe = probe.parent
    top = subprocess.run(["git", "-C", str(probe), "rev-parse", "--show-toplevel"], capture_output=True, text=True)
    if top.returncode != 0:
        return False
    ignored = subprocess.run(["git", "-C", top.stdout.strip(), "check-ignore", "-q", "--no-index", str(path)], capture_output=True)
    return ignored.returncode != 0


def read_env_file(path: Path) -> dict:
    """KEY=VALUE lines; `#` starts a comment after whitespace; surrounding quotes are removed."""
    values = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        name, _, value = line.partition("=")
        value = re.split(r"\s+#", value, maxsplit=1)[0].strip().strip("'\"")
        values[name.strip()] = value
    return values


class Settings:
    """What the tools need, read from the environment (and optionally a private env file)."""

    def __init__(self, environ=None):
        env = dict(os.environ if environ is None else environ)
        file = env.get(ENV_PREFIX + "ENV_FILE")
        if file:
            path = Path(file).expanduser()
            if _inside_tracked_repo(path):
                raise ConfigError("the env file is inside the repository and not git-ignored; keep it outside")
            if path.exists():
                if os.name == "posix" and path.stat().st_mode & 0o077:
                    raise ConfigError("the env file is readable by other users; run: chmod 600 <file>")
                env = {**read_env_file(path), **{k: v for k, v in env.items() if k != ENV_PREFIX + "ENV_FILE"}}
        self.env = env

    def get(self, name: str, default: str = "") -> str:
        return self.env.get(ENV_PREFIX + name, default).strip()

    @property
    def base_url(self) -> str:
        url = self.get("BASE_URL", DEFAULT_BASE_URL)
        host = re.match(r"^https://([^/:?#]+)", url)
        if not host:
            raise ConfigError("SUNNAHSOURCE_BASE_URL must be an https URL")
        allowed = [h.strip().lower() for h in self.get("ALLOWED_HOSTS", "sunnahsource.org").split(",") if h.strip()]
        name = host.group(1).lower()
        if not any(name == a or name.endswith("." + a) for a in allowed):
            raise ConfigError(f"host {name} is not in SUNNAHSOURCE_ALLOWED_HOSTS: a key is only ever sent to an allowed host")
        return url if url.endswith("/") else url + "/"

    def key(self, book: str) -> str:
        if book not in BOOKS:
            raise ConfigError(f"unknown book {book!r}")
        value = self.env.get(key_name(book), "").strip()
        if not value:
            raise ConfigError(f"{key_name(book)} is empty")
        return value

    def keys_present(self) -> dict:
        return {book: bool(self.env.get(key_name(book), "").strip()) for book in BOOKS}

    @property
    def terms_ref(self) -> str:
        """The vendor's written confirmation of storage and redistribution (needed to import drafts)."""
        return self.get("TERMS_REF")

    @property
    def private_use(self) -> str:
        """The owner's instruction to download into PRIVATE storage for comparison and draft preparation."""
        return self.get("PRIVATE_USE")

    @property
    def delay(self) -> float:
        try:
            return max(1.0, float(self.get("DELAY_SECONDS", "1.5")))
        except ValueError:
            return 1.5

    def secrets(self) -> list:
        return [v for k, v in self.env.items() if k.startswith(ENV_PREFIX + "KEY_") and v]


def ensure_private_output(path: Path, create: bool = False) -> Path:
    """Raw API data is the vendor's content: never inside a tracked path, and owner-only on disk (folders 700, files 600)."""
    path = path.expanduser().resolve()
    if _inside_tracked_repo(path / "x"):
        raise ConfigError(f"{path} is inside the repository and not git-ignored; use a private folder outside it")
    if create:
        path.mkdir(parents=True, exist_ok=True, mode=0o700)
    if os.name == "posix" and path.exists():
        if path.stat().st_mode & 0o077:
            os.chmod(path, 0o700)       # tighten: other users must not read the vendor's data
    return path


if __name__ == "__main__":
    s = Settings()
    print({book: ("key set" if ok else "no key") for book, ok in s.keys_present().items()}, file=sys.stdout)
