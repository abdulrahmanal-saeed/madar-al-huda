"""Stage an already approved Journey release for an operator review. No network writes."""

import argparse
from hashlib import file_digest, sha256
import json
from pathlib import Path
import re
from shutil import copyfile
from urllib.parse import urlsplit
from xml.etree import ElementTree

from tool.tafsir_journey.preview import UNIT

HASH = re.compile(r"[0-9a-f]{64}")
HOST = "quran.abdulrahmanalsaeed.com"
ROOT = Path(__file__).resolve().parents[2]


def mushaf_index(metadata):
    root = ElementTree.parse(metadata)
    verses = [
        f"{row.attrib['index']}:{verse}"
        for row in root.findall("suras/sura")
        for verse in range(1, int(row.attrib["ayas"]) + 1)
    ]
    positions = {verse: i for i, verse in enumerate(verses)}
    boundaries = [positions[f"{node.attrib['sura']}:{node.attrib['aya']}"]
                  for node in root.findall("hizbs/quarter")] + [len(verses)]
    if len(verses) != 6236 or len(boundaries) != 241:
        raise ValueError("Invalid Mushaf edition")
    return {f"QTJ-{i+1:03}": verses[boundaries[2*i]:boundaries[2*i+2]] for i in range(120)}


def check_media(item, source):
    uri = urlsplit(item["url"])
    path = re.fullmatch(r"/tafsir-journey-media/([a-zA-Z0-9_-]+\.(?:mp3|mp4))", uri.path)
    digest = item.get("sha256")
    size = item.get("bytes")
    if (uri.scheme != "https" or uri.netloc != HOST or uri.query or uri.fragment or path is None
            or item.get("editorial") != "approved" or item.get("rights") != "cleared"
            or item.get("publicationStatus") != "published" or item.get("language") not in ("ar", "en")
            or not isinstance(digest, str) or not HASH.fullmatch(digest)
            or type(size) is not int or not 1 <= size <= 100 * 1024 * 1024):
        raise ValueError("Media is missing a trusted release declaration")
    file = source / "media" / path[1]
    if file.resolve().parent != (source / "media").resolve() or file.stat().st_size != size:
        raise ValueError(f"Media size or path disagrees: {path[1]}")
    with file.open("rb") as stream:
        if file_digest(stream, "sha256").hexdigest() != digest:
            raise ValueError(f"Media digest disagrees: {path[1]}")
    return file


def stage(source, output, metadata):
    root = json.loads((source / "release.json").read_bytes())
    if (root.get("version") != 1 or root.get("visibility") != "published"
            or root.get("importAllowed") is not True or root.get("publishAllowed") is not True
            or root.get("editorial") != "approved" or root.get("rights") != "cleared"):
        raise ValueError("Only a separately approved release can be staged")
    canonical = mushaf_index(metadata)
    units = root.get("units")
    if not isinstance(units, dict) or not units or any(not UNIT.fullmatch(id) for id in units):
        raise ValueError("Invalid release unit list")
    prepared, media = {}, set()
    for id, digest in units.items():
        data = (source / "units" / f"{id}.json").read_bytes()
        if len(data) > 512 * 1024 or sha256(data).hexdigest() != digest:
            raise ValueError(f"Unit digest disagrees: {id}")
        unit = json.loads(data)
        if (unit.get("version") != 1 or unit.get("id") != id or unit.get("visibility") != "published"
                or unit.get("editorial") != "approved" or unit.get("rights") != "cleared"
                or not HASH.fullmatch(str(unit.get("revision", ""))) or unit.get("verses") != canonical[id]):
            raise ValueError(f"Unit is ineligible: {id}")
        for locale in ("ar", "en"):
            lesson = unit["lessons"][locale]
            if not lesson["text"].strip() or list(lesson["verses"]) != canonical[id]:
                raise ValueError(f"Unit is missing original lesson text: {id}")
        for asset in unit.get("media", []):
            media.add(check_media(asset, source))
        prepared[id] = data
    output.mkdir()
    unit_folder = output / "tafsir-journey-data" / "units"
    unit_folder.mkdir(parents=True)
    for id, data in prepared.items():
        (unit_folder / f"{id}.json").write_bytes(data)
    if media:
        media_folder = output / "tafsir-journey-media"
        media_folder.mkdir()
        for file in media:
            copyfile(file, media_folder / file.name)
    return len(prepared), len(media)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("approved_release", type=Path)
    parser.add_argument("new_output", type=Path)
    args = parser.parse_args()
    print(stage(args.approved_release, args.new_output, ROOT / "apps/mobile/assets/quran/metadata.xml"))
