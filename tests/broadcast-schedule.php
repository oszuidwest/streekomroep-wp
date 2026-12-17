<?php

/**
 * Tests FM schedule slots for overlapping rules and a show that ends at midnight.
 *
 * Run with: composer test:broadcast-schedule
 */

namespace Timber {
    class Timber
    {
        public static function get_posts(array $args): array
        {
            return $GLOBALS['shows'];
        }
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';

    use Streekomroep\BroadcastDay;
    use Streekomroep\BroadcastSchedule;

    function wp_timezone(): DateTimeZone
    {
        return new DateTimeZone('Europe/Amsterdam');
    }

    function get_transient(string $key): array
    {
        return [];
    }

    function get_field(string $name, string $post_id): string
    {
        return 'Non-stop';
    }

    $show = new class {
        public $post_title = 'Laat';

        public function schedule(): array
        {
            $days = BroadcastDay::WEEKDAY_NAMES;
            return [
                ['fm_show_dagen' => $days, 'fm_show_starttijd' => '07:00:00', 'fm_show_eindtijd' => '09:00:00'],
                ['fm_show_dagen' => $days, 'fm_show_starttijd' => '07:00:00', 'fm_show_eindtijd' => '09:00:00'],
                ['fm_show_dagen' => $days, 'fm_show_starttijd' => '22:00:00', 'fm_show_eindtijd' => '00:00:00'],
            ];
        }
    };
    $shows = [$show];

    $day = new BroadcastSchedule()->getToday();
    $slots = array_map(
        fn ($broadcast) => $broadcast->getName() . ' ' . $broadcast->start->format('H:i') . '-' . $broadcast->end->format('H:i j'),
        $day->radio
    );

    $today = $day->date->format('j');
    $tomorrow = $day->date->modify('+1 day')->format('j');
    $expected = [
        'Non-stop 00:00-07:00 ' . $today,
        'Laat 07:00-09:00 ' . $today,
        'Laat 07:00-09:00 ' . $today,
        'Non-stop 09:00-22:00 ' . $today,
        'Laat 22:00-00:00 ' . $tomorrow,
    ];
    if ($slots !== $expected) {
        fprintf(STDERR, "Expected %s, got %s\n", json_encode($expected), json_encode($slots));
        exit(1);
    }

    echo "Broadcast schedule test passed.\n";
}
