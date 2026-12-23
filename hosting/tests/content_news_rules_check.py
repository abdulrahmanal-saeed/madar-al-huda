"""Compiles and runs content_news_rules.kt against the app's own ContentNewsRules.kt. Uses the Kotlin compiler Gradle has already downloaded; reaches no network.
usage: content_news_rules_check.py [java]"""
import os, pathlib, subprocess, sys, tempfile
here = pathlib.Path(__file__).resolve().parent
rules = here.parents[1] / "apps/mobile/android/app/src/main/kotlin/com/abdulrahmanalsaeed/madaralhuda/ContentNewsRules.kt"
cache = pathlib.Path(os.environ.get("GRADLE_USER_HOME") or pathlib.Path.home() / ".gradle") / "caches/modules-2/files-2.1"
def jar(group, name):
    found = sorted((cache / group / name).glob("*/*/%s-*.jar" % name))
    found = [f for f in found if "sources" not in f.name]
    if not found: sys.exit("BLOCKED: %s:%s is not in Gradle's cache; build the Android app once first." % (group, name))
    return found[-1]
compiler = jar("org.jetbrains.kotlin", "kotlin-compiler-embeddable")
version = compiler.parents[1].name
def same(name): return next((f for f in (cache / "org.jetbrains.kotlin" / name / version).glob("*/*.jar") if "sources" not in f.name), None) or jar("org.jetbrains.kotlin", name)
std = same("kotlin-stdlib")
parts = [compiler, std, same("kotlin-script-runtime"), same("kotlin-reflect"), same("kotlin-daemon-embeddable"), jar("org.jetbrains.intellij.deps", "trove4j") if (cache / "org.jetbrains.intellij.deps/trove4j").exists() else std, jar("org.jetbrains.kotlinx", "kotlinx-coroutines-core-jvm"), jar("org.jetbrains", "annotations")]
java = sys.argv[1] if len(sys.argv) > 1 else "java"
with tempfile.TemporaryDirectory() as out:
    made = subprocess.run([java, "-cp", os.pathsep.join(map(str, parts)), "org.jetbrains.kotlin.cli.jvm.K2JVMCompiler", "-no-stdlib", "-no-reflect", "-nowarn", "-cp", str(std), "-d", out, str(rules), str(here / "content_news_rules.kt")], capture_output=True, text=True, encoding="utf-8", errors="replace")
    if made.returncode: sys.exit(made.stdout + made.stderr)
    sys.exit(subprocess.run([java, "-Dstdout.encoding=UTF-8", "-cp", out + os.pathsep + str(std), "com.abdulrahmanalsaeed.madaralhuda.Content_news_rulesKt"]).returncode)
