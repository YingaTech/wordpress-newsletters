<?php
// php tests/liturgy-test.php - checks the Sunday names against dates from the Missal and the parishes' newsletters.
const YNL_TESTING = true;
require __DIR__ . '/../yinga-newsletters/includes/liturgy.php';

$cases = [
    // From St Patrick's and ManxCatholic newsletters
    '2026-12-13' => '3rd Sunday of Advent',
    '2026-12-06' => '2nd Sunday of Advent',
    '2026-11-29' => '1st Sunday of Advent',
    '2026-11-22' => 'Christ the King',
    '2026-11-15' => '33rd Sunday in Ordinary Time',
    '2026-11-08' => '32nd Sunday in Ordinary Time',
    '2026-11-01' => 'Solemnity of All Saints',
    '2026-10-25' => '30th Sunday in Ordinary Time',
    '2026-10-18' => '29th Sunday in Ordinary Time',
    '2026-10-04' => '27th Sunday in Ordinary Time',
    '2026-09-20' => '25th Sunday in Ordinary Time',
    // Christmas season
    '2026-12-20' => '4th Sunday of Advent',
    '2026-12-27' => 'Holy Family of Jesus, Mary and Joseph',
    '2027-01-03' => 'Epiphany of the Lord',
    '2027-01-10' => 'Baptism of the Lord',
    '2027-01-17' => '2nd Sunday in Ordinary Time',
    '2028-01-02' => 'Epiphany of the Lord',
    '2025-01-05' => 'Epiphany of the Lord',
    '2025-01-12' => 'Baptism of the Lord',
    '2022-01-02' => 'Epiphany of the Lord',
    '2022-12-25' => 'Christmas Day',
    '2023-01-01' => 'Solemnity of Mary, the Holy Mother of God',
    '2023-01-08' => 'Epiphany of the Lord',          // Baptism is the Monday that year
    '2023-01-15' => '2nd Sunday in Ordinary Time',
    // 2026: Easter 5 April, from St Patrick's newsletters (all in British Summer Time)
    '2026-03-29' => 'Palm Sunday',
    '2026-04-05' => 'Easter Sunday',
    '2026-04-12' => '2nd Sunday of Easter',
    '2026-05-10' => '6th Sunday of Easter',
    '2026-05-17' => 'Ascension of the Lord',
    '2026-05-24' => 'Pentecost Sunday',
    '2026-05-31' => 'Most Holy Trinity',
    '2026-06-07' => 'Most Holy Body and Blood of Christ',
    '2026-06-14' => '11th Sunday in Ordinary Time',
    // 2027: Easter 28 March
    '2027-02-07' => '5th Sunday in Ordinary Time',
    '2027-02-14' => '1st Sunday of Lent',
    '2027-03-21' => 'Palm Sunday',
    '2027-03-28' => 'Easter Sunday',
    '2027-04-04' => '2nd Sunday of Easter',
    '2027-05-02' => '6th Sunday of Easter',
    '2027-05-09' => 'Ascension of the Lord',
    '2027-05-16' => 'Pentecost Sunday',
    '2027-05-23' => 'Most Holy Trinity',
    '2027-05-30' => 'Most Holy Body and Blood of Christ',
    '2027-06-06' => '10th Sunday in Ordinary Time',
    '2027-06-27' => '13th Sunday in Ordinary Time',
    '2027-11-21' => 'Christ the King',
    // Celebrations replacing Sundays
    '2026-08-16' => 'Assumption of the Blessed Virgin Mary', // 15 Aug is a Saturday
    '2027-08-15' => 'Assumption of the Blessed Virgin Mary',
    '2026-06-28' => 'Sts Peter and Paul',                    // 29 June is a Monday
    '2025-11-09' => 'Dedication of the Lateran Basilica',
    '2025-09-14' => 'Exaltation of the Holy Cross',
    '2026-02-01' => '4th Sunday in Ordinary Time',
    '2025-02-02' => 'Presentation of the Lord',
    // A Saturday vigil date gives the Sunday after it
    '2026-12-12' => '3rd Sunday of Advent',
];
$seasons = ['2026-12-13' => 'advent', '2026-12-27' => 'christmas', '2027-02-14' => 'lent', '2027-03-21' => 'holy-week',
    '2027-04-04' => 'easter', '2027-06-06' => 'ordinary', '2027-01-17' => 'ordinary', '2027-01-03' => 'christmas',
    '2026-04-05' => 'easter', '2026-05-24' => 'easter', '2026-05-31' => 'ordinary', '2026-03-29' => 'holy-week'];
$advent_weeks = ['2026-11-28' => 0, '2026-11-29' => 1, '2026-12-06' => 2, '2026-12-13' => 3,
    '2026-12-20' => 4, '2026-12-24' => 4, '2026-12-25' => 0, '2023-12-24' => 4, '2022-12-25' => 0];

$fail = 0;
// WordPress hands over dates in the site's timezone; British Summer Time put every summer Sunday a week out once.
foreach (['UTC', 'Europe/London', 'Pacific/Auckland', 'America/New_York'] as $zone) {
    $tz = new DateTimeZone($zone);
    foreach ($cases as $date => $want) {
        $got = ynl_sunday_name(new DateTimeImmutable($date, $tz));
        if ($got !== $want) {
            $fail++;
            echo "FAIL $date ($zone): got '$got', want '$want'\n";
        }
    }
    foreach ($seasons as $date => $want) {
        $got = ynl_season(new DateTimeImmutable($date, $tz));
        if ($got !== $want) {
            $fail++;
            echo "FAIL season $date ($zone): got '$got', want '$want'\n";
        }
    }
    foreach ($advent_weeks as $date => $want) {
        $got = ynl_advent_week(new DateTimeImmutable($date, $tz));
        if ($got !== $want) {
            $fail++;
            echo "FAIL Advent week $date ($zone): got $got, want $want\n";
        }
    }
}
// "the" in titles: every name the calendar gives either takes it or is a listed exception.
$the = ['3rd Sunday of Advent' => true, 'Epiphany of the Lord' => true, 'Most Holy Trinity' => true, 'Solemnity of All Saints' => true,
    'Pentecost Sunday' => false, 'Easter Sunday' => false, 'Christ the King' => false, 'Christmas Day' => false, 'Palm Sunday' => false];
foreach ($the as $name => $want) {
    if (ynl_takes_the($name) !== $want) {
        $fail++;
        echo "FAIL the: '$name' should " . ($want ? '' : 'not ') . "take \"the\"\n";
    }
}
echo $fail ? "$fail failed\n" : 4 * (count($cases) + count($seasons) + count($advent_weeks)) + count($the) . " passed\n";
exit($fail ? 1 : 0);
