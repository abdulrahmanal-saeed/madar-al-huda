<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/releases.php';
function rrCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// An installation from before the column existed.
$db->exec('CREATE TABLE app_releases (
    channel TEXT NOT NULL, code INTEGER NOT NULL, name TEXT NOT NULL,
    bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, notes TEXT NOT NULL,
    published INTEGER NOT NULL DEFAULT 0, notify INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (channel, code))');
$db->exec("INSERT INTO app_releases (channel, code, name, bytes, sha256, notes, published) VALUES
    ('dev', 60, 'dev.60', 1, 'x', '{}', 1), ('dev', 70, 'dev.70', 1, 'x', '{}', 1), ('dev', 80, 'dev.80', 1, 'x', '{}', 0)");
releaseTable($db);
releaseTable($db);
rrCheck(releaseMinimum($db, 'dev') === 0, 'nothing required yet');

$_POST = ['channel' => 'dev', 'code' => '60', 'required' => '1'];
changeRelease($db, 'release_required');
rrCheck(releaseMinimum($db, 'dev') === 60, 'a required published release sets the minimum');
$_POST = ['channel' => 'dev', 'code' => '80', 'required' => '1'];
changeRelease($db, 'release_required');
rrCheck(releaseMinimum($db, 'dev') === 60, 'an unpublished required draft does not block yet');
$db->exec("UPDATE app_releases SET published = 1 WHERE code = 80");
rrCheck(releaseMinimum($db, 'dev') === 80, 'publishing the required release raises the minimum');
$_POST = ['channel' => 'dev', 'code' => '80', 'required' => '0'];
changeRelease($db, 'release_required');
rrCheck(releaseMinimum($db, 'dev') === 60, 'making it optional lowers the minimum again');
rrCheck(releaseMinimum($db, 'preview') === 0, 'channels are separate');

$_POST = ['minimum_code' => '45'];
changeRelease($db, 'release_play_minimum');
rrCheck(releaseMinimum($db, 'play') === 45, 'Play minimum');
$_POST = ['minimum_code' => '0'];
changeRelease($db, 'release_play_minimum');
rrCheck(releaseMinimum($db, 'play') === 0, 'Play minimum cleared');
foreach ([['minimum_code' => '-1'], ['minimum_code' => 'x']] as $bad) {
    $_POST = $bad;
    try { changeRelease($db, 'release_play_minimum'); throw new LogicException('accepted ' . $bad['minimum_code']); }
    catch (InvalidArgumentException) {}
}
$_POST = ['channel' => 'dev', 'code' => '999', 'required' => '1'];
try { changeRelease($db, 'release_required'); throw new LogicException('accepted a missing release'); }
catch (InvalidArgumentException) {}
rrCheck(in_array('play', UPDATE_FEED_CHANNELS, true) && !in_array('play', RELEASE_CHANNELS, true), 'Play has a feed but no APK uploads');
echo "release required: ok\n";
