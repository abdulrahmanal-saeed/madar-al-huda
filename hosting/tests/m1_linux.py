"""Run M1 checks offline using a prepared Linux image. No host mounts or credentials."""
import hashlib
import io
from pathlib import Path
import subprocess
import sys
import tarfile

ROOT = Path(__file__).resolve().parents[2]
TESTS = """academy_backup academy_media m1 m1_recovery m1_r03 m1_r03_benchmark m1_r04 m1_cli admin_boot agent_limits
academy_media_gc academy_media_variants academy_exams academy_exam_runtime
academy_review academy_concurrency academy_lesson_editor academy_package_completion
academy_feed_v3 academy_editor apk_signature release_required library_media
library_sync episode_texts cloud_oauth cloud_vault cloud_migration academy_admin review_selection fiqh_production
admin_mobile admin_status admin_nav admin_structured fiqh_bulk_publish hadith_direct_publication tafsir
m2_core m2_design m2_shell m2_r02 m2_r03 m2_r04 m2_r05 m2_package m3_core m3_view m3_r02 m3_r04 m3_route_parity m3_text_integrity m3_package""".split()


def main():
    files = subprocess.check_output([
        "git", "ls-files", "-z", "--", "hosting/admin", "hosting/tests", "hosting/prepare_admin.py",
        "docs/content/fiqh/seed.json", "hosting/tools/*.php", "hosting/academy-migrate.php",
        "hosting/fiqh-production.php", "hosting/fiqh-stage.php", "hosting/hadith-review-migration.php",
        "apps/mobile/assets/quran/metadata.xml", "apps/mobile/assets/quran/uthmani.txt",
        "apps/mobile/assets/adhkar/catalog.json", "apps/mobile/lib/features/adhkar/data/quran_dua_index.dart",
        "apps/mobile/lib/features/quran/data/mushaf_edition.dart",
        "apps/mobile/lib/core/content/managed_library.dart", "apps/mobile/lib/core/content/academy_v3.dart",
        "design/brand/tokens.json", "design/brand/icon-master.svg", "design/brand/icon-monochrome.svg",
        "design/brand/wordmark-ar.svg", "design/brand/wordmark-en.svg",
    ], cwd=ROOT).decode().strip("\0").split("\0")
    archive = io.BytesIO()
    digests = {}
    with tarfile.open(fileobj=archive, mode="w") as tar:
        for name in sorted(set(files + ["hosting/admin/m1.php", "hosting/admin/m2.php",
                                         "hosting/admin/m2-view.php", "hosting/admin/m2-design-defaults.php",
                                         "hosting/admin/m2-recovery.php", "hosting/admin/m2-exchange.php",
                                         "hosting/admin/m2-design-assets.php", "hosting/admin/m2-design.php",
                                         "hosting/admin/m2-design-view.php", "hosting/admin/m2-workspace-view.php",
                                         "hosting/admin/m2-brand-assets.php", "hosting/admin/m2-design.css",
                                         "hosting/admin/m2-r03.css", "hosting/admin/m2.js", "hosting/admin/m2-design.js",
                                         "hosting/build_m2_assets.py",
                                         "hosting/tests/m2_core_test.php", "hosting/tests/m2_design_test.php",
                                         "hosting/tests/m2_shell_test.php", "hosting/tests/m2_r02_test.php",
                                         "hosting/tests/m2_r03_test.php", "hosting/tests/m2_r04_test.php",
                                         "hosting/tests/m2_r05_test.php", "hosting/tests/m2_package_test.py",
                                         "design/brand/icon-master.svg", "design/brand/icon-monochrome.svg",
                                         "design/brand/wordmark-ar.svg", "design/brand/wordmark-en.svg",
                                         "hosting/tests/m1_test.php",
                                         "hosting/tests/m1_recovery_test.py", "hosting/tests/m1_r03_test.py",
                                         "hosting/tests/m1_r03_benchmark.py", "hosting/tests/m1_r04_test.py",
                                         "hosting/tests/m1_cli_test.py",
                                         "hosting/admin/m3.php", "hosting/admin/m3-view.php", "hosting/admin/m3.css",
                                         "hosting/tests/m3_core_test.php", "hosting/tests/m3_view_test.php",
                                         "hosting/tests/m3_r02_test.php", "hosting/tests/m3_r04_test.php",
                                         "hosting/tests/m3_route_parity_test.php",
                                         "hosting/tests/m3_text_integrity_test.php",
                                         "hosting/tests/m3_package_test.py",
                                         "apps/mobile/lib/core/config/m3_config.dart",
                                         "apps/mobile/web/index.html",
                                         "docs/ADMIN_M3_VALIDATION.md",
                                         "AI_BRIDGE/ADMIN_UPGRADE_OPENCODE.md",
                                         "AI_BRIDGE/IMPLEMENTATION.md",
                                         "AI_BRIDGE/TASKS.md"])):
            p = ROOT / name
            if p.is_symlink() or p.name in {"setup-config.php", "seed.php"}:
                raise ValueError(name)
            if p.suffix in {".php", ".py", ".js", ".css", ".dart", ".xml", ".txt", ".json", ".svg", ".md", ".html"} or p.name == ".htaccess":
                payload = p.read_bytes()
                digests[name] = hashlib.sha256(payload).hexdigest()
                member = tarfile.TarInfo(name)
                member.size = len(payload)
                tar.addfile(member, io.BytesIO(payload))
    for name, digest in digests.items():
        if hashlib.sha256((ROOT / name).read_bytes()).hexdigest() != digest:
            raise RuntimeError(f"Source changed during snapshot: {name}")
    print("Test input SHA-256", hashlib.sha256(archive.getbuffer()).hexdigest(), flush=True)
    tests = sys.argv[2:] or TESTS
    if not all(t in TESTS for t in tests):
        raise ValueError("Unknown test")
    script = """
    set -eu
    cd /tmp
    tar --no-same-owner -xf -
    id -u
    php -v | head -1
    umask 0022
    failed=0
    for t in "$@"; do
        if [ "$t" = m1_recovery ]; then set -- python3 hosting/tests/m1_recovery_test.py
        elif [ "$t" = m1_r03 ]; then set -- python3 hosting/tests/m1_r03_test.py
        elif [ "$t" = m1_r03_benchmark ]; then set -- python3 hosting/tests/m1_r03_benchmark.py
        elif [ "$t" = m1_r04 ]; then set -- python3 hosting/tests/m1_r04_test.py
        elif [ "$t" = m1_cli ]; then set -- python3 hosting/tests/m1_cli_test.py
        elif [ "$t" = m2_package ]; then set -- python3 hosting/tests/m2_package_test.py
        elif [ "$t" = m3_package ]; then set -- python3 hosting/tests/m3_package_test.py
        elif [ "$t" = m3_r02 ]; then set -- php hosting/tests/m3_r02_test.php
        elif [ "$t" = m3_route_parity ]; then set -- php hosting/tests/m3_route_parity_test.php
        elif [ "$t" = m3_text_integrity ]; then set -- php hosting/tests/m3_text_integrity_test.php
        else set -- php "hosting/tests/${t}_test.php"; fi
        if "$@" >/tmp/result 2>&1; then echo "PASS $t"; else
            echo "FAIL $t"; tail -10 /tmp/result; failed=1
        fi
    done
    # Exercise the serving and editing helpers with the switches inherited by PHP.
    for t in academy_admin review_selection academy_editor academy_review academy_exam_runtime academy_feed_v3 library_sync episode_texts release_required cloud_migration fiqh_production; do
        if MADAR_M1=1 MADAR_M1_DUAL_REVIEW=0 php "hosting/tests/${t}_test.php" >/tmp/result 2>&1; then
            echo "PASS enabled/$t"
        else
            echo "FAIL enabled/$t"; tail -10 /tmp/result; failed=1
        fi
    done
    exit "$failed"
    """
    subprocess.run(["docker", "run", "--rm", "--pull=never", "--network=none", "--read-only",
                    "--user=65534:65534", "--cap-drop=ALL", "--security-opt=no-new-privileges",
                    "--tmpfs=/tmp:rw,nosuid,nodev,size=1536m,mode=1777", "--pids-limit=100",
                    "--memory=2g", "-i", sys.argv[1], "sh", "-c", script, "m1", *tests],
                   input=archive.getvalue(), check=True)


if __name__ == "__main__":
    main()
