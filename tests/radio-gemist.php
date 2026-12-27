<?php

/**
 * Tests which recorded hours of radio shows are offered.
 *
 * Run with: composer test:radio-gemist
 */

namespace Timber {
    class Timber
    {
        public static function get_posts(array $query): array
        {
            return $query['post_status'] === 'publish' ? $GLOBALS['shows'] : [];
        }
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';

    use Carbon\Carbon;
    use Streekomroep\RadioGemist;

    function get_field(string $name, string $post_id): mixed
    {
        return $GLOBALS['settings'][$name];
    }

    $rule = fn (array $days, string $start, string $end): array => ['fm_show_dagen' => $days, 'fm_show_starttijd' => $start . ':00', 'fm_show_eindtijd' => $end . ':00'];
    $show = fn (string $name, array ...$rules) => new class ($name, $rules) {
        public string $post_password = '';

        public function __construct(public string $name, private array $rules)
        {
        }

        public function schedule(): array
        {
            return $this->rules;
        }
    };

    $weekdays = [$rule(['maandag', 'dinsdag'], '07:00', '09:00'), $rule(['maandag'], '08:00', '10:00')];
    $late = [$rule(['maandag'], '22:00', '00:00')];
    $sunday = [$rule(['zondag'], '01:00', '04:00')];

    // Each case holds the time, whether recordings are on, the schedule and the expected days and hours.
    $cases = [
        'newest day first, hours in order and once, without the running hour or hours past the retention' => ['2026-11-24 08:30', true, $weekdays, [['24 07:00'], ['23 07:00', '23 08:00', '23 09:00'], ['17 08:00']]],
        'a show that ends at midnight' => ['2026-11-24 00:00', true, $late, [['23 22:00', '23 23:00']]],
        'the running last hour before midnight' => ['2026-11-23 23:59', true, $late, [['23 22:00'], ['16 23:00']]],
        'recordings turned off' => ['2026-11-24 12:00', false, $weekdays, []],
        'the hour that is skipped in spring' => ['2026-03-29 06:00', true, $sunday, [['29 01:00', '29 03:00']]],
        'the hour that repeats in autumn' => ['2026-10-25 06:00', true, $sunday, [['25 01:00', '25 02:00', '25 02:00', '25 03:00']]],
    ];

    $failures = [];
    foreach ($cases as $name => [$now, $active, $rules, $expected]) {
        Carbon::setTestNow(Carbon::parse($now, 'Europe/Amsterdam'));
        $settings = ['radio_gemist_actief' => $active, 'radio_gemist_retentie' => 7];

        $days = array_map(fn ($day) => array_map(fn ($time) => $time->format('d H:i'), $day['times']), iterator_to_array(RadioGemist::days($rules)));
        if ($days !== $expected) {
            $failures[] = sprintf('%s: expected %s, got %s', $name, json_encode($expected), json_encode($days));
        }
    }

    $secret = $show('Geheim', ...$late);
    $secret->post_password = 'x';

    // Laat ended last and Middag was on air on both days. Leeg has no schedule and Straks was not on air within the retention.
    Carbon::setTestNow(Carbon::parse('2026-11-24 00:30', 'Europe/Amsterdam'));
    $settings = ['radio_gemist_actief' => true, 'radio_gemist_retentie' => 2];
    $shows = [
        $show('Ochtend', $rule(['maandag'], '07:00', '09:00')),
        $secret,
        $show('Leeg'),
        $show('Straks', $rule(['dinsdag'], '07:00', '09:00')),
        $show('Laat', $rule(['maandag'], '06:00', '07:00'), ...$late),
        $show('Middag', $rule(['zondag', 'maandag'], '12:00', '14:00')),
    ];
    foreach ([[4, ['Laat', 'Middag', 'Ochtend']], [2, ['Laat', 'Middag']]] as [$limit, $expected]) {
        $titles = array_map(fn ($broadcast) => $broadcast['show']->name, RadioGemist::latest($limit));
        if ($titles !== $expected) {
            $failures[] = sprintf('latest %d shows: expected %s, got %s', $limit, json_encode($expected), json_encode($titles));
        }
    }

    $shows = [];
    if (RadioGemist::latest(4) !== []) {
        $failures[] = 'a site without shows has recordings';
    }

    if ($failures) {
        fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
        exit(1);
    }

    echo 'OK: radio recordings follow the schedule, midnight, the retention and clock changes' . PHP_EOL;
}
