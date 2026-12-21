"""Offline Android SDK smoke test. All artifacts and credentials are disposable."""
from pathlib import Path
import hashlib
import os
import secrets
import shutil
import subprocess
import tempfile
import zipfile


def main():
    sdk = Path(os.environ["ANDROID_SDK_ROOT"])
    tools = sdk / "build-tools" / os.getenv("M1_BUILD_TOOLS", "36.1.0")
    jdk = Path(os.environ["JAVA_HOME"]) / "bin"
    exe = ".exe" if os.name == "nt" else ""
    script = ".bat" if os.name == "nt" else ""
    with tempfile.TemporaryDirectory(prefix="m1-apk-") as temp:
        dest = Path(temp)
        env = dict(os.environ, MADAR_M1="1", M1_TEMP_PASSWORD=secrets.token_hex(18))
        env.pop("MADAR_PREVIEW_SIGNER_SHA256", None)
        env["PATH"] = str(jdk) + os.pathsep + env["PATH"]

        def run(*cmd):
            subprocess.run(cmd, cwd=dest, env=env, check=True, stdout=subprocess.DEVNULL)

        (dest / "AndroidManifest.xml").write_text(
            '<manifest xmlns:android="http://schemas.android.com/apk/res/android" '
            'package="org.example.madarfixture.preview" android:versionCode="2">'
            '<uses-sdk android:minSdkVersion="24"/><application/></manifest>', encoding="utf8")
        run(tools / ("aapt2" + exe), "link", "-I", sdk / "platforms/android-36/android.jar",
            "--manifest", "AndroidManifest.xml", "-o", "base.apk")
        (dest / "Fixture.java").write_text("public final class Fixture {}", encoding="utf8")
        run(jdk / ("javac" + exe), "--release", "8", "Fixture.java")
        run(tools / ("d8" + script), "--min-api", "24", "Fixture.class")
        with zipfile.ZipFile(dest / "base.apk", "a") as apk:
            apk.write(dest / "classes.dex", "classes.dex")
        run(jdk / ("keytool" + exe), "-genkeypair", "-alias", "fixture", "-dname", "CN=LocalTest",
            "-keyalg", "RSA", "-keystore", "test.p12", "-storepass:env", "M1_TEMP_PASSWORD",
            "-validity", "1")
        run(jdk / ("keytool" + exe), "-exportcert", "-alias", "fixture", "-file", "test.der",
            "-keystore", "test.p12", "-storepass:env", "M1_TEMP_PASSWORD")
        run(tools / ("apksigner" + script), "sign", "--ks", "test.p12",
            "--ks-pass", "env:M1_TEMP_PASSWORD", "--out", "signed.apk", "base.apk")
        run(tools / ("apksigner" + script), "verify", "signed.apk")
        env.pop("M1_TEMP_PASSWORD")
        env["M1_FIXTURE_PIN"] = hashlib.sha256((dest / "test.der").read_bytes()).hexdigest()
        for name in ("content", "releases", "apk-signature"):
            shutil.copy2(Path(__file__).resolve().parents[1] / f"admin/{name}.php", dest)
        (dest / "check.php").write_text("""<?php
require 'content.php';
require 'releases.php';
require 'apk-signature.php';
function storage(): string { return __DIR__; }
function ensure($ok) { if (!$ok) throw new RuntimeException('preview check failed'); }
function locked($db,$work) {
    $db->beginTransaction();
    try { $r=$work(); $db->commit(); return $r; }
    catch(Throwable $e) { $db->rollBack(); throw $e; }
}
function denyPublish($db) {
    try { changeRelease($db,'release_publish'); }
    catch (InvalidArgumentException) { ensure(currentRelease($db,'preview')===null); return; }
    throw new RuntimeException('unexpected activation');
}
$db=new PDO('sqlite::memory:');
releaseTable($db);
mkdir('apk');
$path=releaseFile('preview',2);
copy('signed.apk',$path);
ensure(verifiedApkFile($path,filesize($path)));
$db->prepare("INSERT INTO app_releases(channel,code,name,bytes,sha256,notes) VALUES('preview',2,'fixture',?,?, '{}')")
    ->execute([filesize($path),hash_file('sha256',$path)]);
$_POST=['channel'=>'preview','code'=>'2'];
denyPublish($db);
putenv('MADAR_PREVIEW_SIGNER_SHA256='.str_repeat('b',64));
denyPublish($db);
putenv('MADAR_PREVIEW_SIGNER_SHA256='.getenv('M1_FIXTURE_PIN'));
ensure(!apkMatchesChannelSigner($path,'dev'));
file_put_contents($path,'changed',FILE_APPEND);
denyPublish($db);
copy('signed.apk',$path);
clearstatcache();
changeRelease($db,'release_publish');
ensure(currentRelease($db,'preview')['code']===2 && !currentRelease($db,'dev') && !currentRelease($db,'play'));
changeRelease($db,'release_withdraw');
ensure(currentRelease($db,'preview')===null);
""", encoding="utf8")
        run("php", "check.php")
        print("Signed fixture, rejected pins and digest, isolated activation and withdrawal passed")


if __name__ == "__main__":
    main()
