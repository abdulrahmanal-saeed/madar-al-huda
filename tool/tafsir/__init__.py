"""Madar Al-Huda local tafsir data pipeline.

Inspect, validate, package and verify the Quranic Universal Library (QUL)
tafsir datasets that the app and the website read. Nothing here writes or
rewords tafsir text: the source is carried as-is, and problems are reported.

Typical use, from the repository root::

    python -m tool.tafsir inspect  --source-dir "D:/Madar Alhuda/تفسير"
    python -m tool.tafsir validate --source-dir "D:/Madar Alhuda/تفسير"
    python -m tool.tafsir build    --source-dir "D:/Madar Alhuda/تفسير"
    python -m tool.tafsir verify   --release build/tafsir-release
"""

from .datasets import DATASETS, SCHEMA_VERSION, DATASET_VERSION
from .sources import TafsirSource, load_sources
from .validate import ValidationResult, validate_dataset
from .release import build_release, verify_release

__all__ = [
    "DATASETS",
    "SCHEMA_VERSION",
    "DATASET_VERSION",
    "TafsirSource",
    "load_sources",
    "ValidationResult",
    "validate_dataset",
    "build_release",
    "verify_release",
]
