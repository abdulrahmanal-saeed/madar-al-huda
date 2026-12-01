#!/usr/bin/env python3
"""A permanent PRIVATE copy of the working data of the hadith encyclopedia (raw downloads, checkpoints, parsed pages, import files, id
registries, reports, worksheets). Never the keys: it refuses env files and any file that holds key-shaped text. It refuses to write inside a
git checkout. Every file is listed with its SHA-256 in a manifest; `verify` re-reads everything.

  python3 tool/private_archive.py create --dest <private folder outside the repo> --group label=path [--group label=path ...]
  python3 tool/private_archive.py verify --dest <that folder>
"""
import argparse
import hashlib
import json
import re
import sys
import zipfile
from datetime import datetime, timezone
from pathlib import Path

KEY_SHAPE = re.compile(rb"hapi_[0-9a-fA-F]{16,}")
REFUSED_NAMES = re.compile(r"(^\.env|\.env$|\.env\.|secret|credential|id_rsa|\.pem$|\.key$)", re.I)
MAX_SCAN = 64 * 1024 * 1024


class ArchiveError(Exception):
    pass


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def inside_git(path: Path) -> bool:
    return any((p / ".git").exists() for p in [path.resolve(), *path.resolve().parents])


def collect(label: str, root: Path) -> list:
    root = root.resolve()
    if not root.is_dir():
        raise ArchiveError(f"{label}: {root} is not a folder")
    files = []
    for path in sorted(root.rglob("*")):
        if path.is_symlink():
            raise ArchiveError(f"{label}: {path} is a symbolic link")
        if not path.is_file():
            continue
        rel = path.relative_to(root).as_posix()
        if REFUSED_NAMES.search(path.name) or any(REFUSED_NAMES.search(part) for part in rel.split("/")[:-1]):
            raise ArchiveError(f"{label}: {rel} looks like a secret file and is never archived")
        if path.stat().st_size <= MAX_SCAN and KEY_SHAPE.search(path.read_bytes()):
            raise ArchiveError(f"{label}: {rel} contains key-shaped text; it is not archived (the text is not printed)")
        files.append((rel, path))
    if not files:
        raise ArchiveError(f"{label}: nothing to archive")
    return files


def create(dest: Path, groups: dict) -> dict:
    dest = dest.resolve()
    if inside_git(dest):
        raise ArchiveError(f"{dest} is inside a git checkout; the archive must be outside the repository")
    dest.mkdir(parents=True, exist_ok=True)
    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    manifest = {"createdAt": stamp, "tool": "private_archive.py 1", "groups": {}}
    for label, root in groups.items():
        if not re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,40}", label):
            raise ArchiveError(f"label '{label}': lowercase letters, digits, - and _")
        files = collect(label, Path(root))
        archive = dest / f"{label}-{stamp}.zip"
        entries = []
        with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as bundle:
            for rel, path in files:
                bundle.write(path, rel)
                entries.append({"path": rel, "bytes": path.stat().st_size, "sha256": sha256_file(path)})
        archive.chmod(0o600)
        manifest["groups"][label] = {"archive": archive.name, "archiveSha256": sha256_file(archive), "archiveBytes": archive.stat().st_size,
                                     "files": len(entries), "entries": entries}
    out = dest / f"MANIFEST-{stamp}.sha256.json"
    out.write_text(json.dumps(manifest, indent=1) + "\n", encoding="utf-8")
    out.chmod(0o600)
    return manifest


def verify(dest: Path) -> dict:
    dest = Path(dest)
    manifests = sorted(dest.glob("MANIFEST-*.sha256.json"))
    if not manifests:
        raise ArchiveError("no manifest found")
    manifest = json.loads(manifests[-1].read_text(encoding="utf-8"))
    checked = 0
    for label, group in manifest["groups"].items():
        archive = dest / group["archive"]
        if not archive.exists() or sha256_file(archive) != group["archiveSha256"]:
            raise ArchiveError(f"{label}: the archive is missing or changed")
        with zipfile.ZipFile(archive) as bundle:
            if bundle.testzip() is not None:
                raise ArchiveError(f"{label}: the archive is damaged")
            names = set(bundle.namelist())
            for entry in group["entries"]:
                if entry["path"] not in names:
                    raise ArchiveError(f"{label}: {entry['path']} is missing from the archive")
                if hashlib.sha256(bundle.read(entry["path"])).hexdigest() != entry["sha256"]:
                    raise ArchiveError(f"{label}: {entry['path']} does not match its SHA-256")
                checked += 1
            if names != {e["path"] for e in group["entries"]}:
                raise ArchiveError(f"{label}: the archive holds files the manifest does not list")
    return {"manifest": manifests[-1].name, "groups": len(manifest["groups"]), "filesChecked": checked}


def main(argv) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="cmd", required=True)
    c = sub.add_parser("create")
    c.add_argument("--dest", required=True, type=Path)
    c.add_argument("--group", action="append", required=True, help="label=path")
    v = sub.add_parser("verify")
    v.add_argument("--dest", required=True, type=Path)
    a = p.parse_args(argv)
    try:
        if a.cmd == "create":
            groups = {}
            for item in a.group:
                label, _, path = item.partition("=")
                groups[label] = Path(path)
            m = create(a.dest, groups)
            print(json.dumps({k: {"archive": g["archive"], "files": g["files"], "bytes": g["archiveBytes"], "sha256": g["archiveSha256"]} for k, g in m["groups"].items()}, indent=1))
        else:
            print(json.dumps(verify(a.dest)))
        return 0
    except ArchiveError as error:
        print("error: " + str(error), file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
