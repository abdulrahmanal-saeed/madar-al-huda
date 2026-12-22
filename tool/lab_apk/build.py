"""Builds the F2 candidate for a phone test against a local server only (M4-13).

    python tool/lab_apk/build.py OUT --flutter flutter.bat --keys lab-public-keys.json

It is the app of lib/main_lab.dart: every request goes to http://127.0.0.1:58941 on the phone itself (adb reverse), any other site is
refused. The package id ends in ".preview", so it installs beside the copy from Play and never over it, and it is signed with the local
debug key. The keys file holds PUBLIC keys only (tool/write_m3_config.py refuses anything else). OUT gets the APK and record.json: the
command, the defines, the tool versions, the source fingerprint and the SHA-256. Nothing is uploaded and no release number is taken.
"""

from argparse import ArgumentParser
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
APP = ROOT / "apps/mobile"
PACKAGE = "com.abdulrahmanalsaeed.madaralhuda.preview"
CHANNEL = "preview"
PORT = 58941
# Production signing, services and release numbers have no place in a lab build.
FORBIDDEN = re.compile(r"^(MADAR_SIGNING_|MADAR_FIREBASE_|MADAR_QURAN_API_URL$|MADAR_SUPABASE_|MADAR_BUILD$)")

# The project's own Gradle settings ask for more memory than a desktop has to spare, and the Kotlin caches cannot be kept when the
# packages are on another drive. Neither changes what is built.
GRADLE = {"GRADLE_OPTS": '"-Dorg.gradle.jvmargs=-Xmx3G -XX:MaxMetaspaceSize=1G" -Dorg.gradle.workers.max=2 '
          "-Dorg.gradle.project.kotlin.incremental=false -Dorg.gradle.project.kotlin.compiler.execution.strategy=in-process"}

sys.path.insert(0, str(ROOT / "tool/screen_app"))
from build import sha, source_fingerprint  # noqa: E402


def refuse_production(environment) -> None:
    found = sorted(name for name, value in environment.items() if value and FORBIDDEN.match(name))
    if found:
        raise SystemExit(f"Not a lab environment, unset first: {', '.join(found)}")


def android_fingerprint() -> str:
    """The Android project, without what a build writes into it."""
    whole = hashlib.sha256()
    listed = subprocess.run(["git", "ls-files", "-co", "--exclude-standard", "--", "android"], cwd=APP, capture_output=True, text=True, check=True)
    for name in sorted(listed.stdout.split("\n")):
        if name and (APP / name).is_file():
            whole.update(f"{name}\0{sha(APP / name)}\n".encode())
    return whole.hexdigest()


def defines(keys: str, work: Path) -> dict:
    config = work / "defines.json"
    environment = {**os.environ, "MADAR_CHANNEL": CHANNEL, "MADAR_F1_ENABLED": "true", "MADAR_CONFIG_KEYS": keys}
    subprocess.run([sys.executable, "tool/write_m3_config.py", str(config)], cwd=APP, env=environment, check=True)
    return {**json.loads(config.read_text(encoding="utf-8")), "MADAR_CHANNEL": CHANNEL, "MADAR_MANAGED_RELEASE": "true", "MADAR_JOURNEYS_HOME": "true",
            "MADAR_TAFSIR_JOURNEY_RELEASE": "true", "MADAR_LAB_PORT": str(PORT), "MADAR_CONFIG_URL": f"http://127.0.0.1:{PORT}/admin/?feed=m3-config"}


def tool(name: str) -> str:
    home = os.environ.get("ANDROID_HOME") or os.path.join(os.environ.get("LOCALAPPDATA", ""), "Android", "Sdk")
    places = sorted(Path(home, "build-tools").glob("*/"), key=lambda p: [int(n) for n in re.findall(r"\d+", p.name)])
    for place in reversed(places):
        for file in (place / f"{name}.exe", place / f"{name}.bat", place / name):
            if file.is_file():
                return str(file)
    raise SystemExit(f"{name} was not found in the Android SDK")


def main() -> None:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("out", type=Path)
    parser.add_argument("--flutter", default="flutter")
    parser.add_argument("--keys", type=Path, required=True)
    args = parser.parse_args()
    refuse_production(os.environ)
    before = (source_fingerprint(APP), android_fingerprint())
    with tempfile.TemporaryDirectory(prefix="madar-lab-apk-") as work:
        values = defines(args.keys.read_text(encoding="utf-8"), Path(work))
        file = Path(work) / "all.json"
        file.write_text(json.dumps(values), encoding="utf-8")
        command = [args.flutter, "build", "apk", "--release", "--no-pub", "-t", "lib/main_lab.dart", "--target-platform", "android-arm64", f"--dart-define-from-file={file}"]
        subprocess.run(command, cwd=APP, env={**os.environ, **GRADLE, "MADAR_CHANNEL": CHANNEL}, check=True)
    if (source_fingerprint(APP), android_fingerprint()) != before:
        raise SystemExit("The app changed while it was being built; build it again")
    built = APP / "build/app/outputs/flutter-apk/app-release.apk"
    badging = subprocess.run([tool("aapt2"), "dump", "badging", str(built)], capture_output=True, text=True, encoding="utf-8", check=True).stdout
    package = re.search(r"^package: name='([^']+)' versionCode='(\d+)' versionName='([^']+)'", badging, re.M)
    if not package or package[1] != PACKAGE:
        raise SystemExit(f"Wrong package id: {package and package[1]}")
    if "application-debuggable" in badging:
        raise SystemExit("The build is debuggable")
    signer = subprocess.run([tool("apksigner"), "verify", "--print-certs", str(built)], capture_output=True, text=True, check=True, shell=os.name == "nt").stdout
    if "CN=Android Debug" not in signer:
        raise SystemExit("The build is not signed with the local debug key")
    version = json.loads(subprocess.run([args.flutter, "--version", "--machine"], capture_output=True, text=True, check=True).stdout)
    digest = sha(built)
    args.out.mkdir(parents=True, exist_ok=True)
    target = args.out / f"madar-f2-lab-{digest[:12]}.apk"
    shutil.copyfile(built, target)
    record = {"file": target.name, "sha256": digest, "bytes": target.stat().st_size, "package": package[1], "versionCode": int(package[2]), "versionName": package[3],
              "sdk": re.findall(r"^(?:minSdkVersion|sdkVersion|targetSdkVersion):'(\d+)'", badging, re.M), "permissions": sorted(set(re.findall(r"uses-permission: name='([^']+)'", badging))),
              "signer": re.findall(r"certificate SHA-256 digest: ([0-9a-f]+)", signer), "source": before[0], "android": before[1],
              "environment": {"MADAR_CHANNEL": CHANNEL, **GRADLE}, "defines": values, "command": " ".join(["flutter", *command[1:-1], "--dart-define-from-file=DEFINES"]),
              "tools": {"flutter": version["frameworkVersion"], "dart": version["dartSdkVersion"], "engine": version["engineRevision"]}}
    (args.out / "record.json").write_text(json.dumps(record, ensure_ascii=False, indent=1), encoding="utf-8")
    print(target)
    print(digest)


if __name__ == "__main__":
    main()
