<?php

/**
 * Tests the days of a TV week, FM schedule slots for overlapping rules and a show that ends at midnight, and which recorded hours are offered.
 *
 * Run with: composer test:broadcast-schedule
 */

namespace Timber {
    class Timber
    {
        public static function get_posts(array $args): PostArrayObject
        {
            return new PostArrayObject($args['post_status'] === 'publish' ? $GLOBALS['shows'] : []);
        }
    }
}

namespace Streekomroep {
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses
    class TvGemistCache
    {
        public static function getBlock(): array
        {
            return [];
        }
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';

    use Carbon\Carbon;
    use Streekomroep\BroadcastDay;
    use Streekomroep\BroadcastSchedule;
    use Streekomroep\Post;

    function wp_timezone(): DateTimeZone
    {
        return new DateTimeZone('Europe/Amsterdam');
    }

    function get_transient(string $key): array
    {
        return $GLOBALS['weeks'];
    }

    function get_field(string $name, string $post_id): mixed
    {
        return $GLOBALS['settings'][$name];
    }

    function zw_prime_maker_photos(array $shows): void
    {
    }

    function zw_render_desking_block(string $template, array $block): void
    {
        $GLOBALS['block'] = $block;
    }

    $rule = fn (array $days, string $start, string $end): array => ['fm_show_dagen' => $days, 'fm_show_starttijd' => $start . ':00', 'fm_show_eindtijd' => $end . ':00'];
    $show = fn (string $title, array ...$rules) => new class ($title, $rules) extends Post {
        public $post_password = '';

        public function __construct(public $post_title, array $rules)
        {
            $this->_schedule = $rules;
        }
    };
    $failures = [];

    $settings = ['radio_geen_programma_naam' => 'Non-stop'];
    $daily = fn (string $start, string $end): array => $rule(BroadcastDay::WEEKDAY_NAMES, $start, $end);
    $tonight = $rule([BroadcastDay::WEEKDAY_NAMES[Carbon::today(wp_timezone())->dayOfWeekIso]], '22:00', '00:00');
    $shows = [$show('Laat', $tonight, $daily('09:00', '10:00'), $daily('07:00', '09:00'), $daily('07:30', '08:30'))];

    // Week A started yesterday, week B runs past the seven days and overlaps A on one day, and weeks C and D miss a date.
    $week = fn (string $name, string $start, string $end): array => ['start' => $start, 'eind' => $end, 'shows' => array_map(fn ($day) => ['dag' => $day, 'show' => null, 'naam_override' => $name, 'starttijden' => ''], BroadcastDay::WEEKDAY_NAMES)];
    $date = fn (int $days): string => Carbon::today(wp_timezone())->addDays($days)->toDateString();
    $weeks = [$week('A', $date(-1), $date(2)), $week('B', $date(2), $date(9)), $week('C', '', $date(9)), $week('D', $date(0), '')];

    $schedule = new BroadcastSchedule();
    $television = array_map(fn ($day) => implode(array_column($day->television, 'name')), $schedule->days);
    if ($television !== array_combine(array_map($date, range(0, 6)), ['A', 'A', 'AB', 'B', 'B', 'B', 'B'])) {
        $failures[] = 'TV weeks: got ' . json_encode($television);
    }

    $slots = array_map(
        fn ($broadcast) => $broadcast->getName() . ' ' . $broadcast->start->format('H:i') . '-' . $broadcast->end->format('H:i j'),
        [...$schedule->getToday()->radio, ...$schedule->getTomorrow()->radio]
    );

    $today = Carbon::today(wp_timezone())->format('j');
    $tomorrow = Carbon::tomorrow(wp_timezone())->format('j');
    $expected = [
        'Non-stop 00:00-07:00 ' . $today,
        'Laat 07:00-09:00 ' . $today,
        'Laat 07:30-08:30 ' . $today,
        'Laat 09:00-10:00 ' . $today,
        'Non-stop 10:00-22:00 ' . $today,
        'Laat 22:00-00:00 ' . $tomorrow,
        'Non-stop 00:00-07:00 ' . $tomorrow,
        'Laat 07:00-09:00 ' . $tomorrow,
        'Laat 07:30-08:30 ' . $tomorrow,
        'Laat 09:00-10:00 ' . $tomorrow,
        'Non-stop 10:00-23:59 ' . $tomorrow,
    ];
    if ($slots !== $expected) {
        $failures[] = sprintf('slots: expected %s, got %s', json_encode($expected), json_encode($slots));
    }

    $weekdays = [$rule(['maandag'], '08:00', '10:00'), $rule(['maandag', 'dinsdag'], '07:00', '09:00')];
    $late = [$rule(['maandag'], '21:30', '00:00')];
    $sunday = [$rule(['zondag'], '01:00', '04:00')];

    // Each case holds the time, whether recordings are on, the schedule and the expected days and hours.
    $cases = [
        'newest day first, hours in order and once, without the running hour or hours past the retention' => ['2026-11-24 08:30', true, $weekdays, [['24 07:00'], ['23 07:00', '23 08:00', '23 09:00'], ['17 08:00']]],
        'a show that starts at half past and ends at midnight' => ['2026-11-24 00:00', true, $late, [['23 22:00', '23 23:00']]],
        'recordings turned off' => ['2026-11-24 12:00', false, $weekdays, []],
        'the hour that is skipped in spring' => ['2026-03-29 06:00', true, $sunday, [['29 01:00', '29 03:00']]],
        'the hour that repeats in autumn' => ['2026-10-25 06:00', true, $sunday, [['25 01:00', '25 02:00', '25 02:00', '25 03:00']]],
    ];
    foreach ($cases as $name => [$now, $active, $rules, $expected]) {
        Carbon::setTestNow(Carbon::parse($now, 'Europe/Amsterdam'));
        $settings = ['radio_gemist_actief' => $active, 'radio_gemist_retentie' => 7];

        $days = array_map(fn ($day) => array_map(fn ($time) => $time->format('d H:i'), $day['times']), iterator_to_array($show('', ...$rules)->recordings()));
        if ($days !== $expected) {
            $failures[] = sprintf('%s: expected %s, got %s', $name, json_encode($expected), json_encode($days));
        }
    }

    $secret = $show('Geheim', ...$late);
    $secret->post_password = 'x';

    // Laat ended last and Middag was on air on both days. Straks was not on air within the retention.
    Carbon::setTestNow(Carbon::parse('2026-11-24 00:30', 'Europe/Amsterdam'));
    $settings = ['radio_gemist_actief' => true, 'radio_gemist_retentie' => 2];
    $shows = [
        ...array_map(fn ($hour) => $show('Nacht ' . $hour, $rule(['maandag'], $hour . ':00', $hour + 1 . ':00')), range(1, 5)),
        $secret,
        $show('Straks', $rule(['dinsdag'], '07:00', '09:00')),
        $show('Laat', $rule(['maandag'], '06:00', '07:00'), ...$late),
        $show('Middag', $rule(['zondag', 'maandag'], '12:00', '14:00')),
    ];
    $attributes = ['heading' => '', 'count' => 2, 'dedupe' => true];
    require __DIR__ . '/../assets/blocks/gemist/render.php';
    $titles = array_map(fn ($key) => array_map(fn ($broadcast) => $broadcast['show']->post_title, $block[$key]), ['broadcasts', 'radio_shows']);
    if ($titles !== [['Laat', 'Middag'], ['Nacht 5', 'Nacht 4', 'Nacht 3', 'Nacht 2']]) {
        $failures[] = 'latest shows: got ' . json_encode($titles);
    }

    if ($failures) {
        fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
        exit(1);
    }

    echo "Broadcast schedule test passed.\n";
}
