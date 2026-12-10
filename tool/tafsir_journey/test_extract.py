import json
import unittest

from tool.tafsir_journey.extract import audit_unit, blocks_text, body_blocks


class ExtractionTests(unittest.TestCase):
    def test_lesson_markers_and_explicit_answer_formats(self):
        unit = {"id": "QTJ-001", "verseKeys": ["1:1", "1:2"]}
        docs = {
            2: {"plainText": "1:1 | سطر أ\n1:2 — سطر ب\n", "unsupported": []},
            3: {"plainText": "1:1 – First\n1:2 | Second\n", "unsupported": []},
            4: {"plainText": json.dumps({"sourceId": "QTJ-001", "verseKeys": ["1:1", "1:2"],
                                         "visibility": "private_staging", "publishAllowed": False}), "unsupported": []},
            5: {"plainText": (
                "Q1 | 1:1 | Synthetic test\nA. First\nB. Second\nAnswer B: Explicit\n"
                "2 (1:2) What is shown? A first; B second; C third. C: Explicit\n"
                "3. What is next?\nA first\nB second\nKey A; Evidence\n"
            ), "unsupported": []},
        }
        self.assertEqual(audit_unit(unit, docs), [])
        self.assertEqual([(q["id"], q["answerOption"]) for q in docs[5]["questions"]],
                         [("Q1", "B"), ("2", "C"), ("3", "A")])
        self.assertEqual(docs[5]["questions"][1]["answerSource"], ". C: Explicit")

    def test_missing_answer_and_verse_remain_open(self):
        unit = {"id": "QTJ-001", "verseKeys": ["1:1", "1:2"]}
        docs = {2: {"plainText": "1:1 — First", "unsupported": []},
                5: {"plainText": "Q1 | First\nA first\nQ2 | Second\nB second\nKey A", "unsupported": []}}
        codes = [item["code"] for item in audit_unit(unit, docs)]
        self.assertEqual(codes, ["VERSE_MARKERS_DIFFER", "ANSWER_KEY_REQUIRES_REVIEW", "ANSWER_KEY_REQUIRES_REVIEW"])
        self.assertEqual(docs[5]["questions"], [])

    def test_tables_links_and_diacritics_are_preserved(self):
        paragraph = {"paragraph": {"elements": [{"textRun": {"content": "عِلْمٌ", "textStyle": {
            "bold": True, "link": {"url": "https://example.invalid/source"}}}}]}}
        table = {"table": {"tableRows": [{"tableCells": [{"content": [paragraph],
                                                           "tableCellStyle": {"columnSpan": 2}}]}]}}
        blocks = body_blocks([table])
        self.assertEqual(blocks_text(blocks), "عِلْمٌ")
        cell = blocks[0]["rows"][0][0]
        self.assertEqual(cell["columnSpan"], 2)
        self.assertEqual(cell["blocks"][0]["runs"][0]["href"], "https://example.invalid/source")


if __name__ == "__main__":
    unittest.main()
