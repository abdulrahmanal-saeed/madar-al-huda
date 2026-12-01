"""Loads the match_book tool from its folder (used by tests that check an edition against its validator)."""
import importlib.util
from pathlib import Path

_path = Path(__file__).resolve().parent.parent / "collections" / "match_book.py"
_spec = importlib.util.spec_from_file_location("match_book_tool", _path)
_module = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_module)


def validate(edition):
    return _module.validate_edition(edition)


def assert_no_wording(text, edition):
    return _module.assert_no_wording(text, edition)
