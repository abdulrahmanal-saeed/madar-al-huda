<?php
declare(strict_types=1);

// The Hijri calendar of the app (civil_hijri_date.dart): the Umm al-Qura month lengths for 1300-1600 AH, and the tabular
// calendar (civil epoch, 30-year cycle) outside that table. The two copies hold the same table; hijri_calendar_test.php compares them.

/** Three hex digits per year from 1300 AH, from ICU's islamic-umalqura data; bit 0 is Muharram, and a set bit is a month of 30 days. */
const HIJRI_UMM_AL_QURA = ''
    . '5552ab9372b657636cb55aaa95649e95d2ba5b53aab4ba9652e2ad56db5a'
    . '752f25e8ad16a56ab56b4da9b92b2564ba9b35a6d95d4da5d4aa95536975'
    . '2f46e96d46a953525d4bd9ba3b4b69b2aa554ada5d2da6d9eaae94d2ac56'
    . '4aea6d56ad55d4aa9352ba5b53a6b5ea9d52d29a554ad56daea6e4ed1da2'
    . 'aaa95a2da5b9bb27646c95552ab4dbaba5b4da9d52aa592d26d8ed2daad5'
    . 'aa5a4b4979372b6975d69d52c9592b25b4db9d55d2da5d4aa9554daad3aa'
    . 'bd2bc4b89a9552d5adb6a6d4dc9d92aa69562ae56d36ab55aaa94d49d95d'
    . '2ba5b55aad55a9a92e26e55dada6d46a5b27a4d4ad56db5a754f49e92d26'
    . 'a563566b5baab92b2568ba9b55aada5b4da9b52a9a536276575af26d46a9'
    . '5552ad4bd9ba574b69b52a9552da5d4daad96b2e95e2ac9692eaad56ad65'
    . 'd4ad1562bc5b53a6b5db2d64d29a554ad96daea6e8ed1da4d4aa6a2da5b9'
    . 'b72b686d16554ab95b2ba5b5da9d52ca694e46e95d4daad5aaaa4d49b937'
    . '4b6975d6ad52aa594b2ab55bad95d2dc5d92b25555ab55b4ba97a2745593'
    . 'aab4d69d65d2ba5b4aa954ad15d2dd9da5b45a952d25b8b717656db6aaca'
    . 'a9652b15b2bb5b6daab94d46a8d52da9d55a755749f13e4aa965566b5baa'
    . 'b94';
const HIJRI_TABLE_YEAR = 1300;
const HIJRI_TABLE_START = '1882-11-12';

/** @return list<int> days from HIJRI_TABLE_START to the first day of each tabulated month, and of the month after the last one */
function hijriMonthStarts(): array
{
    static $starts = null;
    if ($starts !== null) return $starts;
    $starts = [0];
    $total = 0;
    foreach (str_split(HIJRI_UMM_AL_QURA, 3) as $year) {
        $bits = (int) hexdec($year);
        for ($month = 0; $month < 12; $month++) $starts[] = $total += 29 + ($bits >> $month & 1);
    }
    return $starts;
}

function hijriDaysBetween(string $from, string $to): int
{
    $utc = new DateTimeZone('UTC');
    return (int) (new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->format('%r%a');
}

/** The Hijri date of a civil day (Y-m-d), or null before the calendar begins. @return array{year:int, month:int, day:int}|null */
function hijriOf(string $ymd): ?array
{
    $starts = hijriMonthStarts();
    $since = hijriDaysBetween(HIJRI_TABLE_START, $ymd);
    if ($since >= 0 && $since < $starts[count($starts) - 1]) {
        $low = 0;
        $high = count($starts) - 1;
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if ($starts[$middle] <= $since) $low = $middle;
            else $high = $middle;
        }
        return ['year' => HIJRI_TABLE_YEAR + intdiv($low, 12), 'month' => $low % 12 + 1, 'day' => $since - $starts[$low] + 1];
    }
    return hijriTabular($ymd);
}

/** The Hijri date by the tabular calendar alone, which is what the app counted with up to Play build 7. @return array{year:int, month:int, day:int}|null */
function hijriTabular(string $ymd): ?array
{
    $elapsed = hijriDaysBetween('0622-07-19', $ymd);
    if ($elapsed < 0) return null;
    $year = intdiv(30 * $elapsed + 10646, 10631);
    $dayOfYear = $elapsed - (($year - 1) * 354 + intdiv(3 + 11 * $year, 30));
    $month = min(11, intdiv(2 * $dayOfYear, 59));
    return ['year' => $year, 'month' => $month + 1, 'day' => $dayOfYear - intdiv(59 * $month + 1, 2) + 1];
}

/** The civil day (Y-m-d) of a Hijri day, or null when that day does not exist. */
function hijriToCivil(int $year, int $month, int $day): ?string
{
    if ($year < 1 || $month < 1 || $month > 12 || $day < 1 || $day > 30) return null;
    $starts = hijriMonthStarts();
    $index = ($year - HIJRI_TABLE_YEAR) * 12 + $month - 1;
    [$from, $days] = $index >= 0 && $index < count($starts) - 1
        ? [HIJRI_TABLE_START, $starts[$index] + $day - 1]
        : ['0622-07-19', ($year - 1) * 354 + intdiv(3 + 11 * $year, 30) + intdiv(59 * ($month - 1) + 1, 2) + $day - 1];
    $date = (new DateTimeImmutable($from, new DateTimeZone('UTC')))->modify("+$days days")->format('Y-m-d');
    return hijriOf($date) === ['year' => $year, 'month' => $month, 'day' => $day] ? $date : null;
}
