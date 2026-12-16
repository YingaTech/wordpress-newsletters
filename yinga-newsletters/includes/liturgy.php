<?php
/**
 * The name of a Sunday in the Roman calendar for England & Wales (also used on the Isle of Man), used to suggest a
 * newsletter's title from its date. It's only a suggestion: the person adding the newsletter can always change it,
 * so this covers the Sundays and the celebrations that replace them, not every local feast.
 *
 * England & Wales differences from the universal calendar: Epiphany, Ascension and Corpus Christi are kept on a
 * Sunday, and Sts Peter & Paul, the Assumption and All Saints move to the Sunday when they fall on a Saturday or
 * a Monday.
 *
 * No WordPress calls in here, so tests/liturgy-test.php can run it with plain PHP.
 */

defined('ABSPATH') || defined('YNL_TESTING') || exit;

/**
 * Midnight UTC on the same calendar day. Everything in here compares days with < and ==, which compare instants, so
 * every date has to be in one timezone: a Sunday in the site's timezone during British Summer Time is 23:00 UTC on
 * the Saturday, and would otherwise come out a day (and so a week of names) out.
 */
function ynl_day(DateTimeImmutable|string $day): DateTimeImmutable
{
    $ymd = is_string($day) ? $day : $day->format('Y-m-d');

    return new DateTimeImmutable($ymd . ' 00:00', new DateTimeZone('UTC'));
}

/** Liturgical season of a date, as a key used for the seasonal photos. */
function ynl_season(DateTimeImmutable $day): string
{
    $day = ynl_day($day);
    $y = (int) $day->format('Y');
    $easter = ynl_easter($y);
    $advent1 = ynl_advent1($y);
    $christmas = ynl_day("$y-12-25");
    $baptism = ynl_baptism($y);

    if ($day < $baptism || $day >= $christmas) {
        return 'christmas';
    }
    if ($day >= $advent1) {
        return 'advent';
    }
    $ash = $easter->modify('-46 days');
    $palm = $easter->modify('-7 days');
    $pentecost = $easter->modify('+49 days');
    if ($day >= $ash && $day < $palm) {
        return 'lent';
    }
    if ($day >= $palm && $day < $easter) {
        return 'holy-week';
    }
    if ($day >= $easter && $day <= $pentecost) {
        return 'easter';
    }

    return 'ordinary';
}

/** Advent week (1–4) of the calendar date, or zero outside Advent. */
function ynl_advent_week(DateTimeImmutable $day): int
{
    $day = ynl_day($day);
    $year = (int) $day->format('Y');
    $first = ynl_advent1($year);
    if ($day < $first || $day >= ynl_day("$year-12-25")) {
        return 0;
    }

    return intdiv((int) $first->diff($day)->days, 7) + 1;
}

/** Suggested name for the Sunday on (or the Sunday after) the given date, without a leading "The". */
function ynl_sunday_name(DateTimeImmutable $day): string
{
    $day = ynl_day($day);
    if ($day->format('w') !== '0') {
        $day = $day->modify('next sunday');
    }
    $y = (int) $day->format('Y');
    $md = $day->format('m-d');
    $easter = ynl_easter($y);
    $weeks = fn (DateTimeImmutable $from) => intdiv((int) $from->diff($day)->days, 7) * ($day >= $from ? 1 : -1);

    // Christmas season
    if ($md === '12-25') {
        return 'Christmas Day';
    }
    if ($md >= '12-26') {
        return 'Holy Family of Jesus, Mary and Joseph';
    }
    if ($md === '01-01') {
        return 'Solemnity of Mary, the Holy Mother of God';
    }
    $epiphany = ynl_epiphany($y);
    if ($day < $epiphany) {
        return '2nd Sunday after Christmas';
    }
    if ($day == $epiphany) {
        return 'Epiphany of the Lord';
    }
    $baptism = ynl_baptism($y);
    if ($day == $baptism) {
        return 'Baptism of the Lord';
    }

    // Advent, and the end of the year
    $advent1 = ynl_advent1($y);
    if ($day >= $advent1) {
        return ynl_ordinal($weeks($advent1) + 1) . ' Sunday of Advent';
    }
    $king = $advent1->modify('-7 days');
    if ($day == $king) {
        return 'Christ the King';
    }

    // Lent and Easter
    $lent1 = $easter->modify('-42 days');
    $palm = $easter->modify('-7 days');
    $pentecost = $easter->modify('+49 days');
    if ($day >= $lent1 && $day < $palm) {
        return ynl_ordinal($weeks($lent1) + 1) . ' Sunday of Lent';
    }
    if ($day == $palm) {
        return 'Palm Sunday';
    }
    if ($day == $easter) {
        return 'Easter Sunday';
    }
    if ($day == $easter->modify('+42 days')) {
        return 'Ascension of the Lord';
    }
    if ($day > $easter && $day < $pentecost) {
        return ynl_ordinal($weeks($easter) + 1) . ' Sunday of Easter';
    }
    if ($day == $pentecost) {
        return 'Pentecost Sunday';
    }
    if ($day == $pentecost->modify('+7 days')) {
        return 'Most Holy Trinity';
    }
    if ($day == $pentecost->modify('+14 days')) {
        return 'Most Holy Body and Blood of Christ';
    }

    // Celebrations that replace a Sunday in Ordinary Time
    $fixed = [
        '02-02' => 'Presentation of the Lord',
        '06-24' => 'Nativity of St John the Baptist',
        '08-06' => 'Transfiguration of the Lord',
        '09-14' => 'Exaltation of the Holy Cross',
        '11-09' => 'Dedication of the Lateran Basilica',
    ];
    if (isset($fixed[$md])) {
        return $fixed[$md];
    }
    // Saturday or Monday solemnities that move to the Sunday in England & Wales
    $moved = ['06-29' => 'Sts Peter and Paul', '08-15' => 'Assumption of the Blessed Virgin Mary', '11-01' => 'Solemnity of All Saints'];
    foreach ($moved as $date => $name) {
        $d = ynl_day("$y-$date");
        if ($day == $d || $day == $d->modify('-1 day') || $day == $d->modify('+1 day')) {
            return $name;
        }
    }

    // Ordinary Time: counted forward from the Baptism before Lent, and back from Christ the King (the 34th) after
    // Pentecost, which is how the Missal numbers them.
    // When the Baptism falls on a Monday, the count starts from the Sunday before it.
    $base = $baptism->format('w') === '0' ? $baptism : $baptism->modify('-1 day');
    $n = $day < $lent1 ? $weeks($base) + 1 : 34 - intdiv((int) $day->diff($king)->days, 7);

    return ynl_ordinal($n) . ' Sunday in Ordinary Time';
}

function ynl_easter(int $y): DateTimeImmutable
{
    // Anonymous Gregorian computus
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
    $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31); $dayn = (($h + $l - 7 * $m + 114) % 31) + 1;

    return ynl_day(sprintf('%04d-%02d-%02d', $y, $month, $dayn));
}

/** First Sunday of Advent: the Sunday from 27 November to 3 December. */
function ynl_advent1(int $y): DateTimeImmutable
{
    return ynl_day("$y-11-26")->modify('next sunday');
}

/** Epiphany, kept in England & Wales on the Sunday from 2 to 8 January. */
function ynl_epiphany(int $y): DateTimeImmutable
{
    return ynl_day("$y-01-01")->modify('next sunday');
}

/** Baptism of the Lord: the Sunday after Epiphany, or the Monday after it when Epiphany is on 7 or 8 January. */
function ynl_baptism(int $y): DateTimeImmutable
{
    $e = ynl_epiphany($y);

    return (int) $e->format('j') >= 7 ? $e->modify('+1 day') : $e->modify('+7 days');
}

/**
 * Whether a name from ynl_sunday_name() reads with "the" in front: "the 3rd Sunday of Advent", "the Epiphany of the
 * Lord", but "Pentecost Sunday" and "Christ the King". The names are a fixed set, so the exceptions are listed.
 */
function ynl_takes_the(string $name): bool
{
    return ! in_array($name, ['Christmas Day', 'Palm Sunday', 'Easter Sunday', 'Pentecost Sunday', 'Christ the King', 'Sts Peter and Paul'], true);
}

function ynl_ordinal(int $n): string
{
    $s = ($n % 100 >= 11 && $n % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

    return $n . $s;
}
