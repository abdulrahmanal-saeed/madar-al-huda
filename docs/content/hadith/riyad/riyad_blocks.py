"""Turns a downloaded page of the Riyad encyclopedia into its content blocks.

Only the standard library is used. A block is one `<div class="row page">`: its
tag (h1, h2, p …), its classes, its text, and its inline spans (the site marks
Quran verses, references and hadith wording with classes c2–c6).
"""
import html
import re
from html.parser import HTMLParser

CONTENT_TAGS = {"h1", "h2", "h3", "h4", "p", "ul", "ol", "table", "blockquote", "img"}
INLINE_BREAK = {"br"}


class _Blocks(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.blocks = []
        self.current = None
        self.row_depth = 0
        self.depth = 0
        self.in_container = False
        self.span_stack = []
        self.skip = 0
        self.unknown_tags = set()
        self.seen_content = False
        self.page_end = False

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        classes = set((attrs.get("class") or "").split())
        if tag in ("script", "style"):
            self.skip += 1
            return
        if self.page_end:
            return
        if "single-page-inner" in classes:
            self.in_container = True
            self.depth = 0
        if not self.in_container:
            return
        if tag == "div":
            self.depth += 1
            if "page" in classes and "row" in classes and self.current is None:
                self.current = {"tag": None, "classes": [], "segments": [], "attrs": {}}
                self.row_depth = self.depth
            return
        if "container-paginate" in classes:
            self.page_end = True
            return
        if self.current is None:
            return
        if tag in CONTENT_TAGS and self.current["tag"] is None:
            self.current["tag"] = tag
            self.current["classes"] = sorted(classes)
            if tag == "img":
                self.current["attrs"] = {"src": attrs.get("src", ""), "alt": attrs.get("alt", "")}
        elif tag == "span":
            self.span_stack.append(sorted(classes))
        elif tag in INLINE_BREAK:
            self.current["segments"].append(("\n", []))
        elif tag in ("i", "b", "strong", "em", "a", "li", "ul", "ol", "tr", "td", "th", "tbody", "thead", "sup", "sub", "u", "font", "col", "colgroup"):
            if tag in ("li", "tr"):
                self.current["segments"].append(("\n", []))
        elif tag in CONTENT_TAGS:
            pass
        else:
            self.unknown_tags.add(tag)

    def handle_endtag(self, tag):
        if tag in ("script", "style") and self.skip:
            self.skip -= 1
            return
        if not self.in_container or self.page_end:
            return
        if tag == "div":
            if self.current is not None and self.depth == self.row_depth:
                self._finish()
            self.depth -= 1
        elif tag == "span" and self.span_stack:
            self.span_stack.pop()

    def _finish(self):
        block = self.current
        self.current = None
        if block["tag"] is None and not any(t.strip() for t, _ in block["segments"]):
            return  # an empty spacer row
        self.blocks.append(block)

    def handle_data(self, data):
        if self.skip or self.current is None or self.page_end:
            return
        if data.strip() or data.isspace():
            cls = self.span_stack[-1] if self.span_stack else []
            self.current["segments"].append((data, cls))


def normalize(text: str) -> str:
    return re.sub(r"[ \t\r\f\v ]+", " ", re.sub(r"\s*\n\s*", "\n", text)).strip()


def parse_blocks(page_html: str) -> dict:
    parser = _Blocks()
    parser.feed(page_html)
    parser.close()
    blocks = []
    for raw in parser.blocks:
        text = normalize("".join(t for t, _ in raw["segments"]))
        spans = []
        for t, cls in raw["segments"]:
            t = t.strip()
            if t and cls:
                spans.append({"classes": cls, "text": normalize(t)})
        blocks.append({"tag": raw["tag"] or "div", "classes": raw["classes"], "text": text, "spans": spans, "attrs": raw["attrs"]})
    return {"blocks": blocks, "unknownTags": sorted(parser.unknown_tags)}
